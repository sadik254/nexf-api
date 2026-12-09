<?php

namespace App\Services;

use App\Models\SupportMessage;
use App\Models\SupportTicket;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\MessageInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SupportInboxService
{
    private const ATTACHMENT_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'video/mp4',
        'video/webm',
    ];

    public function __construct(private MediaUploadService $uploads) {}

    public function fetchUnread(): int
    {
        $config = config('support.inbox');
        if (blank($config['host'] ?? null) || blank($config['username'] ?? null) || blank($config['password'] ?? null)) {
            return 0;
        }

        $processed = 0;
        $mailbox = $this->mailbox($config);
        try {
            $folder = $mailbox->folders()->find((string) ($config['mailbox'] ?? 'INBOX'));
            if (! $folder) {
                Log::warning('Support inbox folder could not be found.', ['mailbox' => $config['mailbox'] ?? 'INBOX']);

                return 0;
            }

            foreach ($folder->messages()->unseen()->leaveUnread()->withBody()->withHeaders()->get() as $message) {
                try {
                    $body = $message->text();
                    if (blank($body)) {
                        $body = $this->htmlToText((string) ($message->html() ?? ''));
                    }
                    if ($this->ingest(
                        $message->from()?->email() ?? '',
                        (string) ($message->subject() ?? ''),
                        (string) $body,
                        ($messageId = trim((string) ($message->messageId() ?? '')))
                            ? '<'.trim($messageId, '<>').'>'
                            : null,
                        $this->attachments($message),
                        (string) $message,
                    )) {
                        $processed++;
                    }
                } catch (\Throwable $exception) {
                    Log::warning('Support inbox message could not be processed.', [
                        'message_uid' => $message->uid(),
                        'error' => $exception->getMessage(),
                    ]);
                } finally {
                    // Never leave spoofed or malformed mail unread forever.
                    try {
                        $message->markSeen();
                    } catch (\Throwable $exception) {
                        Log::warning('Support inbox message could not be marked as read.', [
                            'message_uid' => $message->uid(),
                            'error' => $exception->getMessage(),
                        ]);
                    }
                }
            }
        } catch (\Throwable $exception) {
            Log::warning('Support inbox connection failed.', ['error' => $exception->getMessage()]);
        } finally {
            $mailbox->disconnect();
        }

        return $processed;
    }

    /** @param array<string, mixed> $config */
    protected function mailbox(array $config): MailboxInterface
    {
        return Mailbox::make([
            'host' => $config['host'],
            'port' => (int) ($config['port'] ?? 993),
            'encryption' => $config['encryption'] ?? 'ssl',
            'username' => $config['username'],
            'password' => $config['password'],
        ]);
    }

    /**
     * Saves a verified inbound message. Kept public so a future webhook
     * receiver can reuse the exact same validation and ticket update path.
     */
    public function ingest(string $from, string $subject, string $body, ?string $messageId = null, array $attachments = [], ?string $headers = null): bool
    {
        $messageId = $messageId ? Str::limit(trim($messageId), 255, '') : null;
        $token = $this->tokenFromReplyHeaders($headers) ?? $this->tokenFromSubject($subject);
        if (! $token || ! filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        return DB::transaction(function () use ($token, $from, $body, $messageId, $attachments): bool {
            $ticket = SupportTicket::query()->where('reply_token', $token)->lockForUpdate()->first();
            if (! $ticket || ! $ticket->guest_email || ! hash_equals(strtolower($ticket->guest_email), strtolower($from))) {
                return false;
            }
            if ($messageId && SupportMessage::query()->where('inbound_message_id', $messageId)->exists()) {
                return true;
            }

            $text = $this->stripQuotedText($body);
            if ($text === '') {
                return false;
            }
            $uploadedAttachments = $this->storeAttachments($attachments);

            $ticket->messages()->create([
                'author_type' => 'guest',
                'author_id' => 0,
                'body' => $text,
                'attachments' => $uploadedAttachments,
                'inbound_message_id' => $messageId,
            ]);
            $ticket->update(['status' => 'open', 'resolved_at' => null, 'store_read_at' => null]);
            app(ConsoleNotificationService::class)->support($ticket->fresh('order:id,order_number'), 'reply');

            return true;
        });
    }

    private function tokenFromSubject(string $subject): ?string
    {
        return preg_match('/\\[SUP-[0-9]+-([a-z0-9]{24,64})\\]/i', $subject, $matches)
            ? strtolower($matches[1])
            : null;
    }

    private function tokenFromReplyHeaders(?string $headers): ?string
    {
        if (blank($headers)) {
            return null;
        }

        // Unfold continuation lines, then inspect only threading headers. A
        // reply client normally copies our Message-ID into one or both.
        $headers = preg_replace("/\r?\n[ \t]+/", ' ', $headers) ?? $headers;
        preg_match_all('/^(?:in-reply-to|references):\s*(.+)$/mi', $headers, $matches);

        foreach ($matches[1] ?? [] as $value) {
            if (preg_match('/<sup-([a-z0-9]{24,64})-[a-z0-9-]+@[^>\s]+>/i', $value, $token)) {
                return strtolower($token[1]);
            }
        }

        return null;
    }

    private function stripQuotedText(string $body): string
    {
        $original = trim(str_replace("\r\n", "\n", $body));
        $lines = preg_split('/\\r?\\n/', $original) ?: [];
        $kept = [];

        foreach ($lines as $index => $line) {
            $trimmed = trim($line);

            // Yandex can append its separator to the guest's final sentence.
            if (preg_match('/^(.*?)-{8,}\\s*$/u', $trimmed, $matches)) {
                if (trim($matches[1]) !== '') {
                    $kept[] = rtrim($matches[1]);
                }
                break;
            }
            if ($index > 0 && ($this->isQuoteAttribution($lines, $index)
                || $this->isQuoteSeparator($trimmed)
                || $this->isYandexHeader($trimmed)
                || $this->isForwardedHeaderBlock($lines, $index)
                || $trimmed === '--')) {
                break;
            }
            if (str_starts_with(ltrim($line), '>')) {
                continue;
            }
            $kept[] = rtrim($line);
        }

        while ($kept !== [] && (trim((string) end($kept)) === '' || $this->isMobileSignoff((string) end($kept)))) {
            array_pop($kept);
        }

        $cleaned = trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $kept)) ?? '');

        // A malformed reply must never turn into an empty ticket message.
        return $cleaned !== '' ? $cleaned : $original;
    }

    private function isQuoteAttribution(array $lines, int $index): bool
    {
        $parts = [];
        for ($offset = 0; $offset < 3 && isset($lines[$index + $offset]); $offset++) {
            $part = trim((string) $lines[$index + $offset]);
            if ($part === '') {
                break;
            }
            $parts[] = $part;
            $attribution = implode(' ', $parts);
            if (str_contains(strtolower($attribution), 'nexf') && $this->hasQuoteAttributionSuffix($attribution)) {
                return true;
            }
        }
        $attribution = implode(' ', $parts);
        if (! str_contains(strtolower($attribution), 'nexf')) {
            return false;
        }

        return preg_match('/(?:wrote|schrieb|a\\s+écrit|escribió|пишет|লিখেছেন)\\s*:\\s*$/iu', $attribution) === 1
            || preg_match('/>\\s*:\\s*$/u', $attribution) === 1;
    }

    private function hasQuoteAttributionSuffix(string $attribution): bool
    {
        return preg_match('/(?:wrote|schrieb|a\\s+écrit|escribió|пишет|লিখেছেন)\\s*:\\s*$/iu', $attribution) === 1
            || preg_match('/>\\s*:\\s*$/u', $attribution) === 1;
    }

    private function isQuoteSeparator(string $line): bool
    {
        return preg_match('/^-{5,}\\s*(?:original\\s+message)?\\s*-*$/iu', $line) === 1
            || preg_match('/^_{10,}\\s*$/u', $line) === 1;
    }

    private function isYandexHeader(string $line): bool
    {
        return preg_match('/^to:\\s*.*@.*;\\s*$/iu', $line) === 1;
    }

    private function isForwardedHeaderBlock(array $lines, int $index): bool
    {
        $line = trim((string) $lines[$index]);
        if (preg_match('/^(?:from|de|von|от)\\s*:\\s*.*@/iu', $line) !== 1) {
            return false;
        }

        for ($offset = 1; $offset <= 3 && isset($lines[$index + $offset]); $offset++) {
            if (preg_match('/^(?:sent|date|to|subject|envoyé|gesendet|betreff|отправлено|кому|тема)\\s*:/iu', trim((string) $lines[$index + $offset])) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isMobileSignoff(string $line): bool
    {
        $line = preg_replace('/\\[([^\\]]+)\\]\\([^)]*\\)/u', '$1', trim($line)) ?? trim($line);

        return preg_match('/^(?:sent\\s+from\\s+(?:my\\s+)?(?:iphone|ipad|android|galaxy|yahoo|aol|outlook)|get\\s+outlook\\s+for|sent\\s+with\\s+proton\\s+mail|envoyé\\s+depuis|gesendet\\s+(?:von|mit)|enviado\\s+desde|отправлено\\s+из|отправлено\\s+с)/iu', $line) === 1;
    }

    /** @return array<int, array{name: string, mime: string, contents: string}> */
    private function attachments(MessageInterface $message): array
    {
        return collect($message->attachments())
            ->take(6)
            ->map(function ($attachment): ?array {
                $contents = $attachment->contents();
                if ($contents === '' || strlen($contents) > 20 * 1024 * 1024) {
                    return null;
                }

                $actualMime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: '';
                if (! in_array($actualMime, self::ATTACHMENT_MIMES, true)) {
                    return null;
                }

                return [
                    'name' => $attachment->filename() ?: 'attachment',
                    'mime' => $actualMime,
                    'contents' => $contents,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function htmlToText(string $html): string
    {
        // Reply clients generally place the old thread in a blockquote. Remove
        // it before preserving structural line breaks from the new message.
        $html = preg_replace('/<blockquote\\b[^>]*>.*?<\\/blockquote>/is', '', $html) ?? $html;
        $html = preg_replace('/<(?:br\\s*\\/?|\\/(?:p|div|li|tr)|hr\\s*\\/?)\\s*>/i', "\n", $html) ?? $html;

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }

    private function storeAttachments(array $attachments): array
    {
        return collect($attachments)
            ->take(6)
            ->filter(fn ($attachment) => is_array($attachment)
                && is_string($attachment['contents'] ?? null)
                && strlen($attachment['contents']) <= 20 * 1024 * 1024
                && in_array($attachment['mime'] ?? null, self::ATTACHMENT_MIMES, true))
            ->map(fn ($attachment) => $this->uploads->uploadContents($attachment['contents'], $attachment['mime'], 'support'))
            ->values()
            ->all();
    }
}

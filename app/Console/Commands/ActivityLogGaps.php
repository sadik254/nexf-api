<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ActivityLogGaps extends Command
{
    protected $signature = 'activity-log:gaps {--days=30 : Number of days to inspect} {--file= : Append JSONL report to this file}';
    protected $description = 'Report audit-log entries with no saved subject name or field changes';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $rows = AuditLog::query()->where('created_at', '>=', now()->subDays($days))
            ->get()->groupBy('path')->map(function ($entries, $path) {
                return [
                    'path' => $path ?: '(unknown)', 'entries' => $entries->count(),
                    'no_name' => $entries->filter(fn (AuditLog $row) => $row->subject_type && blank($row->subject_label))->count(),
                    'no_changes' => $entries->filter(fn (AuditLog $row) => empty($row->changes))->count(),
                    'no_subject' => $entries->filter(fn (AuditLog $row) => blank($row->subject_type))->count(),
                ];
            })->filter(fn (array $row) => $row['no_name'] || $row['no_changes'] || $row['no_subject'])->values();

        if ($file = $this->option('file')) {
            $fromTests = collect(File::exists($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [])
                ->map(fn (string $line) => json_decode($line, true))->filter(fn ($row) => is_array($row))
                ->groupBy('path')->map(fn ($entries, $path) => [
                    'path' => $path ?: '(unknown)', 'entries' => $entries->count(),
                    'no_name' => $entries->where('no_name', true)->count(), 'no_changes' => $entries->where('no_changes', true)->count(),
                    'no_subject' => $entries->where('no_subject', true)->count(), 'no_entry' => $entries->where('no_entry', true)->count(),
                ])->filter(fn (array $row) => $row['no_name'] || $row['no_changes'] || $row['no_subject'] || $row['no_entry'])->values();
            if ($fromTests->isNotEmpty()) $rows = $fromTests;
        }

        if ($rows->isEmpty()) {
            $this->info('No activity-log gaps found.');
            return self::SUCCESS;
        }
        $this->table(['Route', 'Entries', 'No name', 'No changes', 'No subject', 'No entry'], $rows->map(fn ($row) => [$row['path'], $row['entries'], $row['no_name'], $row['no_changes'], $row['no_subject'], $row['no_entry'] ?? 0])->all());
        return self::FAILURE;
    }
}

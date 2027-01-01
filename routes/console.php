<?php

use App\Http\Controllers\MediaAssetController;
use App\Models\AuditLog;
use App\Services\MetaConversionsApiService;
use App\Services\SupportInboxService;
use App\Services\TikTokEventsApiService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('support:fetch-replies', function (SupportInboxService $inbox): void {
    $count = $inbox->fetchUnread();
    $this->info("Processed {$count} guest support reply(s).");
})->purpose('Fetch verified guest support replies from the support IMAP inbox');

Schedule::command('orders:expire-unpaid-manual')->everyMinute();
// Keep automatic writes disabled until the production preview has been reviewed.
Schedule::command('courier:reconcile-shipped --apply')->dailyAt('03:00')->timezone('Asia/Dhaka')
    ->withoutOverlapping(1440)->when(fn () => config('services.steadfast.reconcile_enabled', false));
Schedule::command('support:fetch-replies')->everyMinute()->withoutOverlapping();

Artisan::command('marketing:send-meta-events', function (MetaConversionsApiService $meta): void {
    $count = $meta->sendDue();
    $this->info("Processed {$count} Meta conversion event(s).");
})->purpose('Send pending Meta Conversions API purchase events');

Schedule::command('marketing:send-meta-events')->everyMinute()->withoutOverlapping();

Artisan::command('marketing:send-tiktok-events', function (TikTokEventsApiService $tiktok): void {
    $count = $tiktok->sendDue();
    $this->info("Processed {$count} TikTok conversion event(s).");
})->purpose('Send pending TikTok Events API purchase events');

Schedule::command('marketing:send-tiktok-events')->everyMinute()->withoutOverlapping();

Artisan::command('media:purge-trash', function (MediaAssetController $media): void {
    $count = $media->purgeExpired();
    $this->info("Purged {$count} expired media file(s).");
})->purpose('Permanently purge media files that have been in trash for 30 days');

Schedule::command('media:purge-trash')->daily()->withoutOverlapping();

Artisan::command('activity-log:prune', function (): void {
    $count = AuditLog::query()->where('created_at', '<', now()->subDays(30))->delete();
    $this->info("Pruned {$count} activity log entry(s).");
})->purpose('Delete activity log entries older than 30 days');

Schedule::command('activity-log:prune')->daily()->withoutOverlapping();

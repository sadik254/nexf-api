<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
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

        $report = ['generated_at' => Carbon::now()->toIso8601String(), 'days' => $days, 'gaps' => $rows->all()];
        if ($file = $this->option('file')) {
            File::ensureDirectoryExists(dirname($file));
            File::append($file, json_encode($report, JSON_UNESCAPED_SLASHES).PHP_EOL);
        }
        if ($rows->isEmpty()) {
            $this->info('No activity-log gaps found.');
            return self::SUCCESS;
        }
        $this->table(['Route', 'Entries', 'No name', 'No changes', 'No subject'], $rows->map(fn ($row) => [$row['path'], $row['entries'], $row['no_name'], $row['no_changes'], $row['no_subject']])->all());
        return self::FAILURE;
    }
}

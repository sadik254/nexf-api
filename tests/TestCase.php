<?php

namespace Tests;

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $beforeId = $this->shouldCaptureActivityGaps() ? (int) (AuditLog::max('id') ?? 0) : 0;
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);

        if ($this->shouldCaptureActivityGaps() && in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $path = ltrim((string) parse_url((string) $uri, PHP_URL_PATH), '/');
            if (str_starts_with($path, 'api/admin/') || str_starts_with($path, 'api/seller/')) {
                $entries = AuditLog::query()->where('id', '>', $beforeId)->get();
                $rows = $entries->isEmpty() ? [[
                    'path' => $path, 'no_entry' => true,
                ]] : $entries->map(fn (AuditLog $entry) => [
                    'path' => $path, 'no_entry' => false, 'no_name' => $entry->subject_type !== null && blank($entry->subject_label),
                    'no_changes' => empty($entry->changes), 'no_subject' => blank($entry->subject_type),
                ])->all();
                $file = storage_path('logs/activity-gaps.jsonl');
                foreach ($rows as $row) file_put_contents($file, json_encode($row, JSON_UNESCAPED_SLASHES).PHP_EOL, FILE_APPEND | LOCK_EX);
            }
        }

        return $response;
    }

    private function shouldCaptureActivityGaps(): bool
    {
        return filter_var((string) env('ACTIVITY_GAPS', false), FILTER_VALIDATE_BOOLEAN);
    }
}

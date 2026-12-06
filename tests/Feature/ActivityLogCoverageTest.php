<?php

namespace Tests\Feature;

use App\Http\Middleware\ActivityLogMiddleware;
use App\Services\ActivityLogSubjectResolver;
use App\Services\SettingsActivitySnapshotService;
use Tests\TestCase;

class ActivityLogCoverageTest extends TestCase
{
    public function test_every_console_write_route_is_model_bound_snapshotted_resolved_or_intentionally_not_logged(): void
    {
        $resolver = app(ActivityLogSubjectResolver::class);
        $snapshots = app(SettingsActivitySnapshotService::class);
        $missing = [];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            $methods = $route->methods();
            if (! (str_starts_with($uri, 'api/admin/') || str_starts_with($uri, 'api/seller/'))
                || ! array_intersect($methods, ['POST', 'PUT', 'PATCH', 'DELETE'])) continue;
            if (str_contains($uri, '{') || $resolver->supportsPath($uri) || $snapshots->handlesPath($uri) || ActivityLogMiddleware::isNotLoggedPath($uri)) continue;
            $missing[] = $uri;
        }

        $this->assertSame([], $missing, 'Unclassified console writes: '.implode(', ', $missing));
    }
}

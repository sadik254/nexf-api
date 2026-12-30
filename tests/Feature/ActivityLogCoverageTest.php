<?php

namespace Tests\Feature;

use App\Http\Middleware\ActivityLogMiddleware;
use App\Services\ActivityLogSubjectResolver;
use App\Services\SettingsActivitySnapshotService;
use Tests\TestCase;

class ActivityLogCoverageTest extends TestCase
{
    private const EXPLICIT_ACTIONS = ['api/admin/media/trash/empty', 'api/seller/media/trash/empty'];
    /** Nested write routes must audit their innermost bound record. */
    private const NESTED_SUBJECTS = [
        'api/admin/sellers/{seller}/products/{product}' => 'product',
        'api/admin/sellers/{seller}/products/{product}/delete' => 'product',
        'api/admin/products/{product}/variations/{variation}' => 'variation',
        'api/admin/products/{product}/variations/{variation}/delete' => 'variation',
        'api/admin/products/{product}/variations/{variation}/lots' => 'variation',
        'api/admin/products/{product}/variations/{variation}/consume' => 'variation',
        'api/seller/products/{product}/variations/{variation}' => 'variation',
        'api/seller/products/{product}/variations/{variation}/delete' => 'variation',
        'api/seller/products/{product}/variations/{variation}/lots' => 'variation',
        'api/seller/products/{product}/variations/{variation}/consume' => 'variation',
        'api/admin/orders/{order}/items/{item}/fulfillment' => 'item',
        'api/admin/orders/{order}/groups/{group}/fulfillment' => 'group',
        'api/admin/orders/{order}/groups/{group}/delivery-result' => 'group',
        'api/seller/orders/{order}/groups/{group}/delivery-result' => 'group',
        'api/admin/orders/{order}/items/{item}/reconcile-return' => 'item',
        'api/admin/sellers/{seller}/orders/{order}/cancel' => 'order',
        'api/admin/sellers/{seller}/orders/{order}/items/{item}/fulfillment' => 'item',
        'api/admin/homepage/offer-sets/{offerSet}/blocks/{block}/delete' => 'block',
        'api/seller/orders/{order}/items/{item}/fulfillment' => 'item',
        'api/seller/orders/{order}/groups/{group}' => 'group',
        'api/seller/orders/{order}/groups/{group}/cancel' => 'group',
        'api/seller/orders/{order}/groups/{group}/fulfillment' => 'group',
    ];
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
            if (str_contains($uri, '{') || $resolver->supportsPath($uri) || $snapshots->handlesPath($uri) || ActivityLogMiddleware::isNotLoggedPath($uri) || in_array($uri, self::EXPLICIT_ACTIONS, true)) continue;
            $missing[] = $uri;
        }

        $this->assertSame([], $missing, 'Unclassified console writes: '.implode(', ', $missing));
    }

    public function test_every_nested_console_write_route_declares_its_subject_parameter(): void
    {
        $missing = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if ((! str_starts_with($uri, 'api/admin/') && ! str_starts_with($uri, 'api/seller/')) || substr_count($uri, '{') < 2
                || ! array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE'])) continue;
            if (! array_key_exists($uri, self::NESTED_SUBJECTS)) $missing[] = $uri;
        }
        $this->assertSame([], $missing, 'Nested console writes need an explicit audit subject: '.implode(', ', $missing));
    }
}

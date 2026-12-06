<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Models\Seller;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use App\Services\AuditLogService;
use App\Services\ActivityLogSubjectResolver;
use App\Services\SettingsActivitySnapshotService;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ActivityLogMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $write = in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && (str_starts_with($request->path(), 'api/admin/') || str_starts_with($request->path(), 'api/seller/'))
            && ! self::isNotLoggedPath($request->path());
        $models = $write ? collect($request->route()?->parameters() ?? [])->filter(fn ($value) => $value instanceof Model) : collect();
        $subject = $models->first(fn ($value) => $value instanceof OrderItem)
            ?? $models->first(fn ($value) => $value instanceof OrderStoreGroup)
            ?? $models->first();
        $before = $subject instanceof Model ? $subject->getAttributes() : [];
        $relatedBefore = $subject instanceof OrderStoreGroup
            ? $subject->items()->get(['id', 'product_name', 'variation_labels', 'fulfillment_status'])->keyBy('id')->map->getAttributes()->all()
            : [];
        $settingsBefore = $write ? app(SettingsActivitySnapshotService::class)->capture($request) : null;

        $response = $next($request);

        $actor = $request->attributes->get('seller_staff') ?? $request->user();
        $isConsole = $actor instanceof Admin || $actor instanceof Seller || $request->attributes->has('seller_staff');
        if ($isConsole && $write && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300 && ! $request->attributes->get('activity_logged')) {
            if ($settingsBefore) app(AuditLogService::class)->recordSettings($request, $settingsBefore['label'], $settingsBefore['value'], app(SettingsActivitySnapshotService::class)->capture($request)['value'] ?? [], $request->path() === 'api/admin/roles' ? 'roles.updated' : 'settings.updated');
            else {
                $subject ??= app(ActivityLogSubjectResolver::class)->fromResponse($request->path(), $response);
                app(AuditLogService::class)->recordAutomatic($request, $subject, $before, $relatedBefore);
            }
        }

        return $response;
    }

    /** Per-login, authentication, preview, and upload calls do not describe a shared console change. */
    public static function isNotLoggedPath(string $path): bool
    {
        return (bool) preg_match('~^api/(?:admin|seller)/(?:login|logout|forgot-password|check-reset-code|reset-password|create|chat-attachments|support-attachments|homepage/preview-products|notifications(?:/|$)|notification-preferences|me(?:/|$)|staff/me(?:/|$))~', $path);
    }
}

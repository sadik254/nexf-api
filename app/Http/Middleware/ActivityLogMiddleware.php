<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Models\Seller;
use App\Services\AuditLogService;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ActivityLogMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $write = in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && (str_starts_with($request->path(), 'api/admin/') || str_starts_with($request->path(), 'api/seller/'));
        $subject = $write ? collect($request->route()?->parameters() ?? [])->first(fn ($value) => $value instanceof Model) : null;
        $before = $subject instanceof Model ? $subject->getAttributes() : [];

        $response = $next($request);

        $actor = $request->attributes->get('seller_staff') ?? $request->user();
        $isConsole = $actor instanceof Admin || $actor instanceof Seller || $request->attributes->has('seller_staff');
        if ($isConsole && $write && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300 && ! $request->attributes->get('activity_logged')) {
            app(AuditLogService::class)->recordAutomatic($request, $subject, $before);
        }

        return $response;
    }
}

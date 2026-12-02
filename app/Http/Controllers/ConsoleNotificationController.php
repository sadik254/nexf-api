<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\ConsoleNotification;
use App\Models\Reseller;
use App\Models\Seller;
use App\Services\ConsoleNotificationPreferenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConsoleNotificationController extends Controller
{
    public function __construct(private ConsoleNotificationPreferenceService $preferences) {}

    public function index(Request $request, string $audience): JsonResponse
    {
        [$type, $id] = $this->recipient($request, $audience);
        $this->pruneExpired($type, $id);
        $perPage = min(100, max(1, (int) $request->query('per_page', 25)));
        $query = $this->visibleQuery($request, $audience, $type, $id)->latest();
        return response()->json(['unread_count' => (clone $query)->whereNull('read_at')->count(), 'notifications' => $query->paginate($perPage)]);
    }

    public function read(Request $request, string $audience, ConsoleNotification $notification): JsonResponse
    {
        [$type, $id] = $this->recipient($request, $audience);
        abort_unless($this->visibleQuery($request, $audience, $type, $id)->whereKey($notification->id)->exists(), 404);
        $notification->update(['read_at' => $notification->read_at ?? now()]);
        return response()->json(['message' => 'Notification marked as read.']);
    }

    public function readAll(Request $request, string $audience): JsonResponse
    {
        [$type, $id] = $this->recipient($request, $audience);
        $this->visibleQuery($request, $audience, $type, $id)->whereNull('read_at')->update(['read_at' => now()]);
        return response()->json(['message' => 'Notifications marked as read.']);
    }

    public function clear(Request $request, string $audience): JsonResponse
    {
        [$type, $id] = $this->recipient($request, $audience);
        $this->visibleQuery($request, $audience, $type, $id)->delete();
        return response()->json(['message' => 'Notifications cleared.']);
    }

    private function recipient(Request $request, string $audience): array
    {
        $actor = $request->user();
        return match ($audience) {
            'admin' => $actor instanceof Admin ? ['admin', $actor->id] : abort(403),
            'seller' => $actor instanceof Seller ? ['seller', $actor->id] : abort(403),
            'reseller' => $actor instanceof Reseller ? ['reseller', $actor->id] : abort(403),
            default => abort(404),
        };
    }

    private function visibleQuery(Request $request, string $audience, string $type, int $id)
    {
        $query = ConsoleNotification::query()->where('recipient_type', $type)->where('recipient_id', $id);
        if ($audience === 'reseller') return $query;
        $actor = $audience === 'seller' ? ($request->attributes->get('seller_staff') ?? $request->user()) : $request->user();
        $known = $this->preferences->knownTypes();
        $visible = $this->preferences->visibleBellTypes($actor);
        return $query->where(fn ($rows) => $rows->whereNotIn('type', $known)->orWhereIn('type', $visible));
    }

    /**
     * Retention is intentionally lazy: it runs only when its owner opens the
     * bell, so no scheduler or background worker is required.
     */
    private function pruneExpired(string $type, int $id): void
    {
        ConsoleNotification::query()
            ->where('recipient_type', $type)
            ->where('recipient_id', $id)
            ->where(function ($query): void {
                $query->where('read_at', '<', now()->subDays(30))
                    ->orWhere('created_at', '<', now()->subDays(90));
            })
            ->delete();
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\Seller;
use App\Services\ConsoleNotificationPreferenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ConsoleNotificationPreferenceController extends Controller
{
    public function __construct(private ConsoleNotificationPreferenceService $preferences) {}

    public function show(Request $request, string $audience): JsonResponse
    {
        return response()->json(['preferences' => $this->preferences->preferences($this->actor($request, $audience))]);
    }

    public function save(Request $request, string $audience): JsonResponse
    {
        $data = $request->validate(['preferences' => ['required', 'array']]);
        foreach ($data['preferences'] as $kind => $values) {
            if (! is_array($values) || array_diff(array_keys($values), ['email', 'bell']) || $values === []) {
                throw ValidationException::withMessages(["preferences.{$kind}" => ['Each preference must contain email and/or bell.']]);
            }
            foreach ($values as $key => $value) if (! is_bool($value)) throw ValidationException::withMessages(["preferences.{$kind}.{$key}" => ['The value must be true or false.']]);
        }
        return response()->json(['preferences' => $this->preferences->save($this->actor($request, $audience), $data['preferences'])]);
    }

    private function actor(Request $request, string $audience): object
    {
        if ($audience === 'admin' && $request->user() instanceof Admin) return $request->user();
        if ($audience === 'seller' && $request->user() instanceof Seller) return $request->attributes->get('seller_staff') ?? $request->user();
        abort(403);
    }
}

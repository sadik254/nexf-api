<?php

namespace App\Http\Controllers;

use Illuminate\Validation\ValidationException;

use App\Models\OrderItem;
use App\Models\Reseller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use App\Services\PasswordResetCodeService;
use Illuminate\Support\Carbon;

class ResellerController extends Controller
{
    use \App\Http\Controllers\Concerns\HandlesEmailChange;
    public function __construct(private PasswordResetCodeService $passwordResets) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $reseller = Reseller::where('email', $data['email'])->first();
        if (!$reseller || !$reseller->password || !Hash::check($data['password'], $reseller->password)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }
        if (!$reseller->is_active) return response()->json(['message' => 'Account is inactive.'], 403);
        $reseller->setAttribute('role', 'reseller')->setAttribute('store_id', null)->setAttribute('permissions', $reseller->permissions());
        return response()->json(['token' => $reseller->createToken('reseller-api', ['reseller'])->plainTextToken, 'reseller' => $reseller]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);
        $reseller = Reseller::where('email', $data['email'])->first();
        if ($reseller && ! $reseller->is_active) return $this->suspendedResetResponse();
        if ($reseller) $this->passwordResets->send($reseller, 'reseller');
        return response()->json(['message' => 'If that email exists, a code has been sent.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email'], 'code' => ['required', 'digits:6'], 'password' => ['required', 'string', 'min:8', 'confirmed']]);
        $reseller = Reseller::where('email', $data['email'])->first();
        if (!$reseller) return response()->json($this->passwordResets->failurePayload(PasswordResetCodeService::INVALID), 422);
        $status = $this->passwordResets->inspect($reseller, 'reseller', $data['code']);
        if ($status === PasswordResetCodeService::INVALID) return response()->json($this->passwordResets->failurePayload($status), 422);
        if (! $reseller->is_active) return $this->suspendedResetResponse();
        if ($status !== PasswordResetCodeService::VALID || !$this->passwordResets->consume($reseller, 'reseller', $data['code'])) return response()->json($this->passwordResets->failurePayload($status), 422);
        $reseller->forceFill(['password' => $data['password']])->save();
        $reseller->tokens()->delete();
        app(\App\Services\AccountSecurityMailService::class)->passwordChanged($reseller, 'reset', $request->ip());
        return response()->json(['message' => 'Password set successfully.']);
    }

    private function suspendedResetResponse(): JsonResponse
    {
        return response()->json(['message' => 'Your account is suspended. Please contact support.', 'code' => 'account_suspended'], 403);
    }

    public function me(Request $request): JsonResponse
    {
        $reseller = $request->user();
        if (!$reseller || !$reseller->is_active) return response()->json(['message' => 'Unauthorized.'], 401);
        $data = $request->validate(['month' => ['sometimes', 'date_format:Y-m']]);
        $month = isset($data['month']) ? now()->createFromFormat('Y-m', $data['month']) : now();
        $result=$this->withMonth($reseller, $month->copy()->startOfMonth(), $month->copy()->endOfMonth()); $result->setAttribute('role','reseller')->setAttribute('store_id',null)->setAttribute('permissions',$reseller->permissions()); return response()->json($result);
    }

    public function commissionPeriod(Request $request): JsonResponse
    {
        $reseller = $request->user();
        if (!$reseller || !$reseller->is_active) return response()->json(['message' => 'Unauthorized.'], 401);
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m'],
            'to' => ['required', 'date_format:Y-m', 'after_or_equal:from'],
        ]);
        $from = Carbon::createFromFormat('Y-m', $data['from'])->startOfMonth();
        $to = Carbon::createFromFormat('Y-m', $data['to'])->startOfMonth();
        if ($from->diffInMonths($to) > 23) return response()->json(['message' => 'Select a range of 24 months or less.'], 422);
        $months = [];
        for ($month = $from->copy(); $month->lte($to); $month->addMonth()) {
            $row = $this->withMonth(clone $reseller, $month->copy()->startOfMonth(), $month->copy()->endOfMonth());
            $months[] = [
                'month' => $month->format('Y-m'),
                'units' => (int) $row->units_this_month,
                'sales' => (float) $row->sales_this_month,
                'target_met' => (bool) $row->target_met,
                'commission_earned' => (float) $row->commission_earned,
                'potential_commission' => (float) $row->potential_commission,
            ];
        }
        return response()->json([
            'from' => $data['from'], 'to' => $data['to'],
            'reseller' => $reseller,
            'months' => $months,
            'units' => array_sum(array_column($months, 'units')),
            'sales' => round(array_sum(array_column($months, 'sales')), 2),
            'commission_earned' => round(array_sum(array_column($months, 'commission_earned')), 2),
            'months_on_target' => count(array_filter($months, fn (array $month) => $month['target_met'])),
        ]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $reseller = $request->user();
        $data = $request->validate(['current_password' => ['required', 'string'], 'new_password' => ['required', 'string', 'min:8', 'confirmed']]);
        if (!Hash::check($data['current_password'], $reseller->password ?? '')) return response()->json(['message' => 'Current password is incorrect.'], 422);
        if ($data['current_password'] === $data['new_password']) return response()->json(['message' => 'New password must be different from current password.'], 422);
        $reseller->forceFill(['password' => $data['new_password']])->save();
        $reseller->tokens()->delete();
        app(\App\Services\AccountSecurityMailService::class)->passwordChanged($reseller, 'settings', $request->ip());
        return response()->json(['message' => 'Password updated successfully.']);
    }

    public function updateMe(Request $request): JsonResponse
    {
        $reseller = $request->user();
        abort_unless($reseller instanceof Reseller && $reseller->is_active, 403);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('resellers', 'email')->ignore($reseller->id)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32', Rule::unique('resellers', 'phone')->ignore($reseller->id)],
            'address_line' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address_area' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address_district' => ['sometimes', 'nullable', 'string', 'max:255'],
            'image' => ['sometimes', 'file', 'image', 'max:5120'],
            'image_media_id' => ['sometimes', 'nullable', 'integer', 'exists:media_assets,id'],
            'image_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'clear_image' => ['sometimes', 'boolean'],
        ]);
        $oldImage = $reseller->image;
        if (array_key_exists('email', $data) && strcasecmp((string) $data['email'], (string) $reseller->email) !== 0) throw ValidationException::withMessages(['email' => ['Verify the new email to change it.']]);
        unset($data['email']);
        if (!empty($data['clear_image'])) $data['image'] = null;
        if ($request->hasFile('image')) $data['image'] = app(\App\Services\MediaUploadService::class)->upload($request->file('image'));
        elseif (!empty($data['image_media_id']) || !empty($data['image_url'])) $data['image'] = app(\App\Services\LibraryMediaService::class)->image($data['image_media_id'] ?? null, $data['image_url'] ?? null);
        unset($data['image_media_id'], $data['image_url'], $data['clear_image']);
        $reseller->fill($data)->save();
        app(\App\Services\ProfilePhotoCleanupService::class)->deleteIfOrphaned($oldImage, $reseller->image);
        return response()->json($reseller->fresh());
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();
        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $from = now()->startOfMonth();
        $to = now()->endOfMonth();
        $rows = Reseller::query()->when($search !== '', fn ($q) => $q->where(fn ($m) => $m->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))
            ->withCount('customers')->latest()->paginate(min(100, max(1, (int) $request->query('per_page', 25))));
        $rows->getCollection()->transform(fn (Reseller $reseller) => $this->withMonth($reseller, $from, $to));
        return response()->json($rows);
    }

    public function store(Request $request): JsonResponse
    {
        $reseller = Reseller::create($this->adminProfileImageData($request, $this->validated($request)));
        $this->passwordResets->send($reseller, 'reseller');
        $reseller->setAttribute('invite_sent', true);
        return response()->json($this->withMonth($reseller, now()->startOfMonth(), now()->endOfMonth()), 201);
    }

    public function update(Request $request, Reseller $reseller): JsonResponse
    {
        $oldImage = $reseller->image;
        $reseller->update($this->adminProfileImageData($request, $this->validated($request, false)));
        app(\App\Services\ProfilePhotoCleanupService::class)->deleteIfOrphaned($oldImage, $reseller->image);
        return response()->json($this->withMonth($reseller->refresh(), now()->startOfMonth(), now()->endOfMonth()));
    }

    public function destroy(Reseller $reseller): JsonResponse
    {
        $reseller->delete();
        return response()->json(['message' => 'Reseller removed.']);
    }

    public function commission(Request $request): JsonResponse
    {
        $month = $request->query('month');
        $from = $month ? now()->createFromFormat('Y-m', $month)->startOfMonth() : now()->startOfMonth();
        $to = $from->copy()->endOfMonth();
        $resellers = Reseller::query()
            ->where(fn ($query) => $query->where('is_active', true)
                ->orWhereHas('orders', fn ($orders) => $orders->withTrashed()->whereBetween('orders.created_at', [$from, $to])))
            ->get()->map(fn (Reseller $reseller) => $this->withMonth($reseller, $from, $to));
        return response()->json(['month' => $from->format('Y-m'), 'resellers' => $resellers, 'commission_total' => round($resellers->sum('commission_earned'), 2)]);
    }

    private function validated(Request $request, bool $creating = true): array
    {
        $email = [($creating ? 'required' : 'sometimes'), 'email', 'max:255', Rule::unique('resellers', 'email')->ignore($request->route('reseller'))];
        return $request->validate([
            'name' => [($creating ? 'required' : 'sometimes'), 'string', 'max:255'], 'email' => $email,
            'phone' => ['nullable', 'string', 'max:32'], 'location' => ['nullable', 'string', 'max:255'], 'address_line' => ['nullable', 'string', 'max:255'], 'address_area' => ['nullable', 'string', 'max:255'], 'address_district' => ['nullable', 'string', 'max:255'],
            'commission_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'], 'monthly_target' => ['sometimes', 'integer', 'min:0', 'max:1000000'], 'is_active' => ['sometimes', 'boolean'],
            'image' => ['sometimes', 'file', 'image', 'max:5120'], 'clear_image' => ['sometimes', 'boolean'],
        ]);
    }

    private function adminProfileImageData(Request $request, array $data): array
    {
        if (! empty($data['clear_image'])) $data['image'] = null;
        if ($request->hasFile('image')) $data['image'] = app(\App\Services\MediaUploadService::class)->upload($request->file('image'));
        unset($data['clear_image']);

        return $data;
    }

    private function withMonth(Reseller $reseller, $from, $to): Reseller
    {
        $totals = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.reseller_id', $reseller->id)->whereBetween('orders.created_at', [$from, $to])->whereIn('orders.status', ['delivered', 'completed'])
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) units, COALESCE(SUM(order_items.line_subtotal), 0) sales, COALESCE(SUM(order_items.line_subtotal * COALESCE(orders.reseller_commission_rate, ?)/100), 0) commission, COALESCE(MAX(orders.reseller_monthly_target), ?) target', [$reseller->commission_rate, $reseller->monthly_target])->first();
        $adjustment = app(\App\Services\ResellerSaleAdjustmentService::class)->forPeriod($reseller, $from, $to);
        $units = max(0, (int) $totals->units + $adjustment['units']); $sales = (float) $totals->sales + $adjustment['sales'];
        $commission = (float) $totals->commission + $adjustment['commission'];
        $reseller->setAttribute('units_this_month', $units);
        $reseller->setAttribute('sales_this_month', round($sales, 2));
        $reseller->setAttribute('potential_commission', round($commission, 2));
        $target = (int) $totals->target;
        $reseller->setAttribute('target_met', $units >= $target);
        $reseller->setAttribute('commission_earned', $units >= $target ? round($commission, 2) : 0);
        return $reseller;
    }

    protected function emailChangeKey(): string { return 'reseller'; }
}

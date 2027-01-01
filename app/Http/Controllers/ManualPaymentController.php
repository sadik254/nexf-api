<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\SiteSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Services\ManualPaymentExpiryService;
use App\Services\FraudGuardService;
use App\Services\MediaUploadService;
use App\Http\Controllers\OrderController;

/**
 * Persists the details for offline manual payments, including Bangla QR.
 * Staff still verify the transfer before marking an order paid.
 */
class ManualPaymentController extends Controller
{
    public function __construct(private ManualPaymentExpiryService $expiry, private MediaUploadService $uploads) {}
    private const METHODS = ['bangla_qr', 'bkash', 'nagad', 'rocket', 'upay', 'bank'];

    public function accounts(): JsonResponse
    {
        return response()->json(SiteSetting::find('payment_accounts')?->payload ?? []);
    }

    public function saveAccounts(Request $request): JsonResponse
    {
        abort_unless($request->user() instanceof Admin, 403);

        $data = $request->validate([
            'accounts' => ['present', 'array', 'max:6'],
            'accounts.*.id' => ['required', Rule::in(self::METHODS), 'distinct'],
            'accounts.*.enabled' => ['required', 'boolean'],
            'accounts.*.number' => ['nullable', 'string', 'max:60'],
            'accounts.*.accountType' => ['nullable', Rule::in(['Personal', 'Agent', 'Merchant'])],
            'accounts.*.accountName' => ['nullable', 'string', 'max:120'],
            'accounts.*.bankName' => ['nullable', 'string', 'max:120'],
            'accounts.*.branch' => ['nullable', 'string', 'max:120'],
            'accounts.*.routing' => ['nullable', 'string', 'max:30'],
            'accounts.*.note' => ['nullable', 'string', 'max:300'],
            'accounts.*.qrImage' => ['nullable', 'string', 'max:2048'],
        ]);

        foreach ($data['accounts'] as $index => $account) {
            if ($account['id'] === 'bangla_qr' && $account['enabled'] && blank($account['qrImage'] ?? null)) {
                throw ValidationException::withMessages(["accounts.{$index}.qrImage" => 'Bangla QR needs a QR image when it is on.']);
            }
            if ($account['id'] === 'bangla_qr' && filled($account['qrImage'] ?? null) && ! $this->isQrImage($account['qrImage'])) {
                throw ValidationException::withMessages(["accounts.{$index}.qrImage" => 'Use a PNG or SVG from the media library.']);
            }
            if ($account['id'] !== 'bangla_qr' && $account['enabled'] && blank($account['number'] ?? null)) {
                throw ValidationException::withMessages(["accounts.{$index}.number" => 'A method that is on needs a number to pay to.']);
            }
        }

        // Laravel's empty-string-to-null middleware would otherwise
        // violate the frontend contract, where every account has a string
        // `number` field even while it is disabled.
        $data['accounts'] = array_map(function (array $account): array {
            if ($account['id'] === 'bangla_qr') {
                $account['number'] = '';
                unset($account['note']);
            } else {
                $account['number'] = (string) ($account['number'] ?? '');
            }
            return $account;
        }, $data['accounts']);

        SiteSetting::updateOrCreate(['key' => 'payment_accounts'], ['payload' => $data['accounts']]);

        return response()->json($data['accounts']);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $this->authorizeByPhone($request, $order);

        return response()->json($this->state($order));
    }

    public function submit(Request $request, Order $order): JsonResponse
    {
        $this->authorizeByPhone($request, $order);
        if ($this->expiry->isExpired($order)) {
            $this->expiry->cancelIfExpired($order);
            throw ValidationException::withMessages(['payment' => ['This order is closed.']]);
        }
        abort_if($order->payment_received_at, 422, 'This payment is already confirmed.');

        // COD stays payable until a parcel is packed. This lets a shopper pay
        // after staff confirms an order, but never after fulfilment starts.
        $codPrepay = $order->payment_method_code === 'cod'
            && in_array($order->status, ['pending', 'confirmed'], true)
            && (float) ($order->paid_amount ?? 0) <= 0
            && $request->filled('method');
        abort_unless($codPrepay || in_array($order->payment_method_code, self::METHODS, true), 422, 'This order is not paid by manual transfer.');
        abort_if(in_array($order->status, ['cancelled', 'delivered'], true), 422, 'This order is closed.');
        abort_if($codPrepay && $this->hasPackedFulfilment($order), 422, 'This order is already packed.');

        $enabledMethods = collect(SiteSetting::find('payment_accounts')?->payload ?? [])
            ->filter(fn (array $account): bool => !empty($account['enabled'])
                && (($account['id'] ?? null) === 'bangla_qr'
                    ? filled($account['qrImage'] ?? null)
                    : filled($account['number'] ?? null)))
            ->pluck('id')
            ->all();
        $switch = $request->validate([
            'method' => ['nullable', Rule::in(array_values(array_intersect(self::METHODS, $enabledMethods)))],
        ]);

        if (!empty($switch['method']) && $switch['method'] !== $order->payment_method_code) {
            abort_if($order->status !== 'pending' && !$codPrepay, 422, 'This order is already confirmed.');
            $method = PaymentMethod::query()->active()->where('code', $switch['method'])->firstOrFail();
            $order->forceFill([
                'payment_method_id' => $method->id,
                'payment_method_code' => $method->code,
                'payment_method_name' => $method->name,
            ]);
        }

        $data = $request->validate([
            // A reference is optional for bank transfers and wallet payments.
            'reference' => ['nullable', 'string', 'min:6', 'max:60', 'regex:/^[A-Za-z0-9-]+$/'],
            // Wallet transfers identify the sending number; bank transfers use
            // the shopper's bank name instead.
            'sender' => in_array($order->payment_method_code, ['bank', 'bangla_qr'], true)
                ? ['required', 'string', 'min:2', 'max:40']
                : ['required', 'string', 'regex:/^(\+?88)?01[3-9]\d{8}$/'],
            'amount' => ['nullable', 'numeric', 'min:1', 'max:'.$this->payable($order)],
        ]);

        $order->forceFill([
            'payment_reference' => isset($data['reference']) ? strtoupper($data['reference']) : null,
            'payment_sender' => $data['sender'],
            'payment_amount' => $data['amount'] ?? $this->payable($order),
            'payment_submitted_at' => now(),
        ])->save();
        app(\App\Services\ConsoleNotificationService::class)->manualPayment($order);

        return response()->json($this->state($order->fresh()));
    }

    public function clear(Request $request, Order $order): JsonResponse
    {
        $admin = $request->user();
        abort_if($admin instanceof Admin && $admin->isModerator() && (int) $order->created_by_admin_id !== (int) $admin->id, 404);
        abort_unless(in_array($order->payment_method_code, self::METHODS, true), 422, 'This order is not paid by manual transfer.');

        \Illuminate\Support\Facades\DB::transaction(function () use ($order): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->refunded_at || $locked->credited_amount > 0 || \App\Models\ReturnRequest::query()->where('order_id', $locked->id)->where('status', 'refunded')->exists()) {
                throw ValidationException::withMessages(['payment' => ['A payment cannot be deleted after money has been refunded.']]);
            }
            $locked->forceFill([
                'payment_reference' => null,
                'payment_sender' => null,
                'payment_amount' => null,
                'payment_submitted_at' => null,
                'paid_amount' => 0,
            ])->save();
        });

        return response()->json([
            'message' => 'Payment deleted.',
            'order' => $order->fresh()->load(['customer', 'items', 'storeGroups', 'paymentMethod', 'shippingMethod', 'coupon']),
        ]);
    }

    public function reject(Request $request, Order $order): JsonResponse
    {
        $admin = $request->user();
        abort_unless($admin instanceof Admin, 403);
        abort_if($admin->isModerator() && (int) $order->created_by_admin_id !== (int) $admin->id, 404);
        abort_if($admin->isHouseStaff() && ! $order->storeGroups()->where('ships_by', 'nexf')->exists(), 404);
        abort_unless(in_array($order->status, ['pending', 'cancelled'], true)
            && in_array($order->payment_method_code, self::METHODS, true)
            && (filled($order->payment_reference) || filled($order->payment_sender))
            && (float) ($order->paid_amount ?? 0) <= 0,
            422,
            'Only an unpaid submitted manual payment can be rejected.');

        $cancelled = $order->status === 'cancelled'
            ? \Illuminate\Support\Facades\DB::transaction(function () use ($order) {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                abort_unless($locked->status === 'cancelled' && (float) ($locked->paid_amount ?? 0) <= 0, 422, 'Only an unpaid submitted manual payment can be rejected.');
                $locked->update(['payment_rejected_at' => now()]);
                return $locked->fresh();
            })
            : app(OrderController::class)->cancelOrder($order, $admin, 'admin', ['payment_rejected_at' => now()]);
        app(\App\Services\OrderNotificationService::class)->paymentRejected($cancelled);
        return response()->json(['message' => 'Payment rejected and order cancelled.', 'order' => $cancelled->load('cancelledByAdmin:id,name,role')]);
    }

    public function switchToCod(Request $request, Order $order): JsonResponse
    {
        $this->authorizeByPhone($request, $order);
        abort_unless($order->status === 'pending' && in_array($order->payment_method_code, self::METHODS, true), 422, 'This order cannot be changed to Cash on Delivery.');
        abort_if(filled($order->payment_reference) || filled($order->payment_sender) || (float) ($order->paid_amount ?? 0) > 0, 422, 'A submitted or confirmed payment cannot be changed to Cash on Delivery.');
        abort_if($order->stock_request || $order->items()->where('awaiting_stock', true)->exists(), 422, 'Cash on Delivery is not available for stock requests.');
        $method = PaymentMethod::query()->active()->where('code', 'cod')->first();
        abort_unless($method, 422, 'Cash on Delivery is not available right now.');
        app(FraudGuardService::class)->assertCodAllowed($order->shipping_phone, (float) $order->total);
        $order->forceFill([
            'payment_method_id' => $method->id,
            'payment_method_code' => $method->code,
            'payment_method_name' => $method->name,
        ])->save();
        return response()->json($this->state($order->fresh()));
    }

    private function authorizeByPhone(Request $request, Order $order): void
    {
        $digits = fn (?string $phone): string => substr(preg_replace('/\\D/', '', (string) $phone), -10);
        $phone = $request->input('phone', $request->query('phone'));

        abort_unless($phone && $digits($phone) === $digits($order->shipping_phone), 404);
    }

    private function state(Order $order): array
    {
        $state = [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'payment_method_code' => $order->payment_method_code,
            'payment_method_name' => $order->payment_method_name,
            'total' => $order->total,
            'wallet_amount' => $order->wallet_amount,
            'previous_balance' => $order->previous_balance,
            'payable' => $this->payable($order),
            'paid_amount' => $order->paid_amount,
            'payment_reference' => $order->payment_reference,
            'payment_sender' => $order->payment_sender,
            'payment_amount' => $order->payment_amount,
            'payment_submitted_at' => $order->payment_submitted_at,
            'payment_received_at' => $order->payment_received_at,
            'payment_rejected_at' => $order->payment_rejected_at,
        ];
        if (request()->is('api/admin/*') && request()->user() instanceof Admin) {
            $state['payment_received_by'] = app(\App\Services\ConsoleActorService::class)->visible('admin', $order->payment_received_by_admin_id, request());
        }
        return $state;
    }

    private function payable(Order $order): float
    {
        return max(0, round((float) $order->total - (float) ($order->wallet_amount ?? 0) + (float) ($order->previous_balance ?? 0), 2));
    }

    /** Any line or parcel at Packed and beyond closes the COD pay-now window. */
    private function hasPackedFulfilment(Order $order): bool
    {
        $statuses = ['packed', 'shipped', 'delivered', 'return_pending', 'returned'];
        return $order->items()->whereIn('fulfillment_status', $statuses)->exists()
            || $order->storeGroups()->whereIn('status', $statuses)->exists();
    }

    private function isQrImage(string $url): bool
    {
        if (preg_match('#^/assets/[A-Za-z0-9._/-]+\.(?:png|svg)$#i', $url)) {
            return true;
        }

        $path = (string) parse_url($url, PHP_URL_PATH);

        return preg_match('/\.(?:png|svg)$/i', $path) === 1 && $this->uploads->isR2Original($url);
    }
}

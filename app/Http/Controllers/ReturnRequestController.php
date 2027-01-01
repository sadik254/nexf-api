<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\OrderItem;
use App\Models\ReturnRequest;
use App\Models\Seller;
use App\Models\SupportTicket;
use App\Models\CustomerWalletTransaction;
use App\Services\InventoryService;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReturnRequestController extends Controller
{
    public function __construct(private InventoryService $inventory) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate(['status' => ['sometimes', Rule::in(['requested', 'approved', 'rejected', 'returning', 'in_transit', 'received', 'refunded', 'exchanged', 'cancelled'])], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $query = ReturnRequest::query()->with(['item:id,order_id,product_id,product_slug,product_name,product_thumbnail,variation_image,line_image,quantity,unit_selling_price', 'order:id,order_number', 'customer:id,name,email', 'seller:id,store_name'])->latest();
        if ($actor instanceof Customer) $query->where('customer_id', $actor->id);
        if ($actor instanceof Seller) $query->where('seller_id', $actor->id);
        if (isset($data['status'])) $query->where('status', $data['status']);
        $rows = $query->paginate($data['per_page'] ?? 20);
        if ($actor instanceof Admin) $rows->getCollection()->each(fn (ReturnRequest $return) => $return->makeVisible(['refunded_method', 'refunded_number', 'refunded_reference']));
        if (!($actor instanceof Admin)) $rows->getCollection()->each(fn (ReturnRequest $return) => $return->makeHidden('staff_note'));
        return response()->json($rows);
    }

    public function show(Request $request, ReturnRequest $returnRequest): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authorizeRequest($actor, $returnRequest);
        $return = $returnRequest->load([
            'item',
            'order:id,order_number,customer_id,payment_method_id,payment_method_name,payment_status,total,shipping_name,shipping_phone,shipping_email,shipping_address,status,created_at',
            'order.paymentMethod:id,name,code',
            'exchangeOrder:id,order_number,status,total,exchange_for',
            'customer:id,name,email,phone',
            'seller:id,store_name',
            'ticket:id,subject',
        ]);
        if ($actor instanceof Admin) $return->makeVisible(['refunded_method', 'refunded_number', 'refunded_reference']);
        if (!($actor instanceof Admin)) $return->makeHidden('staff_note');
        return response()->json($return);
    }

    public function store(Request $request): JsonResponse
    {
        $customer = $this->actor($request);
        abort_unless($customer instanceof Customer, 403);
        $data = $request->validate([
            'order_item_id' => ['required', 'integer', 'exists:order_items,id'],
            'submission_reference' => ['nullable', 'string', 'max:80'],
            'support_ticket_id' => ['nullable', 'integer', 'exists:support_tickets,id'],
            'type' => ['required', Rule::in(['refund', 'exchange'])],
            'quantity' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:3000'],
            'refund_to' => ['sometimes', Rule::in(['original', 'balance'])],
            'attachments' => ['sometimes', 'array', 'max:6'],
            'attachments.*' => ['required', 'url', 'max:1000', 'regex:/^https:\\/\\//'],
        ]);
        $item = OrderItem::with('order:id,customer_id')->findOrFail($data['order_item_id']);
        abort_unless($item->order->customer_id === $customer->id, 404);
        if ($item->fulfillment_status !== 'delivered') throw ValidationException::withMessages(['order_item_id' => 'Only delivered items can be returned.']);
        if ($data['quantity'] > $item->quantity) throw ValidationException::withMessages(['quantity' => 'Quantity exceeds the delivered quantity.']);
        if (!empty($data['support_ticket_id'])) {
            $ticket = SupportTicket::where('customer_id', $customer->id)->findOrFail($data['support_ticket_id']);
            if ($ticket->order_id !== $item->order_id || ($ticket->seller_id && $ticket->seller_id !== $item->seller_id)) throw ValidationException::withMessages(['support_ticket_id' => 'The support ticket does not match this order and store.']);
        }
        $return = DB::transaction(function () use ($item, $customer, $data) {
            $lockedItem = OrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($lockedItem->fulfillment_status !== 'delivered') throw ValidationException::withMessages(['order_item_id' => 'Only delivered items can be returned.']);
            if (ReturnRequest::where('order_item_id', $lockedItem->id)->whereNotIn('status', ['rejected', 'cancelled'])->exists()) {
                throw ValidationException::withMessages(['order_item_id' => ['This order item already has a return or exchange request.']]);
            }
            $order = $lockedItem->order;
            $return = ReturnRequest::create(['order_item_id' => $lockedItem->id, 'order_id' => $lockedItem->order_id, 'customer_id' => $customer->id, 'seller_id' => $lockedItem->seller_id, 'support_ticket_id' => $data['support_ticket_id'] ?? null, 'submission_reference' => $data['submission_reference'] ?? null, 'type' => $data['type'], 'status' => 'requested', 'quantity' => $data['quantity'], 'reason' => trim($data['reason']), 'refund_to' => $order->refund_requires_manual ? 'original' : ($data['refund_to'] ?? 'balance'), 'attachments' => $data['attachments'] ?? [], 'return_address_name' => $order->shipping_name, 'return_address_phone' => $order->shipping_phone, 'return_address_email' => $order->shipping_email, 'return_address' => $order->shipping_address, 'return_address_area' => $order->shipping_area, 'return_address_district' => $order->shipping_district] + $this->routing($lockedItem));
            $return->update(['reference' => 'RET-' . str_pad((string) $return->id, 5, '0', STR_PAD_LEFT)]);
            return $return;
        });
        $return->load(['item', 'order:id,order_number', 'seller:id,store_name'])->makeHidden('staff_note');
        app(\App\Services\ConsoleNotificationService::class)->returnRequested($return->load('order:id,order_number'));
        return response()->json($return, 201);
    }

    public function storeBatch(Request $request): JsonResponse
    {
        $customer = $this->actor($request);
        abort_unless($customer instanceof Customer, 403);
        $data = $request->validate([
            'order_id' => ['required', 'integer', 'exists:orders,id'],
            'support_ticket_id' => ['nullable', 'integer', 'exists:support_tickets,id'],
            'type' => ['required', Rule::in(['refund', 'exchange'])],
            'reason' => ['required', 'string', 'max:3000'],
            'refund_to' => ['sometimes', Rule::in(['original', 'balance'])],
            'attachments' => ['sometimes', 'array', 'max:6'],
            'attachments.*' => ['required', 'url', 'max:1000', 'regex:/^https:\\/\\//'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.order_item_id' => ['required', 'integer', 'distinct', 'exists:order_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);
        $order = \App\Models\Order::query()->where('customer_id', $customer->id)->findOrFail($data['order_id']);
        $ticket = null;
        if (!empty($data['support_ticket_id'])) {
            $ticket = SupportTicket::query()->where('customer_id', $customer->id)->findOrFail($data['support_ticket_id']);
            if ((int) $ticket->order_id !== (int) $order->id) {
                throw ValidationException::withMessages(['support_ticket_id' => ['The support ticket does not match this order.']]);
            }
        }
        $returns = DB::transaction(function () use ($customer, $data, $order, $ticket) {
            $created = [];
            foreach ($data['items'] as $line) {
                $item = OrderItem::query()->where('order_id', $order->id)->whereKey($line['order_item_id'])->lockForUpdate()->firstOrFail();
                if ($item->fulfillment_status !== 'delivered') throw ValidationException::withMessages(['items' => ['Only delivered items can be returned.']]);
                if ($ticket?->seller_id && (int) $ticket->seller_id !== (int) $item->seller_id) throw ValidationException::withMessages(['support_ticket_id' => ['The support ticket does not match this item store.']]);
                if (ReturnRequest::query()->where('order_item_id', $item->id)->whereNotIn('status', ['rejected', 'cancelled'])->exists()) {
                    throw ValidationException::withMessages(['items' => ["{$item->product_name} already has a return or exchange request."]]);
                }
                $return = ReturnRequest::query()->create([
                    'order_item_id' => $item->id, 'order_id' => $order->id, 'customer_id' => $customer->id,
                    'seller_id' => $item->seller_id, 'support_ticket_id' => $ticket?->id,
                    'type' => $data['type'], 'status' => 'requested', 'quantity' => $line['quantity'],
                    'reason' => trim($data['reason']), 'refund_to' => $order->refund_requires_manual ? 'original' : ($data['refund_to'] ?? 'balance'),
                    'attachments' => $data['attachments'] ?? [], 'return_address_name' => $order->shipping_name,
                    'return_address_phone' => $order->shipping_phone, 'return_address_email' => $order->shipping_email,
                    'return_address' => $order->shipping_address, 'return_address_area' => $order->shipping_area,
                    'return_address_district' => $order->shipping_district,
                ] + $this->routing($item));
                $reference = 'RET-' . str_pad((string) $return->id, 5, '0', STR_PAD_LEFT);
                $return->update(['reference' => $reference, 'submission_reference' => $reference]);
                $created[] = $return;
            }
            return $created;
        });
        foreach ($returns as $return) { $return->load(['item', 'order:id,order_number', 'seller:id,store_name'])->makeHidden('staff_note'); app(\App\Services\ConsoleNotificationService::class)->returnRequested($return); }
        return response()->json(['reference' => $returns[0]->reference ?? null, 'data' => $returns], 201);
    }

    public function update(Request $request, ReturnRequest $returnRequest): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authorizeRequest($actor, $returnRequest);
        abort_if($actor instanceof Customer, 403);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['approved', 'rejected', 'returning', 'in_transit', 'received', 'refunded', 'exchanged', 'cancelled'])],
            'decision_note' => ['nullable', 'string', 'max:3000'],
            'staff_note' => ['nullable', 'string', 'max:3000'],
            'return_tracking' => ['nullable', 'string', 'max:255'],
            'return_courier' => ['nullable', 'string', 'max:150'],
            'outcome_reference' => ['nullable', 'string', 'max:255'],
            'refund_amount' => ['nullable', 'numeric', 'min:0'],
            'refund_to' => ['sometimes', Rule::in(['original', 'balance'])],
            'method' => ['sometimes', 'nullable', Rule::in(['bkash', 'nagad', 'rocket', 'upay', 'bank'])],
            'number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'exchange_order_id' => ['sometimes', 'nullable', 'integer', 'exists:orders,id'],
        ]);
        if (array_key_exists('staff_note', $data) && !($actor instanceof Admin)) {
            throw ValidationException::withMessages(['staff_note' => ['Only staff may add an internal note.']]);
        }
        if (array_key_exists('refund_to', $data) && ! ($actor instanceof Admin)) {
            throw ValidationException::withMessages(['refund_to' => ['Only NEXF staff may change the refund destination.']]);
        }
        if (!isset($data['status'])) {
            if (!array_key_exists('decision_note', $data) && !array_key_exists('staff_note', $data) && !array_key_exists('return_tracking', $data) && !array_key_exists('return_courier', $data)) {
                throw ValidationException::withMessages(['return_request' => ['Provide an internal note or tracking update.']]);
            }
            $returnRequest->update([
                'decision_note' => $data['decision_note'] ?? $returnRequest->decision_note,
                'staff_note' => $data['staff_note'] ?? $returnRequest->staff_note,
                'return_tracking' => $data['return_tracking'] ?? $returnRequest->return_tracking,
                'return_courier' => $data['return_courier'] ?? $returnRequest->return_courier,
            ]);
            return $this->show($request, $returnRequest);
        }
        $allowed = ['requested' => ['approved', 'rejected', 'cancelled'], 'approved' => ['returning', 'in_transit', 'received', 'cancelled'], 'returning' => ['in_transit', 'received', 'cancelled'], 'in_transit' => ['received', 'cancelled'], 'received' => [$returnRequest->type === 'refund' ? 'refunded' : 'exchanged'],
            // NEXF can overrule a store's rejection once the customer escalates it.
            'rejected' => $actor instanceof Admin && $returnRequest->escalated_at ? ['approved'] : []];
        $next = $data['status'];
        if (!in_array($next, $allowed[$returnRequest->status] ?? [], true)) throw ValidationException::withMessages(['status' => 'Invalid return transition.']);
        if ($next === 'in_transit' && empty($data['return_tracking'])) throw ValidationException::withMessages(['return_tracking' => 'Enter the courier tracking code before marking this return in transit.']);
        if ($next === 'exchanged') {
            $exchangeOrderId = $data['exchange_order_id'] ?? $returnRequest->exchange_order_id;
            $exchangeOrder = $exchangeOrderId ? \App\Models\Order::query()->find($exchangeOrderId) : null;
            if (
                !$exchangeOrder
                || (int) $exchangeOrder->customer_id !== (int) $returnRequest->customer_id
                || (string) $exchangeOrder->exchange_for !== (string) $returnRequest->id
                || $exchangeOrder->status !== 'delivered'
            ) {
                throw ValidationException::withMessages(['exchange_order_id' => ['Link a delivered replacement order for this customer before completing the exchange.']]);
            }
            $data['exchange_order_id'] = $exchangeOrder->id;
            $data['outcome_reference'] = $exchangeOrder->order_number;
        }
        if ($next === 'refunded') {
            if (! ($actor instanceof Admin) && ($data['refund_to'] ?? $returnRequest->refund_to) === 'original') throw ValidationException::withMessages(['refund_to' => ['Only NEXF can record a manual refund.']]);
            if (($data['refund_to'] ?? $returnRequest->refund_to) === 'original' && (empty($data['method']) || empty($data['number']))) throw ValidationException::withMessages(['method' => ['Enter the manual refund method and account number.']]);
            $maximum = (float) $returnRequest->item->unit_selling_price * $returnRequest->quantity;
            if (!isset($data['refund_amount']) || $data['refund_amount'] > $maximum) throw ValidationException::withMessages(['refund_amount' => 'A valid refund amount up to the item value is required.']);
        }
        $updates = ['status' => $next, 'decision_note' => $data['decision_note'] ?? $returnRequest->decision_note, 'staff_note' => $data['staff_note'] ?? $returnRequest->staff_note, 'return_tracking' => $data['return_tracking'] ?? $returnRequest->return_tracking, 'return_courier' => $data['return_courier'] ?? $returnRequest->return_courier];
        if (array_key_exists('exchange_order_id', $data)) $updates['exchange_order_id'] = $data['exchange_order_id'];
        if (array_key_exists('refund_to', $data)) $updates['refund_to'] = $data['refund_to'];
        if ($next === 'refunded' && ($data['refund_to'] ?? $returnRequest->refund_to) === 'original') $updates += ['refunded_method' => $data['method'], 'refunded_number' => $data['number'], 'refunded_reference' => $data['reference'] ?? null, 'manual_refund_deductible' => true];
        if (in_array($next, ['approved', 'rejected'], true)) $updates['reviewed_at'] = now();
        if ($next === 'received') $updates['received_at'] = now();
        if (in_array($next, ['refunded', 'exchanged'], true)) { $updates['completed_at'] = now(); $updates['outcome_reference'] = $data['outcome_reference'] ?? $returnRequest->outcome_reference; $updates['refund_amount'] = $data['refund_amount'] ?? null; }
        if ($next === 'refunded') {
            [$updates['refunded_by_type'], $updates['refunded_by_id']] = app(\App\Services\ConsoleActorService::class)->current($request);
        }
        DB::transaction(function () use ($returnRequest, $updates, $next) {
            $order = \App\Models\Order::query()->lockForUpdate()->findOrFail($returnRequest->order_id);
            $lockedReturn = ReturnRequest::query()->lockForUpdate()->findOrFail($returnRequest->id);
            if ($lockedReturn->status !== $returnRequest->status) {
                throw ValidationException::withMessages(['status' => ['The return was changed by another user. Reload it and try again.']]);
            }
            if ($next === 'refunded' && ($updates['refund_to'] ?? $lockedReturn->refund_to) === 'balance'
                && $order->refund_requires_manual !== false) {
                throw ValidationException::withMessages(['refund_to' => ['This order requires a manual refund because account ownership cannot be verified.']]);
            }
            if ($next === 'refunded') {
                $groups = $order->storeGroups()->get();
                if ($groups->contains(fn ($group) => $group->delivery_result === 'partial')) {
                    $sales = $groups->map(fn ($group) => app(\App\Services\ParcelSaleValueService::class)->grossPaisa($group));
                    if ($sales->containsStrict(null)) {
                        throw ValidationException::withMessages(['refund_amount' => ['Enter the collected amount for each partial parcel before refunding this return.']]);
                    }
                    $previous = (float) ReturnRequest::query()->where('order_id', $order->id)->where('status', 'refunded')->whereKeyNot($lockedReturn->id)->sum('refund_amount');
                    $refunded = (int) round(((float) $order->refunded_amount + $previous + (float) $updates['refund_amount']) * 100);
                    if ($refunded > (int) $sales->sum()) {
                        throw ValidationException::withMessages(['refund_amount' => ['Refunds cannot exceed what the customer paid for this order.']]);
                    }
                }
            }
            $lockedReturn->fill(\Illuminate\Support\Arr::except($updates, ['refunded_by_type', 'refunded_by_id']));
            if ($next === 'refunded') $lockedReturn->forceFill(['refunded_by_type' => $updates['refunded_by_type'], 'refunded_by_id' => $updates['refunded_by_id']]);
            $lockedReturn->save();
            if ($next === 'refunded' && $lockedReturn->refund_to === 'balance') {
                app(\App\Services\WalletLedgerService::class)->refundCredit($returnRequest->fresh('order', 'customer'), (float) $updates['refund_amount']);
            }
            if (in_array($next, ['refunded', 'exchanged'], true) && $returnRequest->support_ticket_id) {
                SupportTicket::query()->whereKey($returnRequest->support_ticket_id)->where('status', '!=', 'resolved')->update(['status' => 'resolved', 'resolved_at' => now()]);
            }
        });
        $completed = $returnRequest->fresh();
        $returnRequest->refresh();
        app(\App\Services\CustomerNotificationService::class)->returnUpdated($completed);
        if (in_array($next, ['refunded', 'exchanged'], true)) {
            app(\App\Services\ReturnCompletionMailService::class)->send($completed);
        }
        return $this->show($request, $returnRequest);
    }

    /** A store creates and fulfils the replacement for its own exchange. */
    public function createExchangeOrder(Request $request, ReturnRequest $returnRequest): JsonResponse
    {
        $seller = $this->actor($request);
        abort_unless($seller instanceof Seller, 403);
        $this->authorizeRequest($seller, $returnRequest);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_variation_id' => ['nullable', 'integer', 'exists:product_variations,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        $returnRequest->loadMissing(['order', 'customer', 'exchangeOrder']);
        if (
            $returnRequest->type !== 'exchange'
            || ! in_array($returnRequest->status, ['requested', 'approved', 'in_transit', 'received'], true)
            || ($returnRequest->exchange_order_id && $returnRequest->exchangeOrder?->status !== 'cancelled')
        ) {
            throw ValidationException::withMessages(['return_request' => ['This exchange is not ready for a replacement order.']]);
        }
        abort_unless($returnRequest->customer && $returnRequest->order, 422, 'This return has no customer order.');

        $products = \App\Models\Product::query()->whereIn('id', collect($data['items'])->pluck('product_id'))->get(['id', 'seller_id']);
        if ($products->count() !== count(collect($data['items'])->pluck('product_id')->unique()) || $products->contains(fn ($product) => (int) $product->seller_id !== (int) $seller->id)) {
            throw ValidationException::withMessages(['items' => ['An exchange can only use products from this store.']]);
        }

        $paymentMethod = \App\Models\PaymentMethod::query()->active()->find($returnRequest->order->payment_method_id)
            ?? \App\Models\PaymentMethod::query()->active()->first();
        $shippingMethod = \App\Models\ShippingMethod::query()->active()->find($returnRequest->order->shipping_method_id)
            ?? \App\Models\ShippingMethod::query()->active()->first();
        if (! $paymentMethod || ! $shippingMethod) {
            throw ValidationException::withMessages(['return_request' => ['A payment and delivery method must be available before creating an exchange.']]);
        }

        $order = $returnRequest->order;
        $exchangeRequest = Request::create('/api/seller/return-requests/'.$returnRequest->id.'/exchange-order', 'POST', [
            'exchange_for' => $returnRequest->id,
            'items' => collect($data['items'])->map(fn (array $item) => [
                'product_id' => $item['product_id'], 'variation_id' => $item['product_variation_id'] ?? null, 'quantity' => $item['quantity'],
            ])->all(),
            'payment_method_id' => $paymentMethod->id,
            'shipping_method_id' => $shippingMethod->id,
            'shipping_name' => $order->shipping_name,
            'shipping_phone' => $order->shipping_phone,
            'shipping_email' => $order->shipping_email,
            'shipping_address' => $order->shipping_address,
            'shipping_area' => $order->shipping_area,
            'shipping_district' => $order->shipping_district,
            'notes' => $data['note'] ?? null,
        ]);
        $exchangeRequest->attributes->set('order_actor', $seller);
        $exchangeRequest->attributes->set('force_individual_seller_shipping', $seller->id);
        if ($staff = $request->attributes->get('seller_staff')) $exchangeRequest->attributes->set('seller_staff', $staff);
        $exchangeRequest->setUserResolver(fn () => $returnRequest->customer);

        $response = app(OrderController::class)->store($exchangeRequest);
        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $exchangeOrder = \App\Models\Order::query()->find(data_get($response->getData(true), 'order.id'));
            if ($exchangeOrder) {
                app(AuditLogService::class)->record($request, 'returns.manage', 'return_request.exchange_order_created', $returnRequest, [
                    ['label' => 'Exchange order', 'from' => null, 'to' => $exchangeOrder->order_number],
                ]);
            }
        }

        return $response;
    }

    public function restock(Request $request, ReturnRequest $returnRequest): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authorizeRequest($actor, $returnRequest);
        abort_if($actor instanceof Customer, 403);

        $inventoryActor = $request->attributes->get('seller_staff') ?? $actor;
        $updated = DB::transaction(function () use ($returnRequest, $actor, $inventoryActor) {
            $locked = ReturnRequest::query()->lockForUpdate()->findOrFail($returnRequest->id);
            if ($locked->restocked_at) return $locked;
            if (!in_array($locked->status, ['received', 'refunded', 'exchanged'], true)) {
                throw ValidationException::withMessages(['status' => ['Restock is available after staff have received the returned item.']]);
            }
            $item = OrderItem::query()->lockForUpdate()->findOrFail($locked->order_item_id);
            $this->inventory->restoreOrderItemQuantity($item, (int) $locked->quantity, $inventoryActor, 'return_restock', [
                'return_request_id' => $locked->id,
            ]);
            $locked->update(['restocked_at' => now()]);
            return $locked;
        });

        return response()->json($updated->fresh()->load([
            'item', 'order:id,order_number,customer_id,payment_method_id,payment_method_name,payment_status,total,shipping_name,shipping_phone,shipping_email,shipping_address,status,created_at',
            'order.paymentMethod:id,name,code', 'exchangeOrder:id,order_number,status,total,exchange_for', 'customer:id,name,email,phone', 'seller:id,store_name', 'ticket:id,subject',
        ]));
    }

    /**
     * POST /customers/return-requests/{id}/escalate - ask NEXF to step in when
     * the store hasn't answered within 48 hours or turned the request down.
     */
    public function escalate(Request $request, ReturnRequest $returnRequest): JsonResponse
    {
        $customer = $this->actor($request);
        abort_unless($customer instanceof Customer, 403);
        $this->authorizeRequest($customer, $returnRequest);
        if (!$returnRequest->seller_id || $returnRequest->escalated_at || !($returnRequest->overdue || $returnRequest->status === 'rejected')) {
            throw ValidationException::withMessages(['return_request' => ['You can ask NEXF to step in once the store has turned this down or not answered within 48 hours.']]);
        }
        $returnRequest->update(['escalated_at' => now()]);
        app(\App\Services\ConsoleNotificationService::class)->escalated('/dashboard/returns', (string) $returnRequest->reference, $returnRequest->order?->order_number, $returnRequest->seller_id);
        return $this->show($request, $returnRequest);
    }

    /**
     * Where the parcel goes back to - the store that shipped it, not a NEXF
     * warehouse - and, for a third-party store, its 48-hour answer deadline.
     */
    private function routing(OrderItem $item): array
    {
        $shipper = $item->storeGroup?->ships_by === 'seller' ? $item->storeGroup->seller : ($item->storeGroup ? null : $item->seller);
        $store = $shipper ?? \App\Models\Store::primary();
        $address = collect([$store?->address_line, $store?->address_area, $store?->address_district])->filter()->implode(', ') ?: $store?->store_address;
        return [
            'return_to_name' => $shipper?->store_name ?? $store?->name ?? config('app.name'),
            'return_to_phone' => $store?->support_phone ?: ($shipper?->phone ?? null),
            'return_to_address' => $address ?: null,
            // Only a store that shipped the parcel itself answers on a deadline; NEXF handles the rest.
            'respond_by' => $shipper ? now()->addHours(48) : null,
        ];
    }

    private function actor(Request $request): Customer|Seller|Admin
    {
        $actor = $request->user();
        abort_unless($actor instanceof Customer || $actor instanceof Seller || $actor instanceof Admin, 403);
        return $actor;
    }
    private function authorizeRequest(Customer|Seller|Admin $actor, ReturnRequest $return): void
    {
        if ($actor instanceof Customer) abort_unless($return->customer_id === $actor->id, 404);
        if ($actor instanceof Seller) abort_unless($return->seller_id === $actor->id, 404);
    }
}

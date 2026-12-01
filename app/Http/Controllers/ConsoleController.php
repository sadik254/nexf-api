<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\ContentReport;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\ProductVariation;
use App\Models\Review;
use App\Models\ReturnRequest;
use App\Models\Seller;
use App\Models\SellerPromotion;
use App\Models\StoreChat;
use App\Models\SupportTicket;
use App\Models\PartnerWithdrawal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConsoleController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof Admin || $actor instanceof Seller, 403);
        $permissionActor = $request->attributes->get('seller_staff') ?? $actor;
        $sellerId = $actor instanceof Seller ? $actor->id : null;
        $houseStaff = $actor instanceof Admin && $actor->isHouseStaff();
        $scope = fn ($query) => $query->when($sellerId !== null, fn ($q) => $q->where('seller_id', $sellerId))->when($houseStaff, fn ($q) => $q->whereNull('seller_id'));
        $support = $scope(SupportTicket::query())->where('status', 'open')->count();
        $supportUnread = $scope(SupportTicket::query())->where('status', 'open')
            ->whereHas('messages', fn ($messages) => $messages->where('author_type', 'customer')
                ->where(fn ($unread) => $unread->whereNull('support_tickets.store_read_at')
                    ->orWhereColumn('support_messages.created_at', '>', 'support_tickets.store_read_at')))->count();
        $orders = $permissionActor->hasPermission('orders.view') || $permissionActor->hasPermission('orders.manage')
            ? Order::query()->where('status', 'pending')
                ->when($sellerId !== null, fn ($query) => $query->visibleToSeller()->whereHas('items', fn ($items) => $items->where('seller_id', $sellerId)))
                ->when($houseStaff, fn ($query) => $query->whereHas('storeGroups', fn ($groups) => $groups->where('ships_by', 'nexf')))
                ->count()
            : 0;
        $returns = $actor instanceof Admin && !in_array($actor->role, ['super_admin', 'admin'], true)
            ? 0 : $scope(ReturnRequest::query())->whereIn('status', ['requested', 'approved', 'in_transit', 'received'])->count();
        // Admins can browse every conversation but only reply to platform chats.
        $chats = StoreChat::query()->when($sellerId !== null,
            fn ($q) => $q->where('seller_id', $sellerId), fn ($q) => $q->whereNull('seller_id'))
            ->whereHas('messages', fn ($q) => $q->where('author_type', 'customer')
                ->where(fn ($q) => $q->whereNull('store_chats.store_read_at')
                    ->orWhereColumn('store_chat_messages.created_at', '>', 'store_chats.store_read_at')))->count();
        // Count sold-out SKUs using the same scope and quantity source as inventory.
        $simple = $scope(Product::query())->where('product_type', 'simple')
            ->whereDoesntHave('lots', fn ($q) => $q->where('quantity_remaining', '>', 0))->count();
        $variations = ProductVariation::query()->whereHas('product', fn ($q) => $scope($q)->where('product_type', 'variable'))
            ->whereDoesntHave('lots', fn ($q) => $q->where('quantity_remaining', '>', 0))->count();
        $payments = $actor instanceof Admin && $permissionActor->hasPermission('payments.view') ? Order::query()
            ->whereIn('payment_method_code', Order::MANUAL_PAYMENT_CODES)
            ->where('status', 'pending')
            ->whereNotNull('payment_submitted_at')
            ->where(fn ($query) => $query->whereNull('paid_amount')->orWhere('paid_amount', 0))
            ->when($houseStaff, fn ($query) => $query->whereHas('storeGroups', fn ($groups) => $groups->where('ships_by', 'nexf')))
            ->count() : 0;
        $reviews = Review::query()->where('status', 'pending')
            ->when($sellerId !== null, fn ($q) => $q->whereHas('product', fn ($product) => $product->where('seller_id', $sellerId)))
            ->count();
        $questions = ProductQuestion::query()->whereNull('answer')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'rejected'))
            ->when($sellerId !== null, fn ($q) => $q->whereHas('product', fn ($product) => $product->where('seller_id', $sellerId)))
            ->count();
        $reports = $actor instanceof Admin ? ContentReport::where('status', 'open')->count() : 0;
        $stores = $actor instanceof Admin ? Seller::where('status', 'pending')->count() : 0;
        $offers = $actor instanceof Admin ? SellerPromotion::where('status', 'pending')->count() : 0;

        return response()->json([
            'support' => $support, 'support_unread' => $supportUnread, 'orders' => $orders, 'returns' => $returns, 'chats' => $chats,
            'inventory' => $simple + $variations, 'payments' => $payments,
            'reviews' => $reviews, 'questions' => $questions,
            'reports' => $reports, 'stores' => $stores, 'offers' => $offers,
            'withdrawals' => $actor instanceof Admin
                ? PartnerWithdrawal::where('status', 'requested')->count()
                    + \App\Models\WithdrawalRequest::where('status', 'requested')->count()
                : 0,
        ]);
    }
}

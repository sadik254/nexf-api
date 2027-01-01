<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('refunded_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('payment_received_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
        });
        Schema::table('order_store_groups', function (Blueprint $table) {
            $table->string('collected_by_type', 20)->nullable();
            $table->unsignedBigInteger('collected_by_id')->nullable();
            $table->timestamp('collected_at')->nullable();
        });
        Schema::table('return_requests', function (Blueprint $table) {
            $table->string('refunded_by_type', 20)->nullable();
            $table->unsignedBigInteger('refunded_by_id')->nullable();
        });
        $this->backfill();
    }

    public function backfill(): void
    {
        // Collection and payment need a matching timestamp because later
        // automated changes may not have a corresponding human audit entry.
        DB::table('audit_logs')->whereIn('action', ['order.delivery_result_updated', 'order.refunded', 'payment.confirmed', 'return_request.updated'])
            ->orderBy('id')->chunkById(200, function ($logs): void {
                foreach ($logs as $log) {
                    $type = match ($log->actor_type) {
                        'admin', 'App\\Models\\Admin' => 'admin',
                        'seller', 'App\\Models\\Seller' => 'seller',
                        'seller_staff', 'App\\Models\\SellerStaff' => 'seller_staff',
                        default => null,
                    };
                    $table = match ($type) { 'admin' => 'admins', 'seller' => 'sellers', 'seller_staff' => 'seller_staff', default => null };
                    if (! $table || ! DB::table($table)->where('id', $log->actor_id)->exists()) continue;
                    $changes = json_decode($log->changes ?? '[]', true);
                    if (! is_array($changes)) continue;
                    if ($log->action === 'order.delivery_result_updated' && preg_match('~^api/(admin|seller)/orders/(\d+)/groups/(\d+)/delivery-result$~', (string) $log->path, $path)) {
                        $latest = DB::table('audit_logs')->where('action', 'order.delivery_result_updated')->whereIn('path', ["api/admin/orders/{$path[2]}/groups/{$path[3]}/delivery-result", "api/seller/orders/{$path[2]}/groups/{$path[3]}/delivery-result"])->max('id');
                        if ((int) $latest !== (int) $log->id) continue;
                        $group = DB::table('order_store_groups')->where('id', $path[3])->where('order_id', $path[2])->whereNotNull('collected_amount')->where('updated_at', $log->created_at)->first();
                        $amount = collect($changes)->firstWhere('label', 'Collected amount')['to'] ?? null;
                        if (! $group || $amount === null || (float) preg_replace('/[^0-9.\-]/', '', (string) $amount) !== (float) $group->collected_amount) continue;
                        if ($type === 'seller' && (int) $log->actor_id !== (int) $group->seller_id) continue;
                        if ($type === 'seller_staff' && ! DB::table('seller_staff')->where('id', $log->actor_id)->where('seller_id', $group->seller_id)->exists()) continue;
                        DB::table('order_store_groups')->where('id', $group->id)->whereNull('collected_by_id')->update(['collected_by_type' => $type, 'collected_by_id' => $log->actor_id, 'collected_at' => $log->created_at]);
                    } elseif ($log->action === 'order.refunded' && $type === 'admin' && preg_match('~^api/admin/orders/(\d+)/refunded$~', (string) $log->path, $path)) {
                        $latest = DB::table('audit_logs')->whereIn('action', ['order.refunded', 'order.refund_deleted'])->whereIn('path', ["api/admin/orders/{$path[1]}/refunded", "api/admin/orders/{$path[1]}/refunded/delete"])->max('id');
                        if ((int) $latest !== (int) $log->id) continue;
                        $order = DB::table('orders')->where('id', $path[1])->whereNotNull('refunded_at')->first();
                        $amount = collect($changes)->firstWhere('label', 'Refund amount')['to'] ?? null;
                        if ($order && $amount !== null && (float) preg_replace('/[^0-9.\-]/', '', (string) $amount) === (float) $order->refunded_amount) DB::table('orders')->where('id', $order->id)->whereNull('refunded_by_admin_id')->update(['refunded_by_admin_id' => $log->actor_id]);
                    } elseif ($log->action === 'payment.confirmed' && $type === 'admin' && preg_match('~^api/admin/orders/(\d+)(?:/.*)?$~', (string) $log->path, $path)) {
                        $order = DB::table('orders')->where('id', $path[1])->whereNotNull('payment_received_at')->where('updated_at', $log->created_at)->first();
                        $amount = collect($changes)->first(fn ($change) => is_array($change) && in_array(strtolower($change['label'] ?? ''), ['paid amount', 'amount paid'], true))['to'] ?? null;
                        if ($order && $amount !== null && (float) preg_replace('/[^0-9.\-]/', '', (string) $amount) === (float) $order->paid_amount) DB::table('orders')->where('id', $order->id)->whereNull('payment_received_by_admin_id')->update(['payment_received_by_admin_id' => $log->actor_id]);
                    } elseif ($log->action === 'return_request.updated' && preg_match('~^api/(admin|seller)/return-requests/(\d+)$~', (string) $log->path, $path)) {
                        $return = DB::table('return_requests')->where('id', $path[2])->where('status', 'refunded')->first();
                        $status = collect($changes)->firstWhere('label', 'Status')['to'] ?? null;
                        if (! $return || strtolower((string) $status) !== 'refunded') continue;
                        if ($type === 'seller' && (int) $log->actor_id !== (int) $return->seller_id) continue;
                        if ($type === 'seller_staff' && ! DB::table('seller_staff')->where('id', $log->actor_id)->where('seller_id', $return->seller_id)->exists()) continue;
                        DB::table('return_requests')->where('id', $return->id)->whereNull('refunded_by_id')->update(['refunded_by_type' => $type, 'refunded_by_id' => $log->actor_id]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('refunded_by_admin_id');
            $table->dropConstrainedForeignId('payment_received_by_admin_id');
        });
        Schema::table('order_store_groups', fn (Blueprint $table) => $table->dropColumn(['collected_by_type', 'collected_by_id', 'collected_at']));
        Schema::table('return_requests', fn (Blueprint $table) => $table->dropColumn(['refunded_by_type', 'refunded_by_id']));
    }
};

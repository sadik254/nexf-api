<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_store_groups', fn (Blueprint $table) => $table->boolean('kept_items')->nullable());
        $this->backfill();
    }

    public function backfill(): void
    {
        // Zero COD is filled automatically by the webhook, so it does not
        // establish that anyone answered. Keep those records unanswered.
        foreach (['partial' => true, 'not_received' => false] as $result => $kept) {
            DB::table('order_store_groups')->whereNull('kept_items')->where('delivery_result', $result)
                ->when($result === 'not_received', fn ($q) => $q->where('courier_status', 'like', 'partial%'))
                ->whereNotNull('collected_amount')->where(fn ($q) => $q->whereNull('cod_amount')->orWhere('cod_amount', '>', 0))
                ->update(['kept_items' => $kept]);
        }
        // An exact, recent delivery-result audit can establish a manual entry
        // even when the amount is zero. Older events remain ambiguous.
        DB::table('order_store_groups')->whereNull('kept_items')->where(fn ($q) => $q->where('delivery_result', 'partial')->orWhere('courier_status', 'like', 'partial%'))
            ->whereIn('delivery_result', ['partial', 'not_received'])->where('cod_amount', 0)->where('collected_amount', 0)
            ->orderBy('id')->chunkById(250, function ($groups): void {
                foreach ($groups as $group) {
                    $audit = DB::table('audit_logs')->where('action', 'order.delivery_result_updated')->whereIn('path', [
                        "api/admin/orders/{$group->order_id}/groups/{$group->id}/delivery-result",
                        "api/seller/orders/{$group->order_id}/groups/{$group->id}/delivery-result",
                    ]);
                    if ($group->courier_event_at) $audit->where('created_at', '>=', $group->courier_event_at);
                    if ($audit->exists()) DB::table('order_store_groups')->where('id', $group->id)->whereNull('kept_items')
                        ->update(['kept_items' => $group->delivery_result === 'partial']);
                }
            });
    }

    public function down(): void
    {
        Schema::table('order_store_groups', fn (Blueprint $table) => $table->dropColumn('kept_items'));
    }
};

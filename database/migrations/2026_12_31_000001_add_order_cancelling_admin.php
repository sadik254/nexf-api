<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('cancelled_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
        });

        $this->backfill();
    }

    public function backfill(): void
    {
        // Only associate an actor when the audit row identifies this exact
        // order and cancellation time. Older or ambiguous history stays unknown.
        DB::table('orders')->where('cancelled_by', 'admin')->whereNotNull('cancelled_at')->orderBy('id')
            ->chunkById(250, function ($orders): void {
                foreach ($orders as $order) {
                    $at = CarbonImmutable::parse($order->cancelled_at, 'UTC');
                    $actors = DB::table('audit_logs')->whereIn('actor_type', ['admin', 'App\\Models\\Admin'])
                        ->whereIn('subject_type', ['order', 'App\\Models\\Order'])->where('subject_id', $order->id)
                        ->whereBetween('created_at', [$at->subSeconds(5), $at->addSeconds(60)])
                        ->where(function ($query) use ($order): void {
                            $query->whereIn('action', ['order.cancelled', 'payment.rejected'])
                                ->orWhereIn('action', ["POST api/admin/orders/{$order->id}/cancel", "POST api/admin/orders/{$order->id}/payment/reject"]);
                        })->distinct()->pluck('actor_id');
                    if ($actors->count() !== 1 || ! DB::table('admins')->where('id', $actors->first())->exists()) continue;
                    DB::table('orders')->where('id', $order->id)->whereNull('cancelled_by_admin_id')->update(['cancelled_by_admin_id' => $actors->first()]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cancelled_by_admin_id');
        });
    }
};

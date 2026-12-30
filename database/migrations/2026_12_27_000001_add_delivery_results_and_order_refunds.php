<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('order_store_groups', function (Blueprint $table): void {
            $table->string('delivery_result', 20)->nullable();
            $table->timestamp('delivery_result_at')->nullable();
            $table->timestamp('courier_event_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by', 20)->nullable();
            $table->decimal('collected_amount', 12, 2)->nullable();
            $table->boolean('historical_delivery_result')->default(false);
            $table->json('historical_payout_snapshot')->nullable();
            $table->decimal('previous_balance', 12, 2)->default(0);
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->timestamp('claimed_at')->nullable();
            $table->boolean('refund_ownership_verified')->default(false);
            $table->timestamp('refunded_at')->nullable();
            $table->decimal('refunded_amount', 12, 2)->nullable();
            $table->string('refunded_to', 20)->nullable();
            $table->string('refunded_method', 20)->nullable();
            $table->string('refunded_number', 100)->nullable();
            $table->string('refunded_reference', 255)->nullable();
            $table->decimal('previous_balance', 12, 2)->default(0);
            $table->json('cashback_policy')->nullable();
        });
        Schema::table('order_items', fn (Blueprint $table) => $table->boolean('courier_cancelled')->default(false));
        Schema::create('order_refund_parcels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('store_group_id');
            $table->decimal('amount', 12, 2);
            $table->timestamps();
            $table->unique(['order_id', 'store_group_id'], 'order_refund_parcels_unique');
            $table->foreign('order_id', 'order_refund_parcels_order_fk')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('store_group_id', 'order_refund_parcels_group_fk')->references('id')->on('order_store_groups')->cascadeOnDelete();
        });
        Schema::table('return_requests', function (Blueprint $table): void {
            $table->string('refunded_method', 20)->nullable();
            $table->string('refunded_number', 100)->nullable();
            $table->string('refunded_reference', 255)->nullable();
            $table->boolean('manual_refund_deductible')->default(false);
        });
        Schema::create('referral_reward_recoveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('customer_id');
            $table->decimal('target_amount', 12, 2)->default(0);
            $table->decimal('recovered_reward', 12, 2)->default(0);
            $table->decimal('recovered_withdrawable', 12, 2)->default(0);
            $table->timestamps();
            $table->unique('order_id', 'referral_recovery_order_unique');
            $table->index('customer_id', 'referral_recovery_customer_index');
            $table->foreign('order_id', 'referral_recovery_order_fk')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('customer_id', 'referral_recovery_customer_fk')->references('id')->on('customers')->cascadeOnDelete();
        });
        Schema::create('cashback_recoveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('customer_id');
            $table->decimal('target_amount', 12, 2)->default(0);
            $table->decimal('recovered_reward', 12, 2)->default(0);
            $table->decimal('recovered_withdrawable', 12, 2)->default(0);
            $table->timestamps();
            $table->unique('order_id', 'cashback_recovery_order_unique');
            $table->index('customer_id', 'cashback_recovery_customer_index');
            $table->foreign('order_id', 'cashback_recovery_order_fk')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('customer_id', 'cashback_recovery_customer_fk')->references('id')->on('customers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashback_recoveries');
        Schema::dropIfExists('referral_reward_recoveries');
        Schema::dropIfExists('order_refund_parcels');
        Schema::table('return_requests', fn (Blueprint $table) => $table->dropColumn(['refunded_method', 'refunded_number', 'refunded_reference', 'manual_refund_deductible']));
        Schema::table('order_store_groups', fn (Blueprint $table) => $table->dropColumn(['delivery_result', 'delivery_result_at', 'courier_event_at', 'cancelled_at', 'cancelled_by', 'collected_amount', 'historical_delivery_result', 'historical_payout_snapshot', 'previous_balance']));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['claimed_at', 'refund_ownership_verified', 'refunded_at', 'refunded_amount', 'refunded_to', 'refunded_method', 'refunded_number', 'refunded_reference', 'previous_balance', 'cashback_policy']));
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('courier_cancelled'));
    }
};

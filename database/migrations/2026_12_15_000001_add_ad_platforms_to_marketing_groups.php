<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_groups', function (Blueprint $table) {
            $table->string('pixel_id', 64)->nullable()->change();
            $table->string('tiktok_pixel_id', 64)->nullable()->after('pixel_id');
            $table->text('tiktok_access_token')->nullable()->after('capi_access_token');
            $table->string('google_ads_id', 32)->nullable()->after('tiktok_access_token');
            $table->string('google_purchase_label', 64)->nullable()->after('google_ads_id');
            $table->foreignId('main_seller_id')->nullable()->after('includes_house')->constrained('sellers')->nullOnDelete();
        });

        Schema::table('order_marketing_attributions', function (Blueprint $table) {
            $table->string('pixel_id', 64)->nullable()->change();
        });

        Schema::create('order_marketing_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_marketing_attribution_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['order_marketing_attribution_id', 'platform'], 'marketing_delivery_platform_unique');
            $table->index(['platform', 'status', 'next_attempt_at'], 'marketing_delivery_due_index');
        });

        // Preserve Meta CAPI work queued before platform-specific deliveries existed.
        DB::table('order_marketing_attributions')->where('status', 'pending')->orderBy('id')->each(function (object $row): void {
            DB::table('order_marketing_deliveries')->insert([
                'order_marketing_attribution_id' => $row->id,
                'platform' => 'meta',
                'status' => 'pending',
                'attempts' => $row->attempts,
                'next_attempt_at' => $row->next_attempt_at,
                'sent_at' => $row->sent_at,
                'last_error' => $row->last_error,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_marketing_deliveries');

        Schema::table('order_marketing_attributions', function (Blueprint $table) {
            $table->string('pixel_id', 64)->nullable(false)->change();
        });

        Schema::table('marketing_groups', function (Blueprint $table) {
            $table->dropConstrainedForeignId('main_seller_id');
            $table->dropColumn(['tiktok_pixel_id', 'tiktok_access_token', 'google_ads_id', 'google_purchase_label']);
            $table->string('pixel_id', 64)->nullable(false)->change();
        });
    }
};

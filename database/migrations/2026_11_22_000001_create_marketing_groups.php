<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('pixel_id', 64);
            $table->text('capi_access_token')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('includes_house')->default(false);
            $table->timestamps();
        });
        Schema::create('marketing_group_seller', function (Blueprint $table) {
            $table->foreignId('marketing_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seller_id')->constrained()->cascadeOnDelete();
            $table->primary(['marketing_group_id', 'seller_id']);
            $table->unique('seller_id');
        });
        Schema::create('order_marketing_attributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('marketing_group_id')->nullable()->constrained()->nullOnDelete();
            $table->string('marketing_group_name');
            $table->string('pixel_id', 64);
            $table->string('event_id', 100)->unique();
            $table->decimal('value', 12, 2);
            $table->string('currency', 3)->default('BDT');
            $table->json('contents')->nullable();
            $table->json('browser_context')->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_attempt_at']);
            $table->unique(['order_id', 'marketing_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_marketing_attributions');
        Schema::dropIfExists('marketing_group_seller');
        Schema::dropIfExists('marketing_groups');
    }
};

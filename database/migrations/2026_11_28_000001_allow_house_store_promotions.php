<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seller_promotions', function (Blueprint $table): void {
            $table->dropForeign(['seller_id']);
            $table->unsignedBigInteger('seller_id')->nullable()->change();
            $table->foreign('seller_id')->references('id')->on('sellers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        DB::table('seller_promotions')->whereNull('seller_id')->delete();

        Schema::table('seller_promotions', function (Blueprint $table): void {
            $table->dropForeign(['seller_id']);
            $table->unsignedBigInteger('seller_id')->nullable(false)->change();
            $table->foreign('seller_id')->references('id')->on('sellers')->cascadeOnDelete();
        });
    }
};

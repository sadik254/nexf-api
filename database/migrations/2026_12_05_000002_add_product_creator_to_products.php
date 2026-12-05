<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('created_by_type', 32)->nullable()->after('created_by_admin_id');
            $table->unsignedBigInteger('created_by_id')->nullable()->after('created_by_type');
            $table->index(['created_by_type', 'created_by_id'], 'products_creator_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex('products_creator_lookup_index');
            $table->dropColumn(['created_by_type', 'created_by_id']);
        });
    }
};

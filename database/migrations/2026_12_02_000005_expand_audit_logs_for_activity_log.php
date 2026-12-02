<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->string('area', 20)->nullable()->after('action');
            $table->string('summary', 500)->nullable()->after('area');
            $table->string('subject_label', 500)->nullable()->after('subject_id');
            $table->string('actor_name', 255)->nullable()->after('actor_id');
            $table->string('actor_role', 30)->nullable()->after('actor_name');
            $table->unsignedBigInteger('store_id')->nullable()->after('staff_id');
            $table->string('store_name', 255)->nullable()->after('store_id');
            $table->index('created_at');
            $table->index(['store_id', 'created_at']);
            $table->index(['area', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->dropIndex(['created_at']);
            $table->dropIndex(['store_id', 'created_at']);
            $table->dropIndex(['area', 'created_at']);
            $table->dropColumn(['area', 'summary', 'subject_label', 'actor_name', 'actor_role', 'store_id', 'store_name']);
        });
    }
};

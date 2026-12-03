<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void { Schema::table('audit_logs', fn (Blueprint $table) => $table->string('path', 255)->nullable()->after('action')); }
    public function down(): void { Schema::table('audit_logs', fn (Blueprint $table) => $table->dropColumn('path')); }
};

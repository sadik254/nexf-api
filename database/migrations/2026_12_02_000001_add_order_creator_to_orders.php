<?php

use App\Models\RolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Cache;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('created_by_admin_id')->nullable()->after('customer_id')->constrained('admins')->nullOnDelete();
        });
        $row = RolePermission::query()->where('role', 'moderator')->first();
        if ($row && ! in_array('orders.own_stats', $row->permissions ?? [], true)) {
            $row->update(['permissions' => [...($row->permissions ?? []), 'orders.own_stats']]);
        }
        Cache::forget('rbac.moderator');
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropConstrainedForeignId('created_by_admin_id'));
        $row = RolePermission::query()->where('role', 'moderator')->first();
        if ($row) $row->update(['permissions' => array_values(array_filter($row->permissions ?? [], fn ($permission) => $permission !== 'orders.own_stats'))]);
        Cache::forget('rbac.moderator');
    }
};

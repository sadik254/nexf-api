<?php

use App\Models\RolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('sellers', fn (Blueprint $table) => $table->string('default_order_note', 200)->nullable()->after('support_phone'));
        Schema::table('stores', fn (Blueprint $table) => $table->string('default_order_note', 200)->nullable()->after('support_phone'));

        $role = RolePermission::query()->where('role', 'seller_staff')->first();
        if ($role && ! in_array('store.default_order_note', $role->permissions ?? [], true)) {
            $role->update(['permissions' => [...($role->permissions ?? []), 'store.default_order_note']]);
        }
        Cache::forget('rbac.seller_staff');
    }

    public function down(): void
    {
        Schema::table('sellers', fn (Blueprint $table) => $table->dropColumn('default_order_note'));
        Schema::table('stores', fn (Blueprint $table) => $table->dropColumn('default_order_note'));

        $role = RolePermission::query()->where('role', 'seller_staff')->first();
        if ($role) {
            $role->update(['permissions' => array_values(array_filter(
                $role->permissions ?? [],
                fn (string $permission): bool => $permission !== 'store.default_order_note',
            ))]);
        }
        Cache::forget('rbac.seller_staff');
    }
};

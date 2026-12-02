<?php

use App\Models\RolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;

return new class extends Migration {
    private const REMOVED = ['store_layout.edit', 'delivery_charges.edit'];

    public function up(): void
    {
        $role = RolePermission::query()->where('role', 'seller_staff')->first();
        if ($role) {
            $role->update(['permissions' => array_values(array_filter(
                $role->permissions ?? [],
                fn (string $permission): bool => ! in_array($permission, self::REMOVED, true),
            ))]);
        }
        Cache::forget('rbac.seller_staff');
    }

    public function down(): void
    {
        $role = RolePermission::query()->where('role', 'seller_staff')->first();
        if ($role) {
            $role->update(['permissions' => array_values(array_unique([
                ...($role->permissions ?? []),
                ...self::REMOVED,
            ]))]);
        }
        Cache::forget('rbac.seller_staff');
    }
};

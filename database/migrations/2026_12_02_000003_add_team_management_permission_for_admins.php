<?php

use App\Models\RolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;

return new class extends Migration {
    public function up(): void
    {
        $role = RolePermission::query()->where('role', 'admin')->first();
        if ($role && ! in_array('team.manage', $role->permissions ?? [], true)) {
            $role->update(['permissions' => [...($role->permissions ?? []), 'team.manage']]);
        }
        Cache::forget('rbac.admin');
    }

    public function down(): void
    {
        $role = RolePermission::query()->where('role', 'admin')->first();
        if ($role) {
            $role->update(['permissions' => array_values(array_filter(
                $role->permissions ?? [],
                fn (string $permission): bool => $permission !== 'team.manage',
            ))]);
        }
        Cache::forget('rbac.admin');
    }
};

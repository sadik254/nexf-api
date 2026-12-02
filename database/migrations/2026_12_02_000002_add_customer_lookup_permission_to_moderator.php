<?php

use App\Models\RolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;

return new class extends Migration {
    public function up(): void
    {
        $role = RolePermission::query()->where('role', 'moderator')->first();
        if ($role && ! in_array('customers.lookup', $role->permissions ?? [], true)) {
            $role->update(['permissions' => [...($role->permissions ?? []), 'customers.lookup']]);
        }

        Cache::forget('rbac.moderator');
    }

    public function down(): void
    {
        $role = RolePermission::query()->where('role', 'moderator')->first();
        if ($role) {
            $role->update(['permissions' => array_values(array_filter(
                $role->permissions ?? [],
                fn (string $permission): bool => $permission !== 'customers.lookup',
            ))]);
        }

        Cache::forget('rbac.moderator');
    }
};

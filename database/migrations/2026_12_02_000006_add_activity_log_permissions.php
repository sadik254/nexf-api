<?php

use App\Models\RolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;

return new class extends Migration {
    public function up(): void
    {
        foreach (['admin', 'seller'] as $name) {
            $role = RolePermission::query()->where('role', $name)->first();
            if ($role && ! in_array('activity_log.view', $role->permissions ?? [], true)) {
                $role->update(['permissions' => [...($role->permissions ?? []), 'activity_log.view']]);
            }
            Cache::forget("rbac.{$name}");
        }
    }
    public function down(): void
    {
        foreach (['admin', 'seller'] as $name) {
            $role = RolePermission::query()->where('role', $name)->first();
            if ($role) $role->update(['permissions' => array_values(array_filter($role->permissions ?? [], fn ($p) => $p !== 'activity_log.view'))]);
            Cache::forget("rbac.{$name}");
        }
    }
};

<?php

namespace App\Models;

use Database\Factories\AdminFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use App\Models\Concerns\HasPermissions;

class Admin extends Authenticatable
{
    /** @use HasFactory<AdminFactory> */
    use HasApiTokens, HasPermissions { permissions as private inheritedPermissions; }
    use HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'pending_email',
        'phone',
        'password',
        'address',
        'image',
        'role',
        'login_ip',
        'last_login_at',
        'is_active',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'last_login_at' => 'datetime',
        ];
    }

    public function coupons(): HasMany
    {
        return $this->hasMany(Coupon::class, 'created_by_admin_id');
    }
    /** Admin-authenticated NEXF staff deliberately use seller-staff RBAC. */
    public function rbacRole(): string { return $this->role === 'staff' ? 'seller_staff' : $this->role; }

    /** NEXF's internal staff, unlike seller staff, may verify NEXF payments. */
    public function permissions(): array
    {
        $permissions = $this->inheritedPermissions();

        return $this->role === 'staff'
            ? array_values(array_unique([...$permissions, 'payments.view', 'payments.confirm']))
            : $permissions;
    }

    /** House staff and moderators are limited to NEXF and its shared parcels. */
    public function isHouseStaff(): bool { return in_array($this->role, ['staff', 'moderator'], true); }

    public function isModerator(): bool { return $this->role === 'moderator'; }

    /** The role label used in emails sent to console logins. */
    public function roleLabel(): string
    {
        return match ($this->role) {
            'super_admin' => 'super admin',
            'moderator' => 'moderator',
            'staff' => 'staff',
            default => 'admin',
        };
    }

}

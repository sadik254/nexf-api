<?php

namespace App\Http\Controllers;

use Illuminate\Validation\ValidationException;

use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Mail\AdminCreatedMail;
use App\Mail\AdminPasswordResetMail;
use App\Services\PasswordResetCodeService;

class AdminController extends Controller
{
    use \App\Http\Controllers\Concerns\HandlesEmailChange;
    public function __construct(private PasswordResetCodeService $passwordResets) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 25);
        $perPage = max(1, min($perPage, 100));
        $search = (string) $request->query('search', '');

        $filters = $request->validate(['role' => ['nullable', 'in:super_admin,admin,staff,moderator']]);
        $query = Admin::query()->when($filters['role'] ?? null, fn ($query, $role) => $query->where('role', $role))->latest();

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        return response()->json($query->paginate($perPage));
    }

    /** A single, searchable roster of the admin, seller and reseller actors shown in the console. */
    public function userRoster(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'role' => ['nullable', 'in:admin,moderator,seller,reseller'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $search = trim((string) ($filters['search'] ?? ''));
        $role = $filters['role'] ?? null;
        $admins = DB::table('admins')->whereNull('deleted_at')
            ->when($role !== null && ! in_array($role, ['admin', 'moderator'], true), fn ($q) => $q->whereRaw('1 = 0'))
            ->when($role === 'moderator', fn ($q) => $q->where('role', 'moderator'))
            ->whereIn('role', ['super_admin', 'admin', 'staff', 'moderator'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))
            ->selectRaw("id as actor_id, 'admin' as actor_type, name, email, CASE WHEN role = 'super_admin' THEN 'superadmin' WHEN role = 'staff' THEN 'staff' WHEN role = 'moderator' THEN 'moderator' ELSE 'admin' END as role, CASE WHEN is_active = 0 THEN 'suspended' WHEN last_login_at IS NULL THEN 'invited' ELSE 'active' END as status, NULL as linked_to, created_at");
        $sellers = DB::table('sellers')->whereNull('roster_archived_at')
            ->when($role !== null && $role !== 'seller', fn ($q) => $q->whereRaw('1 = 0'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('seller_name', 'like', "%{$search}%")->orWhere('store_name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))
            ->selectRaw("id as actor_id, 'seller' as actor_type, COALESCE(NULLIF(seller_name, ''), store_name) as name, email, 'seller' as role, CASE WHEN status IN ('rejected', 'suspended') OR (status = 'approved' AND is_active = 0) THEN 'suspended' WHEN status = 'approved' THEN 'active' ELSE 'invited' END as status, store_name as linked_to, created_at");
        $resellers = DB::table('resellers')
            ->when($role !== null && $role !== 'reseller', fn ($q) => $q->whereRaw('1 = 0'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))
            ->selectRaw("id as actor_id, 'reseller' as actor_type, name, email, 'reseller' as role, CASE WHEN is_active = 1 THEN 'active' ELSE 'suspended' END as status, NULL as linked_to, created_at");
        $union = $admins->unionAll($sellers)->unionAll($resellers);
        $perPage = (int) ($filters['per_page'] ?? 25);
        $page = max(1, (int) $request->query('page', 1));
        $base = DB::query()->fromSub($union, 'actors');
        $total = (clone $base)->count();
        $adminCount = DB::table('admins')->whereNull('deleted_at')->whereIn('role', ['super_admin', 'admin'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))->count();
        $sellerCount = DB::table('sellers')->whereNull('roster_archived_at')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('seller_name', 'like', "%{$search}%")->orWhere('store_name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))->count();
        $resellerCount = DB::table('resellers')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))->count();
        $moderatorCount = DB::table('admins')->whereNull('deleted_at')->where('role', 'moderator')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))->count();
        $counts = ['all' => $adminCount + $moderatorCount + $sellerCount + $resellerCount, 'admin' => $adminCount, 'moderator' => $moderatorCount, 'seller' => $sellerCount, 'reseller' => $resellerCount];
        $rows = $base->orderByDesc('created_at')->orderBy('actor_type')->orderBy('actor_id')
            ->offset(($page - 1) * $perPage)->limit($perPage)->get()
            ->map(function ($row) {
                $row->id = (int) $row->actor_id;
                $row->joined = \Carbon\Carbon::parse($row->created_at)->diffForHumans();
                return $row;
            });
        return response()->json([
            'current_page' => $page, 'data' => $rows, 'from' => $total ? (($page - 1) * $perPage + 1) : null,
            'last_page' => max(1, (int) ceil($total / $perPage)), 'per_page' => $perPage, 'to' => $total ? min($page * $perPage, $total) : null, 'total' => $total, 'counts' => $counts,
        ]);
    }

    public function show(Admin $admin): JsonResponse
    {
        return response()->json($admin);
    }
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $admin = Admin::where('email', $data['email'])->first();
        if (!$admin || !Hash::check($data['password'], $admin->password)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        if (!$admin->is_active) {
            return response()->json(['message' => 'Account is inactive.'], 403);
        }

        $admin->forceFill([
            'login_ip' => $request->ip(),
            'last_login_at' => now(),
        ])->save();

        $token = $admin->createToken('admin-api', ['admin']);
        $admin->setAttribute('permissions', $admin->permissions());
        $admin->setAttribute('store_id', null);

        return response()->json([
            'token' => $token->plainTextToken,
            'admin' => $admin,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Admin|null $actor */
        $actor = $request->user();
        if (! $this->canManageTeam($actor)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'address' => ['nullable', 'string'],
            'image' => ['nullable', 'file', 'image', 'max:5120'],
            'role' => ['nullable', 'in:admin,staff,moderator'],
        ]);

        if (Admin::where('email', $data['email'])->exists()) {
            throw ValidationException::withMessages(['email' => ['Email already taken.']]);
        }
        if (!empty($data['phone']) && Admin::where('phone', $data['phone'])->exists()) {
            throw ValidationException::withMessages(['phone' => ['Phone already taken.']]);
        }

        $imageUrl = null;
        if ($request->hasFile('image')) {
            $imageUrl = app(\App\Services\MediaUploadService::class)->upload($request->file('image'), 'admins');
        }

        // The initial password is deliberately never disclosed. The invite code below
        // is the only credential sent to the new administrator.
        $initialPassword = bin2hex(random_bytes(32));

        $admin = Admin::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password' => $initialPassword,
            'address' => $data['address'] ?? null,
            'image' => $imageUrl,
            'role' => $data['role'] ?? 'admin',
        ]);

        $code = $this->passwordResets->issue($admin, 'admin');
        $mailSent = $this->sendInvite($admin, $code);

        return response()->json([
            'message' => $mailSent ? 'Admin created successfully.' : "Admin created, but the invite email couldn't be sent.",
            'admin' => $admin,
            'mail_sent' => $mailSent,
        ], 201);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->bearerToken();
        if (!$token) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $accessToken = \Laravel\Sanctum\PersonalAccessToken::findToken($token);
        if (!$accessToken) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $accessToken->delete();

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function updateAdmin(Request $request, Admin $admin): JsonResponse
    {
        /** @var Admin|null $actor */
        $actor = $request->user();
        if (! $this->canManageTeam($actor)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        if ($this->isLimitedTeamManager($actor) && $admin->role === 'super_admin') {
            return response()->json(['message' => 'Super admins can only be managed by a super admin.'], 403);
        }

        if ($actor->id === $admin->id && (array_key_exists('role', $request->all()) || $request->boolean('is_active') === false && $request->has('is_active'))) {
            return response()->json(['message' => 'You cannot change your own role or suspend yourself.'], 422);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255'],
            'phone' => ['sometimes', 'string', 'max:32'],
            'address' => ['sometimes', 'string'],
            'image' => ['sometimes', 'file', 'image', 'max:5120'],
            'image_media_id' => ['sometimes', 'nullable', 'integer', 'exists:media_assets,id'],
            'image_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'role' => ['sometimes', 'in:admin,super_admin,staff,moderator'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($this->isLimitedTeamManager($actor) && (($data['role'] ?? null) === 'super_admin')) {
            return response()->json(['message' => 'Only a super admin can assign the super admin role.'], 403);
        }

        if ($request->filled('email')) {
            $emailExists = Admin::where('email', $data['email'])
                ->where('id', '!=', $admin->id)
                ->exists();
            if ($emailExists) {
                throw ValidationException::withMessages(['email' => ['Email already taken.']]);
            }
        }

        if ($request->filled('phone')) {
            $phoneExists = Admin::where('phone', $data['phone'])
                ->where('id', '!=', $admin->id)
                ->exists();
            if ($phoneExists) {
                throw ValidationException::withMessages(['phone' => ['Phone already taken.']]);
            }
        }

        if (array_key_exists('role', $data) && $admin->role === 'super_admin' && $data['role'] !== 'super_admin' && $this->activeSuperAdminCount() < 2) {
            return response()->json(['message' => 'At least one active super admin is required.'], 422);
        }
        if (array_key_exists('is_active', $data) && ! $data['is_active'] && $admin->role === 'super_admin' && $this->activeSuperAdminCount() < 2) {
            return response()->json(['message' => 'At least one active super admin is required.'], 422);
        }

        $imageUrl = $admin->image;
        if ($request->hasFile('image')) {
            $imageUrl = app(\App\Services\MediaUploadService::class)->upload($request->file('image'), 'admins');
        } elseif (!empty($data['image_media_id']) || !empty($data['image_url'])) {
            $imageUrl = app(\App\Services\LibraryMediaService::class)->image($data['image_media_id'] ?? null, $data['image_url'] ?? null, null, true);
        }

        $admin->fill([
            'name' => $data['name'] ?? $admin->name,
            'email' => $data['email'] ?? $admin->email,
            'phone' => $data['phone'] ?? $admin->phone,
            'address' => $data['address'] ?? $admin->address,
            'image' => $imageUrl,
            'role' => $data['role'] ?? $admin->role,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $admin->is_active,
        ])->save();
        if ((array_key_exists('role', $data) || (array_key_exists('is_active', $data) && ! $admin->is_active))) $admin->tokens()->delete();

        return response()->json([
            'message' => 'Admin updated successfully.',
            'admin' => $admin,
        ]);
    }

    public function destroy(Admin $admin, Request $request): JsonResponse
    {
        /** @var Admin|null $actor */
        $actor = $request->user();
        if (! $this->canManageTeam($actor)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        if ($this->isLimitedTeamManager($actor) && $admin->role === 'super_admin') {
            return response()->json(['message' => 'Super admins can only be managed by a super admin.'], 403);
        }

        if ($admin->id === $actor->id) {
            return response()->json(['message' => 'You cannot delete yourself.'], 422);
        }
        if ($admin->role === 'super_admin' && $admin->is_active && $this->activeSuperAdminCount() < 2) {
            return response()->json(['message' => 'At least one active super admin is required.'], 422);
        }

        $admin->delete();

        return response()->json(['message' => 'Admin soft-deleted successfully.']);
    }

    public function sendPasswordReset(Admin $admin, Request $request): JsonResponse
    {
        /** @var Admin|null $actor */
        $actor = $request->user();
        if (! $this->canManageTeam($actor)) return response()->json(['message' => 'Forbidden.'], 403);
        if ($this->isLimitedTeamManager($actor) && $admin->role === 'super_admin') {
            return response()->json(['message' => 'Super admins can only be managed by a super admin.'], 403);
        }
        if (! $admin->is_active) return response()->json(['message' => 'Inactive admins cannot receive a reset link.'], 422);
        $code = $this->passwordResets->issue($admin, 'admin');
        Mail::to($admin->email)->send(new AdminPasswordResetMail($admin, $code));
        return response()->json(['message' => 'Password reset link sent.']);
    }

    public function resendInvite(Admin $admin, Request $request): JsonResponse
    {
        /** @var Admin|null $actor */
        $actor = $request->user();
        if (! $this->canManageTeam($actor)) return response()->json(['message' => 'Forbidden.'], 403);
        if ($this->isLimitedTeamManager($actor) && $admin->role === 'super_admin') {
            return response()->json(['message' => 'Super admins can only be managed by a super admin.'], 403);
        }
        if (! $admin->is_active) return response()->json(['message' => 'Suspended admins cannot receive an invite.'], 422);
        if ($admin->last_login_at !== null) return response()->json(['message' => 'This user has already signed in.'], 422);

        $code = $this->passwordResets->issue($admin, 'admin');
        if (! $this->sendInvite($admin, $code)) {
            return response()->json(['message' => 'The invite email could not be sent. Check the mail server settings and try again.'], 503);
        }

        return response()->json(['message' => 'Invite email sent.']);
    }

    private function sendInvite(Admin $admin, string $code): bool
    {
        try {
            Mail::to($admin->email)->send(new AdminCreatedMail($admin, $code));
            return true;
        } catch (\Throwable $exception) {
            Log::warning('Admin invite email could not be sent.', ['admin_id' => $admin->id, 'email' => $admin->email, 'exception' => $exception->getMessage()]);
            return false;
        }
    }

    private function activeSuperAdminCount(): int
    {
        return Admin::query()->where('role', 'super_admin')->where('is_active', true)->count();
    }

    private function canManageTeam(?Admin $actor): bool
    {
        return $actor !== null && ($actor->role === 'super_admin' || $actor->hasPermission('team.manage'));
    }

    private function isLimitedTeamManager(Admin $actor): bool
    {
        return $actor->role !== 'super_admin';
    }

    public function updateProfile(Request $request): JsonResponse
    {
        /** @var Admin|null $admin */
        $admin = $request->user();
        if (!$admin) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'address' => ['sometimes', 'string'],
            'image' => ['sometimes', 'file', 'image', 'max:5120'],
            'image_media_id' => ['sometimes', 'nullable', 'integer', 'exists:media_assets,id'],
            'image_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'clear_image' => ['sometimes', 'boolean'],
        ]);

        if ($request->has('email') && strcasecmp((string) $data['email'], (string) $admin->email) !== 0) {
            throw ValidationException::withMessages(['email' => ['Verify the new email to change it.']]);
        }

        if ($request->filled('email')) {
            $emailExists = Admin::where('email', $data['email'])
                ->where('id', '!=', $admin->id)
                ->exists();
            if ($emailExists) {
                throw ValidationException::withMessages(['email' => ['Email already taken.']]);
            }
        }

        if ($request->filled('phone')) {
            $phoneExists = Admin::where('phone', $data['phone'])
                ->where('id', '!=', $admin->id)
                ->exists();
            if ($phoneExists) {
                throw ValidationException::withMessages(['phone' => ['Phone already taken.']]);
            }
        }

        $imageUrl = !empty($data['clear_image']) ? null : $admin->image;
        if ($request->hasFile('image')) {
            $imageUrl = app(\App\Services\MediaUploadService::class)->upload($request->file('image'), 'admins');
        } elseif (!empty($data['image_media_id']) || !empty($data['image_url'])) {
            $imageUrl = app(\App\Services\LibraryMediaService::class)->image($data['image_media_id'] ?? null, $data['image_url'] ?? null, null, true);
        }

        $admin->fill([
            'name' => $data['name'] ?? $admin->name,
            'email' => $data['email'] ?? $admin->email,
            'phone' => array_key_exists('phone', $data) ? $data['phone'] : $admin->phone,
            'address' => $data['address'] ?? $admin->address,
            'image' => $imageUrl,
        ])->save();

        return response()->json([
            'message' => 'Profile updated successfully.',
            'admin' => $admin,
        ]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        /** @var Admin|null $admin */
        $admin = $request->user();
        if (!$admin) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $data = $request->validate(['current_password' => ['required', 'string'], 'new_password' => ['required', 'string', 'min:8', 'confirmed']]);
        $currentPassword = $data['current_password']; $newPassword = $data['new_password'];
        if ($currentPassword === $newPassword) {
            return response()->json(['message' => 'New password must be different from current password.'], 422);
        }
        if (!Hash::check($currentPassword, $admin->password)) {
            return response()->json(['message' => 'Current password is incorrect.'], 422);
        }

        $admin->forceFill([
            'password' => Hash::make($newPassword),
        ])->save();
        $admin->tokens()->delete();
        app(\App\Services\AccountSecurityMailService::class)->passwordChanged($admin, 'settings', $request->ip());

        return response()->json(['message' => 'Password updated successfully.']);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);
        $admin = Admin::where('email', $data['email'])->first();
        if ($admin && ! $admin->is_active) return $this->suspendedResetResponse();
        if ($admin) $this->passwordResets->send($admin, 'admin');
        return response()->json(['message' => 'If that email exists, a code has been sent.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email'], 'code' => ['required', 'digits:6'], 'password' => ['required', 'string', 'min:8', 'confirmed']]);
        $admin = Admin::where('email', $data['email'])->first();
        if (!$admin) return response()->json($this->passwordResets->failurePayload(PasswordResetCodeService::INVALID), 422);
        $status = $this->passwordResets->inspect($admin, 'admin', $data['code']);
        if ($status === PasswordResetCodeService::INVALID) return response()->json($this->passwordResets->failurePayload($status), 422);
        if (! $admin->is_active) return $this->suspendedResetResponse();
        if ($status !== PasswordResetCodeService::VALID || !$this->passwordResets->consume($admin, 'admin', $data['code'])) return response()->json($this->passwordResets->failurePayload($status), 422);
        $admin->forceFill(['password' => $data['password']])->save(); $admin->tokens()->delete();
        app(\App\Services\AccountSecurityMailService::class)->passwordChanged($admin, 'reset', $request->ip());
        return response()->json(['message' => 'Password reset successfully.']);
    }

    private function suspendedResetResponse(): JsonResponse
    {
        return response()->json(['message' => 'Your account is suspended. Please contact support.', 'code' => 'account_suspended'], 403);
    }


    protected function emailChangeKey(): string { return 'admin'; }
}

<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Platform\Models\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class PlatformUserController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->integer('per_page', 15)));
        $search = trim((string) $request->input('search', ''));

        $query = User::query()
            ->where('user_type', 'platform')
            ->with(['platformRoles:id,name,slug']);

        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $paginator = $query->orderByDesc('created_at')->paginate($perPage);
        $paginator->through(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'is_active' => $u->is_active,
            'otp_enabled' => $u->otp_enabled,
            'last_login_at' => $u->last_login_at?->toIso8601String(),
            'roles' => $u->platformRoles->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'slug' => $r->slug])->values(),
        ]);

        return ApiResponse::paginated($paginator, extraMeta: [
            'available_roles' => Role::query()
                ->where('scope', 'platform')
                ->whereNull('society_id')
                ->get(['id', 'name', 'slug', 'description']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:180', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'regex:'.IndianFormats::MOBILE_REGEX, Rule::unique('users', 'phone')],
            'password' => ['required', Password::min(12)],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')->where('scope', 'platform')],
            'otp_enabled' => ['boolean'],
        ]);

        $user = DB::transaction(function () use ($validated): User {
            $user = User::create([
                'name' => $validated['name'],
                'email' => strtolower(trim($validated['email'])),
                'phone' => isset($validated['phone']) ? IndianFormats::normalizeMobile($validated['phone']) : null,
                'password' => Hash::make($validated['password']),
                'user_type' => 'platform',
                'is_active' => true,
                'otp_enabled' => (bool) ($validated['otp_enabled'] ?? false),
                'password_changed_at' => now(),
            ]);

            $user->roles()->sync([$validated['role_id']]);

            return $user;
        });

        $this->auditLogger->log(
            action: 'platform_user.created',
            module: 'platform_users',
            userId: $request->user()?->id,
            recordType: User::class,
            recordId: $user->id,
            newValues: ['email' => $user->email, 'role_id' => $validated['role_id']],
            request: $request
        );

        return ApiResponse::created([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'is_active' => $user->is_active,
        ], 'Platform user created.');
    }

    public function update(Request $request, User $user): JsonResponse
    {
        if ($user->user_type !== 'platform') {
            return ApiResponse::error('Target user is not a platform user.', 404, 'NOT_FOUND');
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'phone' => ['nullable', 'regex:'.IndianFormats::MOBILE_REGEX, Rule::unique('users', 'phone')->ignore($user->id)],
            'role_id' => ['sometimes', 'integer', Rule::exists('roles', 'id')->where('scope', 'platform')],
            'otp_enabled' => ['sometimes', 'boolean'],
        ]);

        $payload = [];
        if (isset($validated['name'])) {
            $payload['name'] = $validated['name'];
        }
        if (array_key_exists('phone', $validated)) {
            $payload['phone'] = $validated['phone'] ? IndianFormats::normalizeMobile($validated['phone']) : null;
        }
        if (isset($validated['otp_enabled'])) {
            $payload['otp_enabled'] = $validated['otp_enabled'];
        }

        if ($payload !== []) {
            $user->update($payload);
        }
        if (isset($validated['role_id'])) {
            $user->roles()->sync([$validated['role_id']]);
        }

        $this->auditLogger->log(
            action: 'platform_user.updated',
            module: 'platform_users',
            userId: $request->user()?->id,
            recordType: User::class,
            recordId: $user->id,
            newValues: $validated,
            request: $request
        );

        return ApiResponse::success(null, 'Platform user updated.');
    }

    public function toggleStatus(Request $request, User $user): JsonResponse
    {
        if ($user->user_type !== 'platform') {
            return ApiResponse::error('Target user is not a platform user.', 404, 'NOT_FOUND');
        }

        if ($user->id === $request->user()?->id) {
            return ApiResponse::error('You cannot deactivate your own active account.', 422, 'SELF_DEACTIVATION_BLOCKED');
        }

        $validated = $request->validate(['is_active' => ['required', 'boolean']]);
        $user->update(['is_active' => $validated['is_active']]);

        // Invalidate all active sessions & tokens when deactivated
        if (! $validated['is_active']) {
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        $this->auditLogger->log(
            action: 'platform_user.status_changed',
            module: 'platform_users',
            userId: $request->user()?->id,
            recordType: User::class,
            recordId: $user->id,
            newValues: ['is_active' => $user->is_active],
            request: $request
        );

        return ApiResponse::success(['is_active' => $user->is_active], 'Platform user status updated.');
    }
}

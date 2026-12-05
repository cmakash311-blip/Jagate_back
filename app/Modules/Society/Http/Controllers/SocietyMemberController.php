<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Platform\Models\Role;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\UserSociety;
use App\Modules\Platform\Services\SubscriptionLimitService;
use App\Modules\Society\Models\Resident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SocietyMemberController extends Controller
{
    public function __construct(
        private readonly SubscriptionLimitService $limitService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $perPage = min(100, max(5, (int) $request->integer('per_page', 20)));

        $query = UserSociety::query()
            ->with(['user:id,name,email,phone,is_active,otp_enabled,last_login_at', 'role:id,name,slug'])
            ->where('society_id', $society->id)
            ->orderByDesc('id');

        if ($request->filled('role_slug')) {
            $slug = (string) $request->input('role_slug');
            $query->whereHas('role', fn ($q) => $q->where('slug', $slug));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->whereHas('user', function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:180'],
            'phone' => ['required', 'regex:'.IndianFormats::MOBILE_REGEX],
            'role_slug' => ['required', 'string', 'max:80'],
            'password' => ['nullable', 'string', 'min:8', 'max:100'],
            'otp_enabled' => ['boolean'],
            'is_primary' => ['boolean'],
        ]);

        $role = Role::query()
            ->where('scope', 'society')
            ->whereNull('society_id')
            ->where('slug', $validated['role_slug'])
            ->first();

        if ($role === null) {
            return ApiResponse::error('Invalid society role.', 422, 'INVALID_ROLE');
        }

        $normalizedPhone = IndianFormats::normalizeMobile($validated['phone']);
        $normalizedEmail = strtolower(trim($validated['email']));

        $emailUser = User::query()->where('email', $normalizedEmail)->first();
        $phoneUser = User::query()->where('phone', $normalizedPhone)->first();

        if ($emailUser !== null && $phoneUser !== null && $emailUser->id !== $phoneUser->id) {
            return ApiResponse::error(
                'The email and mobile number belong to two different existing accounts.',
                422,
                'CONFLICTING_USER_IDENTITY'
            );
        }

        if ($phoneUser !== null && $phoneUser->email !== $normalizedEmail) {
            return ApiResponse::error(
                'This mobile number is already registered to another user. Please enter a unique mobile number.',
                422,
                'PHONE_ALREADY_REGISTERED'
            );
        }

        if ($emailUser !== null && $emailUser->phone !== $normalizedPhone) {
            return ApiResponse::error(
                'This email is already registered to another user with a different mobile number.',
                422,
                'EMAIL_ALREADY_REGISTERED'
            );
        }

        $existingUser = $emailUser ?? $phoneUser;

        if ($existingUser !== null && $existingUser->user_type === 'platform') {
            return ApiResponse::error(
                'Platform admin accounts cannot be assigned as society members.',
                422,
                'PLATFORM_USER_FORBIDDEN'
            );
        }

        if (
            $existingUser !== null
            && ($society->primary_admin_user_id === $existingUser->id || $request->user()?->id === $existingUser->id)
            && $role->slug !== 'society_admin'
        ) {
            return ApiResponse::error(
                'Cannot downgrade the active or Primary Society Admin role here. Use the Platform portal to change Primary Admin.',
                422,
                'PRIMARY_ADMIN_IMMUTABLE'
            );
        }

        $alreadyMember = $existingUser !== null && UserSociety::query()
            ->where('user_id', $existingUser->id)
            ->where('society_id', $society->id)
            ->exists();

        if (! $alreadyMember) {
            $currentMembersCount = UserSociety::query()
                ->where('society_id', $society->id)
                ->where('status', 'active')
                ->count();

            if (! $this->limitService->canAddUsers($society, $currentMembersCount, 1)) {
                return ApiResponse::error(
                    'User limit reached for your current subscription plan.',
                    422,
                    'PLAN_USER_LIMIT_EXCEEDED'
                );
            }
        }

        $membership = DB::transaction(function () use ($existingUser, $validated, $normalizedEmail, $normalizedPhone, $role, $society, $request): UserSociety {
            $user = $existingUser;
            if ($user === null) {
                $user = User::create([
                    'name' => $validated['name'],
                    'email' => $normalizedEmail,
                    'phone' => $normalizedPhone,
                    'password' => Hash::make($validated['password'] ?? Str::random(16)),
                    'user_type' => 'society',
                    'is_active' => true,
                    'otp_enabled' => (bool) ($validated['otp_enabled'] ?? false),
                ]);
            } elseif (! empty($validated['password'])) {
                $user->update([
                    'password' => Hash::make($validated['password']),
                    'otp_enabled' => array_key_exists('otp_enabled', $validated)
                        ? (bool) $validated['otp_enabled']
                        : $user->otp_enabled,
                ]);
            }

            $existingForSociety = UserSociety::query()
                ->where('user_id', $user->id)
                ->where('society_id', $society->id)
                ->first();

            if ($existingForSociety !== null) {
                $existingForSociety->update([
                    'role_id' => $role->id,
                    'status' => 'active',
                    'assigned_by' => $request->user()?->id,
                ]);

                $this->linkMatchingResidents($society->id, $user->id, $normalizedEmail, $normalizedPhone);

                return $existingForSociety;
            }

            $hasPrimary = UserSociety::query()
                ->where('user_id', $user->id)
                ->where('is_primary', true)
                ->exists();

            $membership = UserSociety::create([
                'user_id' => $user->id,
                'society_id' => $society->id,
                'role_id' => $role->id,
                'is_primary' => $validated['is_primary'] ?? (! $hasPrimary),
                'status' => 'active',
                'assigned_by' => $request->user()?->id,
            ]);

            $this->linkMatchingResidents($society->id, $user->id, $normalizedEmail, $normalizedPhone);

            return $membership;
        });

        $this->auditLogger->log(
            'society_member.assigned',
            'users',
            $request->user()?->id,
            $society->id,
            UserSociety::class,
            $membership->id,
            null,
            ['user_id' => $membership->user_id, 'role_slug' => $role->slug],
            $request
        );

        return ApiResponse::created($membership->load(['user:id,name,email,phone,is_active', 'role:id,name,slug']), 'Society member assigned.');
    }

    public function update(Request $request, int $membershipId): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $membership = UserSociety::query()
            ->where('society_id', $society->id)
            ->find($membershipId);

        if ($membership === null) {
            return ApiResponse::error('Society membership not found.', 404, 'NOT_FOUND');
        }

        $validated = $request->validate([
            'role_slug' => ['sometimes', 'string', 'max:80'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'is_primary' => ['sometimes', 'boolean'],
            'password' => ['nullable', 'string', 'min:8', 'max:100'],
        ]);

        if ($society->primary_admin_user_id === $membership->user_id || $request->user()?->id === $membership->user_id) {
            if (isset($validated['role_slug']) && $validated['role_slug'] !== 'society_admin') {
                return ApiResponse::error('Cannot downgrade your own or the Primary Society Admin role.', 422, 'PRIMARY_ADMIN_IMMUTABLE');
            }
            if (isset($validated['status']) && $validated['status'] !== 'active') {
                return ApiResponse::error('Cannot deactivate your own or the Primary Society Admin account.', 422, 'PRIMARY_ADMIN_IMMUTABLE');
            }
        }

        if (isset($validated['role_slug'])) {
            $role = Role::query()
                ->where('scope', 'society')
                ->whereNull('society_id')
                ->where('slug', $validated['role_slug'])
                ->first();
            if ($role === null) {
                return ApiResponse::error('Invalid society role.', 422, 'INVALID_ROLE');
            }
            $membership->role_id = $role->id;
        }

        if (isset($validated['status'])) {
            $membership->status = $validated['status'];
        }
        if (isset($validated['is_primary'])) {
            $membership->is_primary = (bool) $validated['is_primary'];
        }

        $membership->save();

        if (! empty($validated['password']) && $membership->user !== null) {
            $membership->user->update(['password' => Hash::make($validated['password'])]);
        }

        $this->auditLogger->log(
            'society_member.updated',
            'users',
            $request->user()?->id,
            $society->id,
            UserSociety::class,
            $membership->id,
            null,
            $validated,
            $request
        );

        return ApiResponse::success(
            $membership->fresh(['user:id,name,email,phone,is_active', 'role:id,name,slug']),
            'Society member updated.'
        );
    }

    private function linkMatchingResidents(int $societyId, int $userId, string $email, string $phone): void
    {
        Resident::query()
            ->where('society_id', $societyId)
            ->whereNull('user_id')
            ->where(function ($q) use ($email, $phone): void {
                $q->where('email', $email)->orWhere('mobile', $phone);
            })
            ->update(['user_id' => $userId]);
    }
}


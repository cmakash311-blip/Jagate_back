<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Services\FileStorageService;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Platform\Models\Role;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\UserSociety;
use App\Modules\Platform\Services\SubscriptionLimitService;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\FlatHistory;
use App\Modules\Society\Models\Resident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ResidentController extends Controller
{
    public function __construct(
        private readonly FileStorageService $fileStorage,
        private readonly SubscriptionLimitService $limitService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(5, (int) $request->integer('per_page', 20)));
        $query = Resident::query()
            ->with(['flat:id,flat_number,building_id', 'flat.building:id,name,code'])
            ->orderByDesc('id');

        if ($request->filled('flat_id')) {
            $query->where('flat_id', $request->integer('flat_id'));
        }
        if ($request->filled('resident_type')) {
            $query->where('resident_type', $request->input('resident_type'));
        }
        if ($request->filled('account_status')) {
            $query->where('account_status', $request->input('account_status'));
        }
        if ($request->filled('verification_status')) {
            $query->where('verification_status', $request->input('verification_status'));
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'flat_id' => ['required', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'resident_type' => ['required', Rule::in(['owner', 'co_owner', 'tenant', 'family_member'])],
            'name' => ['required', 'string', 'max:150'],
            'mobile' => ['required', 'regex:'.IndianFormats::MOBILE_REGEX],
            'email' => ['nullable', 'email', 'max:180'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'regex:'.IndianFormats::MOBILE_REGEX],
            'relationship_with_flat' => ['nullable', 'string', 'max:40'],
            'move_in_date' => ['nullable', 'date'],
            'is_primary_contact' => ['boolean'],
            'login_password' => ['nullable', 'string', 'min:8', 'max:100'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $normalizedMobile = IndianFormats::normalizeMobile($validated['mobile']);
        $normalizedEmail = isset($validated['email']) ? strtolower(trim($validated['email'])) : null;
        $loginPassword = $validated['login_password'] ?? null;
        $existingLoginUser = null;

        if (! empty($loginPassword)) {
            if (empty($normalizedEmail)) {
                return ApiResponse::error(
                    'Email is required when setting a Mobile App login password.',
                    422,
                    'EMAIL_REQUIRED_FOR_LOGIN'
                );
            }

            $emailUser = User::query()->where('email', $normalizedEmail)->first();
            $phoneUser = User::query()->where('phone', $normalizedMobile)->first();

            if ($emailUser !== null && $phoneUser !== null && $emailUser->id !== $phoneUser->id) {
                return ApiResponse::error(
                    'The email and mobile belong to two different existing login accounts.',
                    422,
                    'CONFLICTING_USER_IDENTITY'
                );
            }
            if ($phoneUser !== null && $phoneUser->email !== $normalizedEmail) {
                return ApiResponse::error(
                    'This mobile number is already registered to another user login. Use a unique mobile number.',
                    422,
                    'PHONE_ALREADY_REGISTERED'
                );
            }
            if ($emailUser !== null && $emailUser->phone !== $normalizedMobile) {
                return ApiResponse::error(
                    'This email is already registered to another user login with a different mobile.',
                    422,
                    'EMAIL_ALREADY_REGISTERED'
                );
            }

            $existingLoginUser = $emailUser ?? $phoneUser;
            if ($existingLoginUser !== null && $existingLoginUser->user_type === 'platform') {
                return ApiResponse::error(
                    'Platform admin accounts cannot be linked to a society resident.',
                    422,
                    'PLATFORM_USER_FORBIDDEN'
                );
            }

            $alreadyMember = $existingLoginUser !== null && UserSociety::query()
                ->where('user_id', $existingLoginUser->id)
                ->where('society_id', $society->id)
                ->exists();

            if (! $alreadyMember) {
                $currentMembersCount = UserSociety::query()
                    ->where('society_id', $society->id)
                    ->where('status', 'active')
                    ->count();
                if (! $this->limitService->canAddUsers($society, $currentMembersCount, 1)) {
                    return ApiResponse::error('User limit reached for your current subscription plan.', 422, 'PLAN_USER_LIMIT_EXCEEDED');
                }
            }
        }

        $photoPath = null;
        if ($request->hasFile('photo')) {
            $photoFile = $request->file('photo');
            if (! $this->limitService->canStoreBytes($society, (int) ($photoFile->getSize() ?? 0))) {
                return ApiResponse::error('Society storage quota exceeded.', 422, 'STORAGE_LIMIT_EXCEEDED');
            }
            try {
                $photoPath = $this->fileStorage->storeSocietyFile($photoFile, $society->id, 'residents', 'private');
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 422, 'INVALID_FILE');
            }
        }

        $resident = DB::transaction(function () use ($validated, $photoPath, $request, $society, $normalizedMobile, $normalizedEmail, $loginPassword, $existingLoginUser): Resident {
            $linkedUserId = null;
            if (! empty($loginPassword) && $normalizedEmail !== null) {
                $loginUser = $existingLoginUser;
                if ($loginUser === null) {
                    $loginUser = User::create([
                        'name' => $validated['name'],
                        'email' => $normalizedEmail,
                        'phone' => $normalizedMobile,
                        'password' => Hash::make($loginPassword),
                        'user_type' => 'society',
                        'is_active' => true,
                        'otp_enabled' => false,
                    ]);
                } else {
                    $loginUser->update(['password' => Hash::make($loginPassword)]);
                }

                $alreadyInSociety = UserSociety::query()
                    ->where('user_id', $loginUser->id)
                    ->where('society_id', $society->id)
                    ->first();

                if ($alreadyInSociety === null) {
                    $residentRole = Role::query()
                        ->where('scope', 'society')
                        ->whereNull('society_id')
                        ->where('slug', 'resident')
                        ->firstOrFail();

                    $hasPrimary = UserSociety::query()
                        ->where('user_id', $loginUser->id)
                        ->where('is_primary', true)
                        ->exists();

                    UserSociety::create([
                        'user_id' => $loginUser->id,
                        'society_id' => $society->id,
                        'role_id' => $residentRole->id,
                        'is_primary' => ! $hasPrimary,
                        'status' => 'active',
                        'assigned_by' => $request->user()?->id,
                    ]);
                }

                $linkedUserId = $loginUser->id;
            } elseif ($normalizedEmail !== null || $normalizedMobile !== '') {
                $matchedUser = User::query()
                    ->where('user_type', 'society')
                    ->where(function ($q) use ($normalizedEmail, $normalizedMobile): void {
                        $q->where('phone', $normalizedMobile);
                        if ($normalizedEmail !== null) {
                            $q->orWhere('email', $normalizedEmail);
                        }
                    })
                    ->first();

                if ($matchedUser !== null && UserSociety::query()->where('user_id', $matchedUser->id)->where('society_id', $society->id)->where('status', 'active')->exists()) {
                    $linkedUserId = $matchedUser->id;
                }
            }

            $resident = Resident::create([
                'society_id' => $society->id,
                'user_id' => $linkedUserId,
                'flat_id' => $validated['flat_id'],
                'resident_type' => $validated['resident_type'],
                'name' => $validated['name'],
                'mobile' => $normalizedMobile,
                'email' => $normalizedEmail,
                'photo_path' => $photoPath,
                'emergency_contact_name' => $validated['emergency_contact_name'] ?? null,
                'emergency_contact_phone' => isset($validated['emergency_contact_phone'])
                    ? IndianFormats::normalizeMobile($validated['emergency_contact_phone'])
                    : null,
                'relationship_with_flat' => $validated['relationship_with_flat'] ?? $validated['resident_type'],
                'move_in_date' => $validated['move_in_date'] ?? now()->toDateString(),
                'verification_status' => 'pending',
                'account_status' => 'active',
                'is_primary_contact' => (bool) ($validated['is_primary_contact'] ?? false),
            ]);

            $flat = Flat::query()->findOrFail($validated['flat_id']);
            if ($flat->occupancy_status === 'vacant') {
                $flat->update([
                    'occupancy_status' => $validated['resident_type'] === 'tenant' ? 'tenant_occupied' : 'owner_occupied',
                ]);
            }

            if (in_array($validated['resident_type'], ['owner', 'co_owner'], true)) {
                FlatHistory::create([
                    'society_id' => $society->id,
                    'flat_id' => $flat->id,
                    'event_type' => 'owner_added',
                    'occupant_type' => $validated['resident_type'],
                    'occupant_name' => $resident->name,
                    'occupant_phone' => $resident->mobile,
                    'effective_from' => $resident->move_in_date,
                    'recorded_by' => $request->user()?->id,
                    'created_at' => now(),
                ]);
            }

            return $resident;
        });

        $this->auditLogger->log('resident.created', 'residents', $request->user()?->id, $society->id, Resident::class, $resident->id, null, ['name' => $resident->name, 'flat_id' => $resident->flat_id], $request);

        return ApiResponse::created($resident->load('flat.building'), 'Resident registered.');
    }

    public function show(Resident $resident): JsonResponse
    {
        $resident->load(['flat.building', 'familyMembers', 'vehicles']);

        return ApiResponse::success(['resident' => $resident]);
    }

    public function update(Request $request, Resident $resident): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'mobile' => ['sometimes', 'regex:'.IndianFormats::MOBILE_REGEX],
            'email' => ['nullable', 'email', 'max:180'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'regex:'.IndianFormats::MOBILE_REGEX],
            'move_in_date' => ['nullable', 'date'],
            'move_out_date' => ['nullable', 'date'],
            'is_primary_contact' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['mobile'])) {
            $validated['mobile'] = IndianFormats::normalizeMobile($validated['mobile']);
        }
        if (isset($validated['emergency_contact_phone'])) {
            $validated['emergency_contact_phone'] = IndianFormats::normalizeMobile($validated['emergency_contact_phone']);
        }
        if (isset($validated['email'])) {
            $validated['email'] = strtolower($validated['email']);
        }

        $resident->update($validated);

        $this->auditLogger->log('resident.updated', 'residents', $request->user()?->id, $society->id, Resident::class, $resident->id, null, $validated, $request);

        return ApiResponse::success($resident->fresh('flat.building'), 'Resident updated.');
    }

    public function verify(Request $request, Resident $resident): JsonResponse
    {
        $validated = $request->validate([
            'verification_status' => ['required', Rule::in(['verified', 'rejected'])],
        ]);

        $resident->update([
            'verification_status' => $validated['verification_status'],
            'verified_at' => $validated['verification_status'] === 'verified' ? now() : null,
            'verified_by' => $request->user()?->id,
        ]);

        return ApiResponse::success($resident->fresh(), 'Resident verification updated.');
    }

    public function toggleStatus(Request $request, Resident $resident): JsonResponse
    {
        $validated = $request->validate([
            'account_status' => ['required', Rule::in(['active', 'inactive', 'moved_out'])],
            'move_out_date' => ['nullable', 'date'],
        ]);

        $resident->update([
            'account_status' => $validated['account_status'],
            'move_out_date' => $validated['account_status'] === 'moved_out'
                ? ($validated['move_out_date'] ?? now()->toDateString())
                : ($validated['account_status'] === 'active' ? null : $resident->move_out_date),
        ]);

        return ApiResponse::success($resident->fresh(), 'Resident status updated.');
    }

    public function createLogin(Request $request, Resident $resident): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'email' => ['nullable', 'email', 'max:180'],
            'mobile' => ['nullable', 'regex:'.IndianFormats::MOBILE_REGEX],
            'password' => ['required', 'string', 'min:8', 'max:100'],
        ]);

        $email = isset($validated['email']) ? strtolower(trim($validated['email'])) : ($resident->email ? strtolower(trim($resident->email)) : null);
        $mobile = isset($validated['mobile']) ? IndianFormats::normalizeMobile($validated['mobile']) : $resident->mobile;

        if (empty($email)) {
            return ApiResponse::error('Email is required to create mobile app login credentials.', 422, 'EMAIL_REQUIRED_FOR_LOGIN');
        }

        $emailUser = User::query()->where('email', $email)->first();
        $phoneUser = User::query()->where('phone', $mobile)->first();

        if ($emailUser !== null && $phoneUser !== null && $emailUser->id !== $phoneUser->id) {
            return ApiResponse::error('The email and mobile belong to two different existing accounts.', 422, 'CONFLICTING_USER_IDENTITY');
        }
        if ($phoneUser !== null && $phoneUser->email !== $email) {
            return ApiResponse::error('This mobile number is already registered to another user login. Enter a unique mobile number.', 422, 'PHONE_ALREADY_REGISTERED');
        }
        if ($emailUser !== null && $emailUser->phone !== $mobile) {
            return ApiResponse::error('This email is already registered to another user login with a different mobile.', 422, 'EMAIL_ALREADY_REGISTERED');
        }

        $existingUser = $emailUser ?? $phoneUser;
        if ($existingUser !== null && $existingUser->user_type === 'platform') {
            return ApiResponse::error('Platform admin accounts cannot be linked to a society resident.', 422, 'PLATFORM_USER_FORBIDDEN');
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
                return ApiResponse::error('User limit reached for your current subscription plan.', 422, 'PLAN_USER_LIMIT_EXCEEDED');
            }
        }

        $updatedResident = DB::transaction(function () use ($existingUser, $resident, $society, $email, $mobile, $validated, $request): Resident {
            $user = $existingUser;
            if ($user === null) {
                $user = User::create([
                    'name' => $resident->name,
                    'email' => $email,
                    'phone' => $mobile,
                    'password' => Hash::make($validated['password']),
                    'user_type' => 'society',
                    'is_active' => true,
                    'otp_enabled' => false,
                ]);
            } else {
                $user->update(['password' => Hash::make($validated['password'])]);
            }

            if (! UserSociety::query()->where('user_id', $user->id)->where('society_id', $society->id)->exists()) {
                $roleSlug = $resident->resident_type === 'tenant' ? 'tenant' : 'resident';
                $role = Role::query()->where('scope', 'society')->whereNull('society_id')->where('slug', $roleSlug)->firstOrFail();
                $hasPrimary = UserSociety::query()->where('user_id', $user->id)->where('is_primary', true)->exists();

                UserSociety::create([
                    'user_id' => $user->id,
                    'society_id' => $society->id,
                    'role_id' => $role->id,
                    'is_primary' => ! $hasPrimary,
                    'status' => 'active',
                    'assigned_by' => $request->user()?->id,
                ]);
            }

            $resident->update([
                'user_id' => $user->id,
                'email' => $email,
                'mobile' => $mobile,
                'account_status' => 'active',
                'move_out_date' => null,
            ]);

            return $resident->fresh('flat.building');
        });

        return ApiResponse::success($updatedResident, 'Mobile app login created and linked to resident flat.');
    }

    public function downloadPhoto(Resident $resident): StreamedResponse
    {
        if (! $resident->photo_path) {
            abort(404);
        }

        return $this->fileStorage->streamFile($resident->photo_path, false);
    }
}

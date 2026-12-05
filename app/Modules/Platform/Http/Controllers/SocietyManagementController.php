<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Services\FileStorageService;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Platform\Models\Role;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\SocietyModule;
use App\Modules\Platform\Models\SubscriptionPlan;
use App\Modules\Platform\Models\UserSociety;
use App\Modules\Platform\Services\SubscriptionLimitService;
use App\Modules\Platform\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class SocietyManagementController extends Controller
{
    public function __construct(
        private readonly FileStorageService $fileStorage,
        private readonly SubscriptionService $subscriptionService,
        private readonly SubscriptionLimitService $limitService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->integer('per_page', 15)));
        $search = trim((string) $request->input('search', ''));
        $status = $request->input('status');
        $state = $request->input('state');

        $query = Society::query()
            ->with(['primaryAdmin:id,name,email,phone', 'latestSubscription.plan:id,name,slug,max_flats,max_users,max_storage_mb']);

        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('contact_email', 'like', "%{$search}%");
            });
        }

        if ($status) {
            $query->where('status', $status);
        }

        if ($state) {
            $query->where('state', $state);
        }

        $sortField = in_array($request->input('sort'), ['name', 'code', 'created_at', 'status'], true)
            ? $request->input('sort')
            : 'created_at';
        $sortDir = $request->input('dir') === 'asc' ? 'asc' : 'desc';

        $paginator = $query->orderBy($sortField, $sortDir)->paginate($perPage);

        $paginator->through(fn (Society $society) => $this->transformSociety($society));

        return ApiResponse::paginated($paginator);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:180'],
            'code' => ['nullable', 'string', 'max:32', 'alpha_dash', Rule::unique('societies', 'code')],
            'address_line_1' => ['required', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['required', 'string', 'max:100'],
            'pin_code' => ['required', 'regex:'.IndianFormats::PIN_CODE_REGEX],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'contact_phone' => ['required', 'regex:'.IndianFormats::MOBILE_REGEX],
            'contact_email' => ['required', 'email', 'max:180'],
            'registration_number' => ['nullable', 'string', 'max:100'],
            'pan_number' => ['nullable', 'regex:'.IndianFormats::PAN_REGEX],
            'gst_number' => ['nullable', 'regex:'.IndianFormats::GST_REGEX],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'trial', 'suspended'])],
            'financial_year_start_month' => ['nullable', 'integer', 'between:1,12'],
            'default_language' => ['nullable', 'string', 'max:10'],
            'logo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'plan_id' => ['nullable', 'integer', 'exists:subscription_plans,id'],
            'billing_cycle' => ['nullable', Rule::in(['free', 'trial', 'monthly', 'yearly'])],
            'admin_name' => ['nullable', 'string', 'max:150'],
            'admin_email' => ['nullable', 'email', 'max:180'],
            'admin_phone' => ['nullable', 'regex:'.IndianFormats::MOBILE_REGEX],
            'admin_password' => ['nullable', Password::min(12)],
        ]);

        $actor = $request->user();

        $society = DB::transaction(function () use ($validated, $request, $actor): Society {
            $code = strtoupper($validated['code'] ?? $this->generateUniqueSocietyCode($validated['name']));

            $society = Society::create([
                'name' => $validated['name'],
                'code' => $code,
                'address_line_1' => $validated['address_line_1'],
                'address_line_2' => $validated['address_line_2'] ?? null,
                'city' => $validated['city'],
                'state' => $validated['state'],
                'pin_code' => $validated['pin_code'],
                'contact_name' => $validated['contact_name'] ?? null,
                'contact_phone' => IndianFormats::normalizeMobile($validated['contact_phone']),
                'contact_email' => strtolower($validated['contact_email']),
                'registration_number' => $validated['registration_number'] ?? null,
                'pan_number' => isset($validated['pan_number']) ? strtoupper($validated['pan_number']) : null,
                'gst_number' => isset($validated['gst_number']) ? strtoupper($validated['gst_number']) : null,
                'status' => $validated['status'] ?? 'trial',
                'is_active' => ($validated['status'] ?? 'trial') !== 'inactive' && ($validated['status'] ?? 'trial') !== 'suspended',
                'timezone' => 'Asia/Kolkata',
                'currency' => 'INR',
                'date_format' => 'd/m/Y',
                'financial_year_start_month' => $validated['financial_year_start_month'] ?? 4,
                'default_language' => $validated['default_language'] ?? 'en',
                'created_by' => $actor?->id,
            ]);

            if ($request->hasFile('logo')) {
                $logoPath = $this->fileStorage->storeSocietyFile(
                    $request->file('logo'),
                    $society->id,
                    'logo',
                    'public'
                );
                $society->update(['logo_path' => $logoPath]);
            }

            if (! empty($validated['admin_email'])) {
                $this->attachSocietyAdmin(
                    $society,
                    $validated['admin_name'] ?? ($validated['contact_name'] ?? $society->name.' Admin'),
                    $validated['admin_email'],
                    $validated['admin_phone'] ?? $validated['contact_phone'],
                    $validated['admin_password'] ?? null,
                    $actor
                );
            }

            if (! empty($validated['plan_id'])) {
                $plan = SubscriptionPlan::query()->findOrFail($validated['plan_id']);
                $this->subscriptionService->activate(
                    $society,
                    $plan,
                    $validated['billing_cycle'] ?? ($plan->slug === 'free' ? 'free' : 'trial'),
                    $actor
                );
            }

            $this->auditLogger->log(
                action: 'society.created',
                module: 'societies',
                userId: $actor?->id,
                societyId: $society->id,
                recordType: Society::class,
                recordId: $society->id,
                newValues: $society->toArray(),
                request: $request
            );

            return $society;
        });

        return ApiResponse::created(
            $this->transformSociety($society->fresh(['primaryAdmin', 'latestSubscription.plan'])),
            'Society created successfully.'
        );
    }

    public function show(Society $society): JsonResponse
    {
        $society->load(['primaryAdmin:id,name,email,phone', 'latestSubscription.plan', 'moduleOverrides']);

        return ApiResponse::success([
            'society' => $this->transformSociety($society),
            'usage' => $this->buildUsageSummary($society),
            'modules' => $this->buildModuleStatusList($society),
        ]);
    }

    public function update(Request $request, Society $society): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:180'],
            'code' => ['sometimes', 'string', 'max:32', 'alpha_dash', Rule::unique('societies', 'code')->ignore($society->id)],
            'address_line_1' => ['sometimes', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'string', 'max:100'],
            'state' => ['sometimes', 'string', 'max:100'],
            'pin_code' => ['sometimes', 'regex:'.IndianFormats::PIN_CODE_REGEX],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'contact_phone' => ['sometimes', 'regex:'.IndianFormats::MOBILE_REGEX],
            'contact_email' => ['sometimes', 'email', 'max:180'],
            'registration_number' => ['nullable', 'string', 'max:100'],
            'pan_number' => ['nullable', 'regex:'.IndianFormats::PAN_REGEX],
            'gst_number' => ['nullable', 'regex:'.IndianFormats::GST_REGEX],
            'financial_year_start_month' => ['nullable', 'integer', 'between:1,12'],
            'default_language' => ['nullable', 'string', 'max:10'],
            'logo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $oldValues = $society->toArray();

        if (isset($validated['code'])) {
            $validated['code'] = strtoupper($validated['code']);
        }
        if (isset($validated['contact_phone'])) {
            $validated['contact_phone'] = IndianFormats::normalizeMobile($validated['contact_phone']);
        }
        if (isset($validated['contact_email'])) {
            $validated['contact_email'] = strtolower($validated['contact_email']);
        }
        if (isset($validated['pan_number'])) {
            $validated['pan_number'] = strtoupper($validated['pan_number']);
        }
        if (isset($validated['gst_number'])) {
            $validated['gst_number'] = strtoupper($validated['gst_number']);
        }

        if ($request->hasFile('logo')) {
            $this->fileStorage->deleteStoredPath($society->logo_path);
            $validated['logo_path'] = $this->fileStorage->storeSocietyFile(
                $request->file('logo'),
                $society->id,
                'logo',
                'public'
            );
        }
        unset($validated['logo']);

        $society->update($validated);

        $this->auditLogger->log(
            action: 'society.updated',
            module: 'societies',
            userId: $request->user()?->id,
            societyId: $society->id,
            recordType: Society::class,
            recordId: $society->id,
            oldValues: $oldValues,
            newValues: $society->fresh()->toArray(),
            request: $request
        );

        return ApiResponse::success(
            $this->transformSociety($society->fresh(['primaryAdmin', 'latestSubscription.plan'])),
            'Society updated successfully.'
        );
    }

    public function toggleStatus(Request $request, Society $society): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'inactive', 'trial', 'suspended'])],
        ]);

        $oldValues = ['status' => $society->status, 'is_active' => $society->is_active];
        $isActive = in_array($validated['status'], ['active', 'trial'], true);

        $society->update([
            'status' => $validated['status'],
            'is_active' => $isActive,
        ]);

        $this->auditLogger->log(
            action: 'society.status_changed',
            module: 'societies',
            userId: $request->user()?->id,
            societyId: $society->id,
            recordType: Society::class,
            recordId: $society->id,
            oldValues: $oldValues,
            newValues: ['status' => $society->status, 'is_active' => $society->is_active],
            request: $request
        );

        return ApiResponse::success($this->transformSociety($society->fresh(['primaryAdmin', 'latestSubscription.plan'])), 'Society status updated.');
    }

    public function assignAdmin(Request $request, Society $society): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:180'],
            'phone' => ['required', 'regex:'.IndianFormats::MOBILE_REGEX],
            'password' => ['nullable', Password::min(12)],
        ]);

        $admin = DB::transaction(fn () => $this->attachSocietyAdmin(
            $society,
            $validated['name'],
            $validated['email'],
            $validated['phone'],
            $validated['password'] ?? null,
            $request->user()
        ));

        $this->auditLogger->log(
            action: 'society.admin_assigned',
            module: 'societies',
            userId: $request->user()?->id,
            societyId: $society->id,
            recordType: User::class,
            recordId: $admin->id,
            newValues: ['admin_user_id' => $admin->id, 'email' => $admin->email],
            request: $request
        );

        return ApiResponse::success([
            'admin' => [
                'id' => $admin->id,
                'name' => $admin->name,
                'email' => $admin->email,
                'phone' => $admin->phone,
            ],
        ], 'Society administrator assigned.');
    }

    public function usage(Society $society): JsonResponse
    {
        return ApiResponse::success([
            'usage' => $this->buildUsageSummary($society),
            'modules' => $this->buildModuleStatusList($society),
        ]);
    }

    public function toggleModule(Request $request, Society $society): JsonResponse
    {
        $validated = $request->validate([
            'module_key' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
            'is_enabled' => ['required', 'boolean'],
        ]);

        $override = SocietyModule::query()->updateOrCreate(
            ['society_id' => $society->id, 'module_key' => $validated['module_key']],
            ['is_enabled' => $validated['is_enabled'], 'updated_by' => $request->user()?->id]
        );

        $this->auditLogger->log(
            action: 'society.module_toggled',
            module: 'modules',
            userId: $request->user()?->id,
            societyId: $society->id,
            recordType: SocietyModule::class,
            recordId: $override->id,
            newValues: ['module_key' => $override->module_key, 'is_enabled' => $override->is_enabled],
            request: $request
        );

        return ApiResponse::success([
            'module' => $override,
            'modules' => $this->buildModuleStatusList($society),
        ], 'Module status updated.');
    }

    private function attachSocietyAdmin(
        Society $society,
        string $name,
        string $email,
        string $phone,
        ?string $rawPassword,
        ?User $actor,
    ): User {
        $normalizedEmail = strtolower(trim($email));
        $normalizedPhone = IndianFormats::normalizeMobile($phone);

        $user = User::query()->where('email', $normalizedEmail)->first();
        if ($user === null) {
            $user = User::create([
                'name' => $name,
                'email' => $normalizedEmail,
                'phone' => $normalizedPhone,
                'password' => Hash::make($rawPassword ?: Str::random(24)),
                'user_type' => 'society',
                'is_active' => true,
            ]);
        } elseif ($user->user_type === 'society' && ! empty($rawPassword)) {
            $user->update([
                'name' => $name,
                'phone' => $normalizedPhone,
                'password' => Hash::make($rawPassword),
            ]);
        }

        $role = Role::query()->where('scope', 'society')->where('slug', 'society_admin')->firstOrFail();

        $membership = UserSociety::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'society_id' => $society->id,
            ],
            [
                'role_id' => $role->id,
                'is_primary' => true,
                'status' => 'active',
                'assigned_by' => $actor?->id,
            ]
        );

        UserSociety::query()
            ->where('user_id', $user->id)
            ->where('society_id', $society->id)
            ->where('id', '!=', $membership->id)
            ->delete();

        $society->update(['primary_admin_user_id' => $user->id]);

        return $user;
    }

    private function buildUsageSummary(Society $society): array
    {
        $sub = $this->limitService->getActiveSubscription($society);
        $plan = $sub?->plan;

        $usersCount = UserSociety::query()->where('society_id', $society->id)->distinct('user_id')->count('user_id');
        $flatsCount = Schema::hasTable('flats')
            ? (int) DB::table('flats')->where('society_id', $society->id)->count()
            : 0;
        $storageBytes = $this->fileStorage->getSocietyStorageBytes($society->id);
        $storageMb = round($storageBytes / (1024 * 1024), 2);

        return [
            'flats_used' => $flatsCount,
            'flats_limit' => $plan?->max_flats,
            'users_used' => $usersCount,
            'users_limit' => $plan?->max_users,
            'storage_used_bytes' => $storageBytes,
            'storage_used_mb' => $storageMb,
            'storage_limit_mb' => $plan?->max_storage_mb,
            'is_operational' => $this->limitService->isSocietyOperational($society),
        ];
    }

    private function buildModuleStatusList(Society $society): array
    {
        $allModules = [
            'gatekeeper',
            'resident_app',
            'billing',
            'complaints',
            'notices',
            'parking',
            'facilities',
            'accounting',
            'community',
            'hardware_api',
        ];

        $result = [];
        foreach ($allModules as $key) {
            $result[] = [
                'module_key' => $key,
                'is_enabled' => $this->limitService->isModuleEnabled($society, $key),
            ];
        }

        return $result;
    }

    private function transformSociety(Society $society): array
    {
        $sub = $society->latestSubscription;

        return [
            'id' => $society->id,
            'name' => $society->name,
            'code' => $society->code,
            'logo_url' => $society->logo_path ? "/api/v1/files/society-logo/{$society->id}" : null,
            'address_line_1' => $society->address_line_1,
            'address_line_2' => $society->address_line_2,
            'city' => $society->city,
            'state' => $society->state,
            'pin_code' => $society->pin_code,
            'contact_name' => $society->contact_name,
            'contact_phone' => $society->contact_phone,
            'contact_email' => $society->contact_email,
            'registration_number' => $society->registration_number,
            'pan_number' => $society->pan_number,
            'gst_number' => $society->gst_number,
            'status' => $society->status,
            'is_active' => $society->is_active,
            'timezone' => $society->timezone,
            'currency' => $society->currency,
            'date_format' => $society->date_format,
            'financial_year_start_month' => $society->financial_year_start_month,
            'default_language' => $society->default_language,
            'primary_admin' => $society->primaryAdmin ? [
                'id' => $society->primaryAdmin->id,
                'name' => $society->primaryAdmin->name,
                'email' => $society->primaryAdmin->email,
                'phone' => $society->primaryAdmin->phone,
            ] : null,
            'subscription' => $sub ? [
                'id' => $sub->id,
                'plan_id' => $sub->plan_id,
                'plan_name' => $sub->plan?->name,
                'plan_slug' => $sub->plan?->slug,
                'billing_cycle' => $sub->billing_cycle,
                'status' => $sub->status,
                'payment_status' => $sub->payment_status,
                'starts_at' => $sub->starts_at?->toIso8601String(),
                'ends_at' => $sub->ends_at?->toIso8601String(),
            ] : null,
            'created_at' => $society->created_at?->toIso8601String(),
        ];
    }

    private function generateUniqueSocietyCode(string $name): string
    {
        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name) ?: 'SOC', 0, 4));
        do {
            $candidate = $prefix.random_int(1000, 9999);
        } while (Society::query()->where('code', $candidate)->exists());

        return $candidate;
    }
}

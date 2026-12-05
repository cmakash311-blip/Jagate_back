<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Services\FileStorageService;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Services\SubscriptionLimitService;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Resident;
use App\Modules\Society\Models\Tenant;
use App\Modules\Society\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SocietyProfileController extends Controller
{
    public function __construct(
        private readonly FileStorageService $fileStorage,
        private readonly SubscriptionLimitService $limitService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function show(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $society->load('latestSubscription.plan');

        return ApiResponse::success([
            'society' => [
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
                'rules_and_regulations' => $society->rules_and_regulations,
                'financial_year_start_month' => $society->financial_year_start_month,
                'default_language' => $society->default_language,
                'timezone' => $society->timezone,
                'currency' => $society->currency,
                'date_format' => $society->date_format,
                'settings' => $society->settings ?? [],
                'plan' => $society->latestSubscription?->plan ? [
                    'name' => $society->latestSubscription->plan->name,
                    'max_flats' => $society->latestSubscription->plan->max_flats,
                    'max_users' => $society->latestSubscription->plan->max_users,
                    'max_storage_mb' => $society->latestSubscription->plan->max_storage_mb,
                ] : null,
            ],
            'stats' => [
                'buildings' => Building::query()->count(),
                'flats' => Flat::query()->count(),
                'residents' => Resident::query()->where('account_status', 'active')->count(),
                'active_tenants' => Tenant::query()->where('approval_status', 'approved')->count(),
                'vehicles' => Vehicle::query()->where('is_active', true)->count(),
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:180'],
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
            'rules_and_regulations' => ['nullable', 'string', 'max:20000'],
            'financial_year_start_month' => ['sometimes', 'integer', 'between:1,12'],
            'default_language' => ['sometimes', 'string', 'max:10'],
            'settings' => ['nullable', 'array'],
            'logo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $oldValues = $society->toArray();

        if (isset($validated['contact_phone'])) {
            $validated['contact_phone'] = IndianFormats::normalizeMobile($validated['contact_phone']);
        }
        if (isset($validated['contact_email'])) {
            $validated['contact_email'] = strtolower($validated['contact_email']);
        }

        if ($request->hasFile('logo')) {
            $file = $request->file('logo');
            if (! $this->limitService->canStoreBytes($society, (int) ($file->getSize() ?? 0))) {
                return ApiResponse::error('Society storage quota exceeded.', 422, 'STORAGE_LIMIT_EXCEEDED');
            }
            try {
                $newLogoPath = $this->fileStorage->storeSocietyFile($file, $society->id, 'logo', 'public');
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 422, 'INVALID_FILE');
            }
            $this->fileStorage->deleteStoredPath($society->logo_path);
            $validated['logo_path'] = $newLogoPath;
        }
        unset($validated['logo']);

        $society->update($validated);

        $this->auditLogger->log(
            action: 'society.profile_updated',
            module: 'society_profile',
            userId: $request->user()?->id,
            societyId: $society->id,
            recordType: Society::class,
            recordId: $society->id,
            oldValues: $oldValues,
            newValues: $society->fresh()->toArray(),
            request: $request
        );

        return $this->show($request);
    }
}

<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Services\FileStorageService;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Services\SubscriptionLimitService;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\FlatHistory;
use App\Modules\Society\Models\Resident;
use App\Modules\Society\Models\SocietyDocument;
use App\Modules\Society\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TenantController extends Controller
{
    public function __construct(
        private readonly FileStorageService $fileStorage,
        private readonly SubscriptionLimitService $limitService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(5, (int) $request->integer('per_page', 20)));
        $query = Tenant::query()
            ->with(['flat.building:id,name,code', 'resident', 'ownerResident:id,name,mobile'])
            ->orderByDesc('id');

        if ($request->filled('approval_status')) {
            $query->where('approval_status', $request->input('approval_status'));
        }
        if ($request->filled('flat_id')) {
            $query->where('flat_id', $request->integer('flat_id'));
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'flat_id' => ['required', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'owner_resident_id' => ['nullable', 'integer', Rule::exists('residents', 'id')->where('society_id', $society->id)],
            'name' => ['required', 'string', 'max:150'],
            'mobile' => ['required', 'regex:'.IndianFormats::MOBILE_REGEX],
            'email' => ['nullable', 'email', 'max:180'],
            'agreement_number' => ['nullable', 'string', 'max:80'],
            'monthly_rent_rupees' => ['nullable', 'numeric', 'min:0'],
            'security_deposit_rupees' => ['nullable', 'numeric', 'min:0'],
            'lease_start_date' => ['required', 'date'],
            'lease_end_date' => ['nullable', 'date', 'after_or_equal:lease_start_date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $tenant = DB::transaction(function () use ($validated, $society): Tenant {
            $resident = Resident::create([
                'society_id' => $society->id,
                'flat_id' => $validated['flat_id'],
                'resident_type' => 'tenant',
                'name' => $validated['name'],
                'mobile' => IndianFormats::normalizeMobile($validated['mobile']),
                'email' => isset($validated['email']) ? strtolower($validated['email']) : null,
                'relationship_with_flat' => 'tenant',
                'move_in_date' => $validated['lease_start_date'],
                'verification_status' => 'pending',
                'account_status' => 'active',
                'is_primary_contact' => true,
            ]);

            return Tenant::create([
                'society_id' => $society->id,
                'flat_id' => $validated['flat_id'],
                'owner_resident_id' => $validated['owner_resident_id'] ?? null,
                'resident_id' => $resident->id,
                'agreement_number' => $validated['agreement_number'] ?? null,
                'monthly_rent_paise' => isset($validated['monthly_rent_rupees']) ? Money::toPaise((string) $validated['monthly_rent_rupees']) : 0,
                'security_deposit_paise' => isset($validated['security_deposit_rupees']) ? Money::toPaise((string) $validated['security_deposit_rupees']) : 0,
                'lease_start_date' => $validated['lease_start_date'],
                'lease_end_date' => $validated['lease_end_date'] ?? null,
                'approval_status' => 'pending',
                'police_verification_status' => 'pending',
                'notes' => $validated['notes'] ?? null,
            ]);
        });

        $this->auditLogger->log('tenant.registered', 'tenants', $request->user()?->id, $society->id, Tenant::class, $tenant->id, null, ['flat_id' => $tenant->flat_id], $request);

        return ApiResponse::created($tenant->load(['flat.building', 'resident', 'ownerResident']), 'Tenant registered for approval.');
    }

    public function approve(Request $request, Tenant $tenant): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'police_verification_status' => ['nullable', Rule::in(['pending', 'submitted', 'verified'])],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($tenant, $validated, $society, $request): void {
            $tenant->update([
                'approval_status' => $validated['decision'],
                'approved_at' => $validated['decision'] === 'approved' ? now() : null,
                'approved_by' => $request->user()?->id,
                'police_verification_status' => $validated['police_verification_status'] ?? $tenant->police_verification_status,
                'notes' => $validated['notes'] ?? $tenant->notes,
            ]);

            if ($validated['decision'] === 'approved') {
                $tenant->resident->update([
                    'verification_status' => 'verified',
                    'verified_at' => now(),
                    'verified_by' => $request->user()?->id,
                ]);
                $tenant->flat->update(['occupancy_status' => 'tenant_occupied']);

                FlatHistory::create([
                    'society_id' => $society->id,
                    'flat_id' => $tenant->flat_id,
                    'event_type' => 'tenant_moved_in',
                    'occupant_type' => 'tenant',
                    'occupant_name' => $tenant->resident->name,
                    'occupant_phone' => $tenant->resident->mobile,
                    'effective_from' => $tenant->lease_start_date,
                    'notes' => 'Tenant approved',
                    'recorded_by' => $request->user()?->id,
                    'created_at' => now(),
                ]);
            } else {
                $tenant->resident->update(['account_status' => 'inactive', 'verification_status' => 'rejected']);
            }
        });

        return ApiResponse::success($tenant->fresh(['flat.building', 'resident']), 'Tenant approval status updated.');
    }

    public function renew(Request $request, Tenant $tenant): JsonResponse
    {
        $validated = $request->validate([
            'new_lease_end_date' => ['required', 'date', 'after:today'],
            'monthly_rent_rupees' => ['nullable', 'numeric', 'min:0'],
        ]);

        $payload = ['lease_end_date' => $validated['new_lease_end_date']];
        if (isset($validated['monthly_rent_rupees'])) {
            $payload['monthly_rent_paise'] = Money::toPaise((string) $validated['monthly_rent_rupees']);
        }

        $tenant->update($payload);

        return ApiResponse::success($tenant->fresh(['flat.building', 'resident']), 'Tenant lease renewed.');
    }

    public function moveOut(Request $request, Tenant $tenant): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'move_out_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($tenant, $validated, $society, $request): void {
            $tenant->update([
                'approval_status' => 'moved_out',
                'actual_move_out_date' => $validated['move_out_date'],
                'notes' => $validated['notes'] ?? $tenant->notes,
            ]);

            $tenant->resident->update([
                'account_status' => 'moved_out',
                'move_out_date' => $validated['move_out_date'],
            ]);

            $hasOwnerOccupied = Resident::query()
                ->where('flat_id', $tenant->flat_id)
                ->whereIn('resident_type', ['owner', 'co_owner'])
                ->where('account_status', 'active')
                ->exists();

            $tenant->flat->update([
                'occupancy_status' => $hasOwnerOccupied ? 'owner_occupied' : 'vacant',
            ]);

            FlatHistory::create([
                'society_id' => $society->id,
                'flat_id' => $tenant->flat_id,
                'event_type' => 'tenant_moved_out',
                'occupant_type' => 'tenant',
                'occupant_name' => $tenant->resident->name,
                'occupant_phone' => $tenant->resident->mobile,
                'effective_from' => $tenant->lease_start_date,
                'effective_to' => $validated['move_out_date'],
                'notes' => $validated['notes'] ?? 'Tenant moved out',
                'recorded_by' => $request->user()?->id,
                'created_at' => now(),
            ]);
        });

        return ApiResponse::success($tenant->fresh(['flat.building', 'resident']), 'Tenant move-out recorded.');
    }

    public function uploadDocument(Request $request, Tenant $tenant): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'document_type' => ['required', Rule::in(['rent_agreement', 'police_verification', 'id_proof', 'other'])],
            'title' => ['required', 'string', 'max:180'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $file = $request->file('file');
        if (! $this->limitService->canStoreBytes($society, (int) ($file->getSize() ?? 0))) {
            return ApiResponse::error('Society storage quota exceeded.', 422, 'STORAGE_LIMIT_EXCEEDED');
        }

        try {
            $storedPath = $this->fileStorage->storeSocietyFile(
                $file,
                $society->id,
                'tenant-docs',
                'private',
                ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
                5242880
            );
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422, 'INVALID_FILE');
        }

        $doc = SocietyDocument::create([
            'society_id' => $society->id,
            'owner_type' => 'tenant',
            'owner_id' => $tenant->id,
            'document_type' => $validated['document_type'],
            'title' => $validated['title'],
            'file_path' => $storedPath,
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size_bytes' => (int) ($file->getSize() ?? 0),
            'uploaded_by' => $request->user()?->id,
        ]);

        return ApiResponse::created($doc, 'Tenant document uploaded securely.');
    }

    public function documents(Tenant $tenant): JsonResponse
    {
        $docs = SocietyDocument::query()
            ->where('owner_type', 'tenant')
            ->where('owner_id', $tenant->id)
            ->orderByDesc('id')
            ->get();

        return ApiResponse::success(['documents' => $docs]);
    }

    public function downloadDocument(Tenant $tenant, SocietyDocument $document): StreamedResponse
    {
        if ($document->owner_type !== 'tenant' || (int) $document->owner_id !== (int) $tenant->id) {
            abort(404);
        }

        return $this->fileStorage->streamFile($document->file_path, true);
    }
}

<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Services\SubscriptionLimitService;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\BulkImport;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\FlatHistory;
use App\Modules\Society\Models\Floor;
use App\Modules\Society\Models\Resident;
use App\Modules\Society\Models\Vehicle;
use App\Modules\Society\Models\Wing;
use App\Modules\Society\Services\SpreadsheetImportParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BulkImportController extends Controller
{
    private const ALLOWED_FLAT_TYPES = ['1RK', '1BHK', '2BHK', '3BHK', '4BHK', 'penthouse', 'studio', 'villa', 'shop', 'office', 'other'];

    private const ALLOWED_OCCUPANCY = ['vacant', 'owner_occupied', 'tenant_occupied', 'locked'];

    private const ALLOWED_OWNERSHIP = ['freehold', 'leasehold', 'co_operative'];

    private const ALLOWED_RESIDENT_TYPES = ['owner', 'co_owner', 'tenant', 'family_member'];

    private const ALLOWED_VEHICLE_TYPES = ['two_wheeler', 'car', 'ev', 'bicycle', 'commercial'];

    public function __construct(
        private readonly SpreadsheetImportParser $parser,
        private readonly SubscriptionLimitService $limitService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->integer('per_page', 15)));
        $query = BulkImport::query()
            ->with('uploader:id,name,email')
            ->orderByDesc('id');

        if ($request->filled('import_type')) {
            $query->where('import_type', $request->input('import_type'));
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function show(BulkImport $bulkImport): JsonResponse
    {
        $bulkImport->load('uploader:id,name,email');

        return ApiResponse::success(['bulk_import' => $bulkImport]);
    }

    public function template(string $type): StreamedResponse
    {
        $templates = [
            'flats' => [
                ['building_code', 'wing_code', 'floor_number', 'flat_number', 'flat_type', 'carpet_area_sqft', 'built_up_area_sqft', 'occupancy_status', 'ownership_type', 'parking_allocation', 'parking_slots_count', 'intercom_extension'],
                ['A', 'E', '1', 'A-101', '2BHK', '850', '1050', 'vacant', 'freehold', 'P1-12', '1', '101'],
            ],
            'residents' => [
                ['building_code', 'wing_code', 'flat_number', 'resident_type', 'name', 'mobile', 'email', 'move_in_date', 'verification_status'],
                ['A', 'E', 'A-101', 'owner', 'Rajesh Sharma', '9876543210', 'rajesh@example.in', '2026-01-15', 'verified'],
            ],
            'vehicles' => [
                ['building_code', 'wing_code', 'flat_number', 'vehicle_number', 'vehicle_type', 'make_model', 'color', 'parking_slot', 'resident_mobile'],
                ['A', 'E', 'A-101', 'MH12AB1234', 'car', 'Maruti Baleno', 'Silver', 'P1-12', '9876543210'],
            ],
        ];

        if (! isset($templates[$type])) {
            abort(404);
        }

        $rows = $templates[$type];

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'wb');
            if ($out !== false) {
                foreach ($rows as $row) {
                    fputcsv($out, $row);
                }
                fclose($out);
            }
        }, "jagate_{$type}_template.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'import_type' => ['required', Rule::in(['flats', 'residents', 'vehicles'])],
            'mode' => ['nullable', Rule::in(['validate_only', 'commit'])],
            'file' => ['required', 'file', 'max:5120'],
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['csv', 'xlsx'], true)) {
            return ApiResponse::error('Only .csv and .xlsx files are supported.', 422, 'UNSUPPORTED_FORMAT');
        }

        try {
            $parsed = $this->parser->parseUploadedFile($file);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422, 'INVALID_SPREADSHEET');
        }

        $importType = $validated['import_type'];
        $mode = $validated['mode'] ?? 'commit';
        $rows = $parsed['rows'];

        if ($rows === []) {
            return ApiResponse::error('Spreadsheet contains no data rows.', 422, 'EMPTY_SPREADSHEET');
        }

        $result = match ($importType) {
            'flats' => $this->processFlats($society, $rows, $mode, $request),
            'residents' => $this->processResidents($society, $rows, $mode, $request),
            'vehicles' => $this->processVehicles($society, $rows, $mode),
        };

        if ($mode === 'validate_only') {
            return ApiResponse::success([
                'mode' => 'validate_only',
                'import_type' => $importType,
                'total_rows' => $result['total_rows'],
                'valid_rows' => $result['success_rows'],
                'failed_rows' => $result['failed_rows'],
                'errors' => $result['errors'],
                'quota_blocked' => $result['quota_blocked'] ?? false,
            ], 'Validation preview complete.');
        }

        if (($result['quota_blocked'] ?? false) === true) {
            return ApiResponse::error(
                $result['quota_message'] ?? 'Subscription plan quota exceeded.',
                422,
                'PLAN_FLAT_LIMIT_EXCEEDED',
                ['file' => [$result['quota_message'] ?? 'Subscription plan limit exceeded.']]
            );
        }

        $status = 'completed';
        if ($result['success_rows'] === 0 && $result['failed_rows'] > 0) {
            $status = 'failed';
        } elseif ($result['failed_rows'] > 0) {
            $status = 'completed_with_errors';
        }

        $bulkImport = BulkImport::create([
            'society_id' => $society->id,
            'uploaded_by' => $request->user()?->id,
            'import_type' => $importType,
            'original_filename' => substr((string) $file->getClientOriginalName(), 0, 250),
            'status' => $status,
            'total_rows' => $result['total_rows'],
            'success_rows' => $result['success_rows'],
            'failed_rows' => $result['failed_rows'],
            'error_report' => $result['errors'],
        ]);

        $this->auditLogger->log(
            "bulk_import.{$importType}",
            'bulk_imports',
            $request->user()?->id,
            $society->id,
            BulkImport::class,
            $bulkImport->id,
            null,
            [
                'total_rows' => $bulkImport->total_rows,
                'success_rows' => $bulkImport->success_rows,
                'failed_rows' => $bulkImport->failed_rows,
                'status' => $bulkImport->status,
            ],
            $request
        );

        return ApiResponse::created($bulkImport, 'Bulk import processed.');
    }

    /**
     * @param  array<int, array{row_number: int, data: array<string, string>}>  $rows
     * @return array<string, mixed>
     */
    private function processFlats(Society $society, array $rows, string $mode, Request $request): array
    {
        $buildingsByCode = Building::query()->get()->keyBy(fn (Building $b) => strtoupper($b->code));
        $wings = Wing::query()->get();
        $floors = Floor::query()->get();
        $existingKeys = [];

        foreach (Flat::query()->get(['building_id', 'wing_id', 'flat_number']) as $flat) {
            $existingKeys[$this->flatKey($flat->building_id, $flat->wing_id, $flat->flat_number)] = true;
        }

        $seenInFile = [];
        $validPayloads = [];
        $errors = [];

        foreach ($rows as $row) {
            $rowNumber = $row['row_number'];
            $data = $row['data'];

            $buildingCode = strtoupper(trim($data['building_code'] ?? ''));
            $wingCode = strtoupper(trim($data['wing_code'] ?? ''));
            $flatNumber = strtoupper(trim($data['flat_number'] ?? ''));
            $flatType = trim($data['flat_type'] ?? '');

            if ($buildingCode === '' || $flatNumber === '' || $flatType === '') {
                $errors[] = ['row' => $rowNumber, 'message' => 'building_code, flat_number, and flat_type are required.'];

                continue;
            }

            /** @var Building|null $building */
            $building = $buildingsByCode->get($buildingCode);
            if ($building === null) {
                $errors[] = ['row' => $rowNumber, 'message' => "Unknown building_code '{$buildingCode}'."];

                continue;
            }

            $wingId = null;
            if ($wingCode !== '') {
                $wing = $wings->first(fn (Wing $w) => (int) $w->building_id === (int) $building->id && strtoupper($w->code) === $wingCode);
                if ($wing === null) {
                    $errors[] = ['row' => $rowNumber, 'message' => "Unknown wing_code '{$wingCode}' in building '{$buildingCode}'."];

                    continue;
                }
                $wingId = $wing->id;
            }

            $floorId = null;
            $floorRaw = trim($data['floor_number'] ?? '');
            if ($floorRaw !== '') {
                if (! is_numeric($floorRaw)) {
                    $errors[] = ['row' => $rowNumber, 'message' => "Invalid floor_number '{$floorRaw}'."];

                    continue;
                }
                $floorNumber = (int) $floorRaw;
                $floor = $floors->first(fn (Floor $f) => (int) $f->building_id === (int) $building->id && (int) $f->floor_number === $floorNumber);
                if ($floor === null) {
                    $errors[] = ['row' => $rowNumber, 'message' => "Floor {$floorNumber} does not exist in building '{$buildingCode}'."];

                    continue;
                }
                $floorId = $floor->id;
            }

            if (! in_array($flatType, self::ALLOWED_FLAT_TYPES, true)) {
                $errors[] = ['row' => $rowNumber, 'message' => "Invalid flat_type '{$flatType}'."];

                continue;
            }

            $occupancy = trim($data['occupancy_status'] ?? '') ?: 'vacant';
            if (! in_array($occupancy, self::ALLOWED_OCCUPANCY, true)) {
                $errors[] = ['row' => $rowNumber, 'message' => "Invalid occupancy_status '{$occupancy}'."];

                continue;
            }

            $ownership = trim($data['ownership_type'] ?? '') ?: 'freehold';
            if (! in_array($ownership, self::ALLOWED_OWNERSHIP, true)) {
                $errors[] = ['row' => $rowNumber, 'message' => "Invalid ownership_type '{$ownership}'."];

                continue;
            }

            $key = $this->flatKey($building->id, $wingId, $flatNumber);
            if (isset($existingKeys[$key]) || isset($seenInFile[$key])) {
                $errors[] = ['row' => $rowNumber, 'message' => "Duplicate flat '{$flatNumber}' in building '{$buildingCode}'."];

                continue;
            }
            $seenInFile[$key] = true;

            $carpet = trim($data['carpet_area_sqft'] ?? '');
            $builtUp = trim($data['built_up_area_sqft'] ?? '');
            $slots = trim($data['parking_slots_count'] ?? '');

            $validPayloads[] = [
                'society_id' => $society->id,
                'building_id' => $building->id,
                'wing_id' => $wingId,
                'floor_id' => $floorId,
                'flat_number' => $flatNumber,
                'flat_type' => $flatType,
                'carpet_area_sqft' => $carpet !== '' && is_numeric($carpet) ? (float) $carpet : null,
                'built_up_area_sqft' => $builtUp !== '' && is_numeric($builtUp) ? (float) $builtUp : null,
                'flat_status' => 'active',
                'occupancy_status' => $occupancy,
                'ownership_type' => $ownership,
                'parking_allocation' => ($data['parking_allocation'] ?? '') !== '' ? $data['parking_allocation'] : null,
                'parking_slots_count' => $slots !== '' && is_numeric($slots) ? max(0, (int) $slots) : 0,
                'intercom_extension' => ($data['intercom_extension'] ?? '') !== '' ? $data['intercom_extension'] : null,
            ];
        }

        $currentFlatCount = Flat::query()->count();
        $quotaAllowed = $this->limitService->canAddFlats($society, $currentFlatCount, count($validPayloads));
        if (! $quotaAllowed) {
            return [
                'total_rows' => count($rows),
                'success_rows' => 0,
                'failed_rows' => count($rows),
                'errors' => $errors,
                'quota_blocked' => true,
                'quota_message' => 'Importing '.count($validPayloads).' flats exceeds your subscription plan flat limit.',
            ];
        }

        if ($mode === 'commit' && $validPayloads !== []) {
            DB::transaction(function () use ($validPayloads): void {
                foreach ($validPayloads as $payload) {
                    Flat::create($payload);
                }
            });
        }

        return [
            'total_rows' => count($rows),
            'success_rows' => count($validPayloads),
            'failed_rows' => count($errors),
            'errors' => $errors,
            'quota_blocked' => false,
        ];
    }

    /**
     * @param  array<int, array{row_number: int, data: array<string, string>}>  $rows
     * @return array<string, mixed>
     */
    private function processResidents(Society $society, array $rows, string $mode, Request $request): array
    {
        $buildingsByCode = Building::query()->get()->keyBy(fn (Building $b) => strtoupper($b->code));
        $wings = Wing::query()->get();
        $flats = Flat::query()->get();
        $existingResidentKeys = [];

        foreach (Resident::query()->where('account_status', 'active')->get(['flat_id', 'mobile']) as $res) {
            $existingResidentKeys[$res->flat_id.'|'.$res->mobile] = true;
        }

        $seenInFile = [];
        $validPayloads = [];
        $errors = [];

        foreach ($rows as $row) {
            $rowNumber = $row['row_number'];
            $data = $row['data'];

            $buildingCode = strtoupper(trim($data['building_code'] ?? ''));
            $wingCode = strtoupper(trim($data['wing_code'] ?? ''));
            $flatNumber = strtoupper(trim($data['flat_number'] ?? ''));
            $residentType = strtolower(trim($data['resident_type'] ?? 'owner'));
            $name = trim($data['name'] ?? '');
            $mobileRaw = trim($data['mobile'] ?? '');

            if ($buildingCode === '' || $flatNumber === '' || $name === '' || $mobileRaw === '') {
                $errors[] = ['row' => $rowNumber, 'message' => 'building_code, flat_number, name, and mobile are required.'];

                continue;
            }

            if (! in_array($residentType, self::ALLOWED_RESIDENT_TYPES, true)) {
                $errors[] = ['row' => $rowNumber, 'message' => "Invalid resident_type '{$residentType}'."];

                continue;
            }

            $flat = $this->resolveFlat($buildingsByCode, $wings, $flats, $buildingCode, $wingCode, $flatNumber);
            if ($flat === null) {
                $errors[] = ['row' => $rowNumber, 'message' => "Flat '{$flatNumber}' in building '{$buildingCode}' was not found."];

                continue;
            }

            try {
                $normalizedMobile = IndianFormats::normalizeMobile($mobileRaw);
            } catch (\InvalidArgumentException) {
                $errors[] = ['row' => $rowNumber, 'message' => "Invalid Indian mobile number '{$mobileRaw}'."];

                continue;
            }

            $email = trim($data['email'] ?? '');
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $errors[] = ['row' => $rowNumber, 'message' => "Invalid email '{$email}'."];

                continue;
            }

            $verification = strtolower(trim($data['verification_status'] ?? 'pending'));
            if (! in_array($verification, ['pending', 'verified'], true)) {
                $verification = 'pending';
            }

            $dupKey = $flat->id.'|'.$normalizedMobile;
            if (isset($existingResidentKeys[$dupKey]) || isset($seenInFile[$dupKey])) {
                $errors[] = ['row' => $rowNumber, 'message' => "Active resident with mobile '{$normalizedMobile}' already exists for flat '{$flatNumber}'."];

                continue;
            }
            $seenInFile[$dupKey] = true;

            $moveIn = trim($data['move_in_date'] ?? '');
            $moveInDate = $moveIn !== '' && strtotime($moveIn) !== false ? date('Y-m-d', strtotime($moveIn)) : now()->toDateString();

            $validPayloads[] = [
                'flat' => $flat,
                'attributes' => [
                    'society_id' => $society->id,
                    'flat_id' => $flat->id,
                    'resident_type' => $residentType,
                    'name' => $name,
                    'mobile' => $normalizedMobile,
                    'email' => $email !== '' ? strtolower($email) : null,
                    'relationship_with_flat' => $residentType,
                    'move_in_date' => $moveInDate,
                    'verification_status' => $verification,
                    'verified_at' => $verification === 'verified' ? now() : null,
                    'verified_by' => $verification === 'verified' ? $request->user()?->id : null,
                    'account_status' => 'active',
                    'is_primary_contact' => $residentType === 'owner',
                ],
            ];
        }

        if ($mode === 'commit' && $validPayloads !== []) {
            DB::transaction(function () use ($validPayloads, $society, $request): void {
                foreach ($validPayloads as $item) {
                    /** @var Flat $flat */
                    $flat = $item['flat'];
                    $resident = Resident::create($item['attributes']);

                    if ($flat->occupancy_status === 'vacant') {
                        $flat->update([
                            'occupancy_status' => $resident->resident_type === 'tenant' ? 'tenant_occupied' : 'owner_occupied',
                        ]);
                    }

                    if (in_array($resident->resident_type, ['owner', 'co_owner'], true)) {
                        FlatHistory::create([
                            'society_id' => $society->id,
                            'flat_id' => $flat->id,
                            'event_type' => 'owner_added',
                            'occupant_type' => $resident->resident_type,
                            'occupant_name' => $resident->name,
                            'occupant_phone' => $resident->mobile,
                            'effective_from' => $resident->move_in_date,
                            'notes' => 'Imported via bulk upload',
                            'recorded_by' => $request->user()?->id,
                            'created_at' => now(),
                        ]);
                    }
                }
            });
        }

        return [
            'total_rows' => count($rows),
            'success_rows' => count($validPayloads),
            'failed_rows' => count($errors),
            'errors' => $errors,
        ];
    }

    /**
     * @param  array<int, array{row_number: int, data: array<string, string>}>  $rows
     * @return array<string, mixed>
     */
    private function processVehicles(Society $society, array $rows, string $mode): array
    {
        $buildingsByCode = Building::query()->get()->keyBy(fn (Building $b) => strtoupper($b->code));
        $wings = Wing::query()->get();
        $flats = Flat::query()->get();
        $residents = Resident::query()->where('account_status', 'active')->get();

        $existingPlates = Vehicle::query()->pluck('vehicle_number')->map(fn ($p) => strtoupper((string) $p))->flip()->all();
        $seenInFile = [];
        $validPayloads = [];
        $errors = [];

        foreach ($rows as $row) {
            $rowNumber = $row['row_number'];
            $data = $row['data'];

            $buildingCode = strtoupper(trim($data['building_code'] ?? ''));
            $wingCode = strtoupper(trim($data['wing_code'] ?? ''));
            $flatNumber = strtoupper(trim($data['flat_number'] ?? ''));
            $plate = strtoupper(preg_replace('/\s+/', '', (string) ($data['vehicle_number'] ?? '')) ?? '');
            $vehicleType = strtolower(trim($data['vehicle_type'] ?? 'car'));

            if ($buildingCode === '' || $flatNumber === '' || $plate === '') {
                $errors[] = ['row' => $rowNumber, 'message' => 'building_code, flat_number, and vehicle_number are required.'];

                continue;
            }

            if (preg_match('/^[A-Z0-9-]{4,20}$/', $plate) !== 1) {
                $errors[] = ['row' => $rowNumber, 'message' => "Invalid vehicle_number '{$plate}'."];

                continue;
            }

            if (! in_array($vehicleType, self::ALLOWED_VEHICLE_TYPES, true)) {
                $errors[] = ['row' => $rowNumber, 'message' => "Invalid vehicle_type '{$vehicleType}'."];

                continue;
            }

            $flat = $this->resolveFlat($buildingsByCode, $wings, $flats, $buildingCode, $wingCode, $flatNumber);
            if ($flat === null) {
                $errors[] = ['row' => $rowNumber, 'message' => "Flat '{$flatNumber}' in building '{$buildingCode}' was not found."];

                continue;
            }

            if (isset($existingPlates[$plate]) || isset($seenInFile[$plate])) {
                $errors[] = ['row' => $rowNumber, 'message' => "Duplicate vehicle_number '{$plate}'."];

                continue;
            }
            $seenInFile[$plate] = true;

            $residentId = null;
            $mobileRaw = trim($data['resident_mobile'] ?? '');
            if ($mobileRaw !== '') {
                try {
                    $normalized = IndianFormats::normalizeMobile($mobileRaw);
                    $res = $residents->first(fn (Resident $r) => (int) $r->flat_id === (int) $flat->id && $r->mobile === $normalized);
                    $residentId = $res?->id;
                } catch (\InvalidArgumentException) {
                    // Ignore unparseable optional resident_mobile lookup
                }
            }

            $validPayloads[] = [
                'society_id' => $society->id,
                'flat_id' => $flat->id,
                'resident_id' => $residentId,
                'vehicle_number' => $plate,
                'vehicle_type' => $vehicleType,
                'make_model' => ($data['make_model'] ?? '') !== '' ? $data['make_model'] : null,
                'color' => ($data['color'] ?? '') !== '' ? $data['color'] : null,
                'parking_slot' => ($data['parking_slot'] ?? '') !== '' ? $data['parking_slot'] : null,
                'is_active' => true,
            ];
        }

        if ($mode === 'commit' && $validPayloads !== []) {
            DB::transaction(function () use ($validPayloads): void {
                foreach ($validPayloads as $payload) {
                    Vehicle::create($payload);
                }
            });
        }

        return [
            'total_rows' => count($rows),
            'success_rows' => count($validPayloads),
            'failed_rows' => count($errors),
            'errors' => $errors,
        ];
    }

    private function flatKey(int $buildingId, ?int $wingId, string $flatNumber): string
    {
        return $buildingId.'|'.($wingId ?? 0).'|'.strtoupper($flatNumber);
    }

    private function resolveFlat($buildingsByCode, $wings, $flats, string $buildingCode, string $wingCode, string $flatNumber): ?Flat
    {
        /** @var Building|null $building */
        $building = $buildingsByCode->get($buildingCode);
        if ($building === null) {
            return null;
        }

        $wingId = null;
        if ($wingCode !== '') {
            $wing = $wings->first(fn (Wing $w) => (int) $w->building_id === (int) $building->id && strtoupper($w->code) === $wingCode);
            if ($wing === null) {
                return null;
            }
            $wingId = $wing->id;
        }

        return $flats->first(function (Flat $f) use ($building, $wingId, $flatNumber): bool {
            if ((int) $f->building_id !== (int) $building->id) {
                return false;
            }
            if ($wingId !== null && (int) $f->wing_id !== (int) $wingId) {
                return false;
            }

            return strtoupper($f->flat_number) === $flatNumber;
        });
    }
}

<?php

namespace Tests\Feature\Society;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class BulkImportTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_bulk_import_flats_residents_and_vehicles_csv_and_xlsx(): void
    {
        $fix = $this->createOperationalSocietyWithAdmin('BULK1', 'bulk@soc.in');

        $this->actingAs($fix['admin'])->postJson('/api/v1/society/buildings', [
            'name' => 'Block A',
            'code' => 'A',
            'type' => 'block',
            'total_floors' => 3,
        ])->assertCreated();

        // 1. Download template
        $this->actingAs($fix['admin'])->get('/api/v1/society/bulk-imports/template/flats')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // 2. Preview flats CSV with one valid and one bad row (does NOT insert)
        $flatsCsv = "building_code,floor_number,flat_number,flat_type,carpet_area_sqft\n"
            ."A,1,A-101,2BHK,850\n"
            ."UNKNOWN,1,X-999,2BHK,900\n";

        $previewFile = UploadedFile::fake()->createWithContent('flats.csv', $flatsCsv);
        $this->actingAs($fix['admin'])->post('/api/v1/society/bulk-imports', [
            'import_type' => 'flats',
            'mode' => 'validate_only',
            'file' => $previewFile,
        ])->assertOk()
            ->assertJsonPath('data.valid_rows', 1)
            ->assertJsonPath('data.failed_rows', 1);

        $this->assertDatabaseCount('flats', 0);

        // 3. Commit flats CSV
        $commitFile = UploadedFile::fake()->createWithContent('flats.csv', $flatsCsv);
        $this->actingAs($fix['admin'])->post('/api/v1/society/bulk-imports', [
            'import_type' => 'flats',
            'mode' => 'commit',
            'file' => $commitFile,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'completed_with_errors')
            ->assertJsonPath('data.success_rows', 1)
            ->assertJsonPath('data.failed_rows', 1);

        $this->assertDatabaseHas('flats', ['flat_number' => 'A-101']);

        // 4. Commit residents CSV
        $resCsv = "building_code,flat_number,resident_type,name,mobile,email\n"
            ."A,A-101,owner,Suresh Patil,9876543210,suresh@example.in\n"
            ."A,A-101,owner,Duplicate Phone,9876543210,dup@example.in\n";
        $resFile = UploadedFile::fake()->createWithContent('residents.csv', $resCsv);

        $this->actingAs($fix['admin'])->post('/api/v1/society/bulk-imports', [
            'import_type' => 'residents',
            'file' => $resFile,
        ])->assertCreated()
            ->assertJsonPath('data.success_rows', 1)
            ->assertJsonPath('data.failed_rows', 1);

        // 5. Commit vehicles XLSX
        $xlsxPath = tempnam(sys_get_temp_dir(), 'veh_xlsx_');
        $zip = new \ZipArchive();
        $zip->open($xlsxPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString(
            'xl/worksheets/sheet1.xml',
            '<?xml version="1.0" encoding="UTF-8"?><worksheet><sheetData>'
            .'<row r="1"><c r="A1" t="inlineStr"><is><t>building_code</t></is></c><c r="B1" t="inlineStr"><is><t>flat_number</t></is></c><c r="C1" t="inlineStr"><is><t>vehicle_number</t></is></c><c r="D1" t="inlineStr"><is><t>vehicle_type</t></is></c></row>'
            .'<row r="2"><c r="A2" t="inlineStr"><is><t>A</t></is></c><c r="B2" t="inlineStr"><is><t>A-101</t></is></c><c r="C2" t="inlineStr"><is><t>MH12XY4321</t></is></c><c r="D2" t="inlineStr"><is><t>car</t></is></c></row>'
            .'</sheetData></worksheet>'
        );
        $zip->close();

        $xlsxUpload = new UploadedFile(
            $xlsxPath,
            'vehicles.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        try {
            $this->actingAs($fix['admin'])->post('/api/v1/society/bulk-imports', [
                'import_type' => 'vehicles',
                'file' => $xlsxUpload,
            ])->assertCreated()
                ->assertJsonPath('data.status', 'completed')
                ->assertJsonPath('data.success_rows', 1);

            $this->assertDatabaseHas('vehicles', ['vehicle_number' => 'MH12XY4321']);
        } finally {
            @unlink($xlsxPath);
        }
    }
}

<?php

namespace Tests\Unit;

use App\Modules\Society\Services\SpreadsheetImportParser;
use PHPUnit\Framework\TestCase;

class SpreadsheetImportParserTest extends TestCase
{
    private function makeTempFile(string $prefix): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        $this->assertNotFalse($path);

        return $path;
    }

    public function test_parses_csv_with_utf8_bom_and_normalizes_headers(): void
    {
        $path = $this->makeTempFile('csv_test_');
        $content = "\xEF\xBB\xBFBuilding Code,Flat Number,Flat Type\nA,A-101,2BHK\n\nB,B-202,3BHK\n";
        file_put_contents($path, $content);

        try {
            $parser = new SpreadsheetImportParser();
            $parsed = $parser->parseCsv($path);

            $this->assertSame(['building_code', 'flat_number', 'flat_type'], $parsed['headers']);
            $this->assertCount(2, $parsed['rows']);
            $this->assertSame(2, $parsed['rows'][0]['row_number']);
            $this->assertSame('A-101', $parsed['rows'][0]['data']['flat_number']);
            $this->assertSame(4, $parsed['rows'][1]['row_number']);
            $this->assertSame('B-202', $parsed['rows'][1]['data']['flat_number']);
        } finally {
            @unlink($path);
        }
    }

    public function test_parses_valid_xlsx_with_shared_strings_and_column_references(): void
    {
        $path = $this->makeTempFile('xlsx_test_');
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));

        $sharedStrings = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<si><t>building_code</t></si>'
            .'<si><t>flat_number</t></si>'
            .'<si><t>flat_type</t></si>'
            .'<si><t>A</t></si>'
            .'<si><t>A-101</t></si>'
            .'<si><t>2BHK</t></si>'
            .'</sst>';

        $sheet1 = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .'<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c></row>'
            .'<row r="2"><c r="A2" t="s"><v>3</v></c><c r="B2" t="s"><v>4</v></c><c r="C2" t="s"><v>5</v></c></row>'
            .'</sheetData></worksheet>';

        $zip->addFromString('xl/sharedStrings.xml', $sharedStrings);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet1);
        $zip->close();

        try {
            $parser = new SpreadsheetImportParser();
            $parsed = $parser->parseXlsx($path);

            $this->assertSame(['building_code', 'flat_number', 'flat_type'], $parsed['headers']);
            $this->assertCount(1, $parsed['rows']);
            $this->assertSame('A', $parsed['rows'][0]['data']['building_code']);
            $this->assertSame('A-101', $parsed['rows'][0]['data']['flat_number']);
            $this->assertSame('2BHK', $parsed['rows'][0]['data']['flat_type']);
        } finally {
            @unlink($path);
        }
    }

    public function test_rejects_xlsx_with_xxe_doctype_payload(): void
    {
        $path = $this->makeTempFile('xxe_test_');
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));

        $maliciousXml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
            .'<worksheet><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>&xxe;</t></is></c></row></sheetData></worksheet>';

        $zip->addFromString('xl/worksheets/sheet1.xml', $maliciousXml);
        $zip->close();

        try {
            $parser = new SpreadsheetImportParser();
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('Disallowed XML DTD or entity declaration detected.');
            $parser->parseXlsx($path);
        } finally {
            @unlink($path);
        }
    }

    public function test_rejects_xlsx_with_zip_slip_path_traversal_entry(): void
    {
        $path = $this->makeTempFile('zipslip_test_');
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('../evil.txt', 'bad');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet><sheetData/></worksheet>');
        $zip->close();

        try {
            $parser = new SpreadsheetImportParser();
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('Disallowed archive path detected in XLSX.');
            $parser->parseXlsx($path);
        } finally {
            @unlink($path);
        }
    }
}

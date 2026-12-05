<?php

namespace App\Modules\Society\Services;

use Illuminate\Http\UploadedFile;

class SpreadsheetImportParser
{
    private const MAX_BYTES = 5242880; // 5 MB

    private const MAX_UNCOMPRESSED_XML_BYTES = 10485760; // 10 MB

    private const MAX_ZIP_ENTRIES = 100;

    private const MAX_ROWS = 5000;

    /**
     * Parse an uploaded CSV or XLSX file into normalized associative rows.
     *
     * @return array{headers: array<int, string>, rows: array<int, array{row_number: int, data: array<string, string>}>}
     */
    public function parseUploadedFile(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw new \InvalidArgumentException('Uploaded file is invalid.');
        }

        if (($file->getSize() ?? 0) <= 0 || $file->getSize() > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Spreadsheet exceeds the 5 MB limit or is empty.');
        }

        $ext = strtolower($file->getClientOriginalExtension());
        $realPath = $file->getRealPath();
        if ($realPath === false) {
            throw new \InvalidArgumentException('Unable to read uploaded file.');
        }

        return match ($ext) {
            'csv' => $this->parseCsv($realPath),
            'xlsx' => $this->parseXlsx($realPath),
            default => throw new \InvalidArgumentException('Only .csv and .xlsx files are supported.'),
        };
    }

    /**
     * @return array{headers: array<int, string>, rows: array<int, array{row_number: int, data: array<string, string>}>}
     */
    public function parseCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new \InvalidArgumentException('Cannot open CSV file.');
        }

        try {
            $rawHeader = fgetcsv($handle);
            if ($rawHeader === false || $rawHeader === []) {
                throw new \InvalidArgumentException('CSV file is missing a header row.');
            }

            $headers = $this->normalizeHeaders($rawHeader);
            $rows = [];
            $rowNumber = 1;

            while (($values = fgetcsv($handle)) !== false) {
                $rowNumber++;
                if ($rowNumber > self::MAX_ROWS + 1) {
                    throw new \InvalidArgumentException('CSV exceeds maximum limit of '.self::MAX_ROWS.' rows.');
                }

                if ($this->isEmptyRow($values)) {
                    continue;
                }

                $rows[] = [
                    'row_number' => $rowNumber,
                    'data' => $this->mapRowToHeaders($headers, $values),
                ];
            }

            return ['headers' => $headers, 'rows' => $rows];
        } finally {
            fclose($handle);
        }
    }

    /**
     * Parse XLSX using ZipArchive + XMLReader with strict XXE/DTD and Zip-Slip guards.
     *
     * @return array{headers: array<int, string>, rows: array<int, array{row_number: int, data: array<string, string>}>}
     */
    public function parseXlsx(string $path): array
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('ZipArchive PHP extension is required to parse .xlsx files.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \InvalidArgumentException('Invalid or corrupted XLSX archive.');
        }

        try {
            if ($zip->numFiles > self::MAX_ZIP_ENTRIES) {
                throw new \InvalidArgumentException('XLSX archive contains too many entries.');
            }

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! is_array($stat)) {
                    continue;
                }
                $entryName = (string) $stat['name'];
                if (str_contains($entryName, '..') || str_contains($entryName, '\\') || str_starts_with($entryName, '/')) {
                    throw new \InvalidArgumentException('Disallowed archive path detected in XLSX.');
                }
                if ((int) ($stat['size'] ?? 0) > self::MAX_UNCOMPRESSED_XML_BYTES) {
                    throw new \InvalidArgumentException('XLSX entry exceeds maximum uncompressed size limit.');
                }
            }

            $sharedStrings = [];
            $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($sharedXml !== false) {
                $this->assertSafeXml($sharedXml);
                $sharedStrings = $this->extractSharedStrings($sharedXml);
            }

            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            if ($sheetXml === false) {
                throw new \InvalidArgumentException('XLSX is missing xl/worksheets/sheet1.xml.');
            }

            $this->assertSafeXml($sheetXml);
            $rawRows = $this->extractSheetRows($sheetXml, $sharedStrings);

            if ($rawRows === []) {
                throw new \InvalidArgumentException('XLSX worksheet is empty.');
            }

            $headerRow = array_shift($rawRows);
            $headers = $this->normalizeHeaders($headerRow);
            $rows = [];
            $rowNumber = 1;

            foreach ($rawRows as $values) {
                $rowNumber++;
                if ($rowNumber > self::MAX_ROWS + 1) {
                    throw new \InvalidArgumentException('XLSX exceeds maximum limit of '.self::MAX_ROWS.' rows.');
                }
                if ($this->isEmptyRow($values)) {
                    continue;
                }
                $rows[] = [
                    'row_number' => $rowNumber,
                    'data' => $this->mapRowToHeaders($headers, $values),
                ];
            }

            return ['headers' => $headers, 'rows' => $rows];
        } finally {
            $zip->close();
        }
    }

    private function assertSafeXml(string $xml): void
    {
        if (strlen($xml) > self::MAX_UNCOMPRESSED_XML_BYTES) {
            throw new \InvalidArgumentException('XML payload exceeds size limit.');
        }

        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw new \InvalidArgumentException('Disallowed XML DTD or entity declaration detected.');
        }
    }

    /**
     * @return array<int, string>
     */
    private function extractSharedStrings(string $xml): array
    {
        $reader = new \XMLReader();
        $reader->XML($xml, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        $strings = [];
        $inSi = false;
        $inT = false;
        $current = '';

        while ($reader->read()) {
            if ($reader->nodeType === \XMLReader::ELEMENT) {
                if ($reader->localName === 'si') {
                    $inSi = true;
                    $current = '';
                } elseif ($inSi && $reader->localName === 't') {
                    $inT = true;
                }
            } elseif ($reader->nodeType === \XMLReader::TEXT || $reader->nodeType === \XMLReader::CDATA) {
                if ($inSi && $inT) {
                    $current .= $reader->value;
                }
            } elseif ($reader->nodeType === \XMLReader::END_ELEMENT) {
                if ($reader->localName === 't') {
                    $inT = false;
                } elseif ($reader->localName === 'si') {
                    $strings[] = $current;
                    $inSi = false;
                }
            }
        }

        $reader->close();

        return $strings;
    }

    /**
     * @param  array<int, string>  $sharedStrings
     * @return array<int, array<int, string>>
     */
    private function extractSheetRows(string $xml, array $sharedStrings): array
    {
        $reader = new \XMLReader();
        $reader->XML($xml, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        $rows = [];
        $currentRow = [];
        $inRow = false;
        $inCell = false;
        $cellType = '';
        $cellColIndex = null;
        $cellValue = '';
        $inValue = false;
        $inInlineText = false;

        while ($reader->read()) {
            if ($reader->nodeType === \XMLReader::ELEMENT) {
                if ($reader->localName === 'row') {
                    $inRow = true;
                    $currentRow = [];
                } elseif ($inRow && $reader->localName === 'c') {
                    $inCell = true;
                    $cellType = (string) ($reader->getAttribute('t') ?? 'n');
                    $ref = (string) ($reader->getAttribute('r') ?? '');
                    $cellColIndex = $ref !== '' ? $this->columnRefToIndex($ref) : count($currentRow);
                    $cellValue = '';
                } elseif ($inCell && $reader->localName === 'v') {
                    $inValue = true;
                } elseif ($inCell && $reader->localName === 't') {
                    $inInlineText = true;
                }
            } elseif ($reader->nodeType === \XMLReader::TEXT || $reader->nodeType === \XMLReader::CDATA) {
                if ($inCell && ($inValue || $inInlineText)) {
                    $cellValue .= $reader->value;
                }
            } elseif ($reader->nodeType === \XMLReader::END_ELEMENT) {
                if ($reader->localName === 'v') {
                    $inValue = false;
                } elseif ($reader->localName === 't') {
                    $inInlineText = false;
                } elseif ($reader->localName === 'c' && $inCell) {
                    $resolved = $cellValue;
                    if ($cellType === 's' && is_numeric($cellValue)) {
                        $idx = (int) $cellValue;
                        $resolved = $sharedStrings[$idx] ?? '';
                    }
                    if ($cellColIndex !== null) {
                        $currentRow[$cellColIndex] = $resolved;
                    }
                    $inCell = false;
                } elseif ($reader->localName === 'row' && $inRow) {
                    if ($currentRow !== []) {
                        $maxIdx = max(array_keys($currentRow));
                        $dense = [];
                        for ($c = 0; $c <= $maxIdx; $c++) {
                            $dense[] = (string) ($currentRow[$c] ?? '');
                        }
                        $rows[] = $dense;
                    }
                    $inRow = false;
                }
            }
        }

        $reader->close();

        return $rows;
    }

    private function columnRefToIndex(string $cellRef): int
    {
        if (preg_match('/^([A-Z]+)/i', $cellRef, $matches) !== 1) {
            return 0;
        }

        $letters = strtoupper($matches[1]);
        $index = 0;
        $length = strlen($letters);

        for ($i = 0; $i < $length; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }

        return $index - 1;
    }

    /**
     * @param  array<int, string|null>  $rawHeaders
     * @return array<int, string>
     */
    private function normalizeHeaders(array $rawHeaders): array
    {
        $headers = [];
        foreach ($rawHeaders as $idx => $header) {
            $clean = (string) $header;
            if ($idx === 0) {
                $clean = preg_replace('/^\xEF\xBB\xBF/', '', $clean) ?? $clean;
            }
            $clean = strtolower(trim($clean));
            $clean = preg_replace('/[\s\-]+/', '_', $clean) ?? $clean;
            $headers[] = $clean;
        }

        return $headers;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, string|null>  $values
     * @return array<string, string>
     */
    private function mapRowToHeaders(array $headers, array $values): array
    {
        $mapped = [];
        foreach ($headers as $idx => $header) {
            if ($header === '') {
                continue;
            }
            $mapped[$header] = trim((string) ($values[$idx] ?? ''));
        }

        return $mapped;
    }

    /**
     * @param  array<int, string|null>  $values
     */
    private function isEmptyRow(array $values): bool
    {
        foreach ($values as $v) {
            if (trim((string) $v) !== '') {
                return false;
            }
        }

        return true;
    }
}

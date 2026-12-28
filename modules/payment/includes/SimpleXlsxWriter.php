<?php

/** Temporary-file-backed XLSX writer with bounded PHP memory usage. */
final class SimpleXlsxWriter
{
    public const MAX_WORKSHEET_ROWS = 1048576;

    /**
     * Neutralize spreadsheet formula-injection prefixes (=, +, -, @, TAB, CR)
     * on non-numeric string cells by prepending a single quote.
     */
    public static function sanitizeCellText(string $value): string
    {
        if ($value === '') {
            return $value;
        }
        if (preg_match('/\A-\d+(?:\.\d+)?\z/', $value) === 1) {
            return $value;
        }
        if (preg_match('/\A[=+\-@\t\r]/', $value) === 1) {
            return "'" . $value;
        }
        return $value;
    }

    private static function xml(string $value): string
    {
        $value = preg_replace('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F]/', '', $value) ?? '';
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function writeAll($handle, string $content): void
    {
        $length = strlen($content);
        $written = 0;
        while ($written < $length) {
            $count = fwrite($handle, substr($content, $written));
            if ($count === false || $count === 0) throw new RuntimeException('Unable to write the Excel worksheet temporary file.');
            $written += $count;
        }
    }

    private static function columnName(int $index): string
    {
        $name = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) $name = chr(65 + (($n - 1) % 26)) . $name;
        return $name;
    }

    private static function normalizeSheetName(string $name): string
    {
        $name = preg_replace('/[\\\\\/?*\[\]:]/u', ' ', trim($name)) ?: 'Export';
        return function_exists('mb_substr') ? mb_substr($name, 0, 31, 'UTF-8') : substr($name, 0, 31);
    }

    /** @param iterable<array<int|string|float|null>> $rows @param null|callable():void $afterRows Called after worksheet rows are safely flushed. */
    public static function createWorkbook(iterable $rows, string $sheetName = 'Payment Ledger', ?callable $afterRows = null): string
    {
        if (!class_exists('ZipArchive')) throw new RuntimeException('The PHP ZipArchive extension is required for Excel export.');
        $archivePath = @tempnam(sys_get_temp_dir(), 'sms2_xlsx_');
        $sheetPath = @tempnam(sys_get_temp_dir(), 'sms2_sheet_');
        if ($archivePath === false || $sheetPath === false) {
            if (is_string($archivePath) && file_exists($archivePath)) @unlink($archivePath);
            if (is_string($sheetPath) && file_exists($sheetPath)) @unlink($sheetPath);
            throw new RuntimeException('Unable to create temporary Excel files.');
        }
        register_shutdown_function(static function () use ($archivePath, $sheetPath): void {
            foreach ([$archivePath, $sheetPath] as $temporaryPath) {
                if (file_exists($temporaryPath)) @unlink($temporaryPath);
            }
        });
        $zip = null;
        $zipOpen = false;
        try {
            $sheet = @fopen($sheetPath, 'wb');
            if ($sheet === false) throw new RuntimeException('Unable to open the Excel worksheet temporary file.');
            try {
                self::writeAll($sheet, '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>');
                $rowNumber = 0;
                foreach ($rows as $row) {
                    if ($rowNumber >= self::MAX_WORKSHEET_ROWS) throw new RuntimeException('The export exceeds the XLSX worksheet row limit.');
                    $rowNumber++;
                    $cells = '';
                    foreach (array_values($row) as $column => $value) {
                        $text = is_string($value) ? self::sanitizeCellText($value) : (string) $value;
                        $cells .= '<c r="' . self::columnName($column) . $rowNumber . '" t="inlineStr"><is><t xml:space="preserve">' . self::xml($text) . '</t></is></c>';
                    }
                    self::writeAll($sheet, '<row r="' . $rowNumber . '">' . $cells . '</row>');
                }
                self::writeAll($sheet, '</sheetData></worksheet>');
                if (!fflush($sheet)) throw new RuntimeException('Unable to flush the Excel worksheet temporary file.');
            } finally {
                fclose($sheet);
            }
            if ($afterRows !== null) $afterRows();

            $zip = new ZipArchive();
            if ($zip->open($archivePath, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Unable to create the Excel file.');
            $zipOpen = true;
            $entries = [
                '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
                '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
                'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . self::xml(self::normalizeSheetName($sheetName)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
                'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            ];
            foreach ($entries as $name => $contents) {
                if ($zip->addFromString($name, $contents) !== true) throw new RuntimeException('Unable to write an Excel package entry.');
            }
            if ($zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml') !== true) throw new RuntimeException('Unable to attach the Excel worksheet.');
            if ($zip->close() !== true) throw new RuntimeException('Unable to finalize the Excel file.');
            $zipOpen = false;
            clearstatcache(true, $archivePath);
            $size = @filesize($archivePath);
            if (!is_file($archivePath) || $size === false || $size <= 0) throw new RuntimeException('The Excel file is invalid.');
            if (!@unlink($sheetPath)) error_log('XLSX export: worksheet temporary file cleanup failed.');
            return $archivePath;
        } catch (Throwable $e) {
            if ($zipOpen && $zip instanceof ZipArchive) {
                try { @$zip->close(); } catch (Throwable $ignored) {}
            }
            foreach ([$archivePath, $sheetPath] as $path) {
                clearstatcache(true, $path);
                if (file_exists($path) && !@unlink($path)) error_log('XLSX export: temporary file cleanup failed.');
            }
            throw $e;
        }
    }

    /** @param iterable<array<int|string|float|null>> $rows @param null|callable():void $beforeSend Called before headers. @param null|callable():void $afterRows Called before ZIP packaging. */
    public static function download(string $filename, iterable $rows, string $sheetName = 'Payment Ledger', ?callable $beforeSend = null, ?callable $afterRows = null): void
    {
        $path = self::createWorkbook($rows, $sheetName, $afterRows);
        try {
            $size = @filesize($path);
            if ($size === false || $size <= 0) throw new RuntimeException('The Excel file is invalid.');
            if ($beforeSend !== null) $beforeSend();
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"');
            header('Content-Length: ' . $size);
            header('Cache-Control: no-store');
            if (@readfile($path) === false) error_log('XLSX export: DOWNLOAD TRANSPORT FAILURE');
        } finally {
            clearstatcache(true, $path);
            if (file_exists($path) && !@unlink($path)) error_log('XLSX export: temporary file cleanup failed.');
        }
        exit;
    }
}

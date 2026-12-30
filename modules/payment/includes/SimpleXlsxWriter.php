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

    /**
     * Build a styled, multi-sheet, print-ready XLSX report workbook (real numeric money cells,
     * auto-fitted column widths, navy institutional headers, merged banners, freeze panes,
     * auto-filters, and strict formula-injection neutralization).
     *
     * @param list<array{
     *   name: string,
     *   rows: iterable<array<string,mixed>|list<mixed>>,
     *   freeze_row?: int,
     *   auto_filter?: string,
     *   col_widths?: list<int|float>,
     *   landscape?: bool
     * }> $sheets
     * @param null|callable():void $afterRows Called right after all sheet row iterators finish.
     */
    public static function createFormattedWorkbook(array $sheets, ?callable $afterRows = null): string
    {
        if ($sheets === []) {
            throw new InvalidArgumentException('At least one worksheet is required.');
        }

        $archivePath = @tempnam(sys_get_temp_dir(), 'sms2_xlsx_fmt_');
        if ($archivePath === false) {
            throw new RuntimeException('Unable to create temporary Excel archive file.');
        }
        $tempFiles = [$archivePath];
        register_shutdown_function(static function () use (&$tempFiles): void {
            foreach ($tempFiles as $tp) {
                if (is_string($tp) && file_exists($tp)) {
                    @unlink($tp);
                }
            }
        });

        $zip = null;
        $zipOpen = false;
        $builtSheets = [];
        try {
            $usedNames = [];
            foreach (array_values($sheets) as $idx => $spec) {
                $sheetNo = $idx + 1;
                $rawName = self::normalizeSheetName((string) ($spec['name'] ?? ('Sheet ' . $sheetNo)));
                $sheetName = $rawName;
                $suffix = 2;
                while (isset($usedNames[strtolower($sheetName)])) {
                    $trimLen = 31 - strlen(' ' . $suffix);
                    $base = function_exists('mb_substr') ? mb_substr($rawName, 0, $trimLen, 'UTF-8') : substr($rawName, 0, $trimLen);
                    $sheetName = $base . ' ' . $suffix;
                    $suffix++;
                }
                $usedNames[strtolower($sheetName)] = true;

                $bodyTmp = @tempnam(sys_get_temp_dir(), 'sms2_shb_');
                $finalTmp = @tempnam(sys_get_temp_dir(), 'sms2_shf_');
                if ($bodyTmp === false || $finalTmp === false) {
                    throw new RuntimeException('Unable to create temporary Excel worksheet files.');
                }
                $tempFiles[] = $bodyTmp;
                $tempFiles[] = $finalTmp;

                $colWidths = [];
                foreach ((array) ($spec['col_widths'] ?? []) as $ci => $cw) {
                    $colWidths[(int) $ci] = max(8, min(55, (int) $cw));
                }
                $merges = [];
                $maxColCount = max(1, count($colWidths));
                $rowNumber = 0;
                $dataRowIndex = 0;

                $bh = @fopen($bodyTmp, 'wb');
                if ($bh === false) {
                    throw new RuntimeException('Unable to open temporary Excel sheet body.');
                }
                try {
                    foreach ($spec['rows'] as $rowSpec) {
                        if ($rowNumber >= self::MAX_WORKSHEET_ROWS) {
                            throw new RuntimeException('The export exceeds the XLSX worksheet row limit.');
                        }
                        $rowNumber++;

                        if (is_array($rowSpec) && array_key_exists('type', $rowSpec)) {
                            $type = (string) $rowSpec['type'];
                            $cells = array_values((array) ($rowSpec['cells'] ?? []));
                            $formats = (array) ($rowSpec['formats'] ?? []);
                            $mergeSpan = (int) ($rowSpec['merge'] ?? 0);
                            $rowHeight = isset($rowSpec['height']) ? (int) $rowSpec['height'] : null;
                        } else {
                            $type = 'data';
                            $cells = array_values((array) $rowSpec);
                            $formats = [];
                            $mergeSpan = 0;
                            $rowHeight = null;
                        }

                        if ($type === 'blank' || $cells === []) {
                            self::writeAll($bh, '<row r="' . $rowNumber . '" ht="10" customHeight="1"/>');
                            continue;
                        }

                        $cellCount = max(count($cells), $mergeSpan);
                        if ($cellCount > $maxColCount) {
                            $maxColCount = $cellCount;
                        }

                        if ($rowHeight === null) {
                            $rowHeight = match ($type) {
                                'title' => 28,
                                'subtitle' => 20,
                                'section' => 22,
                                'header' => 24,
                                'total' => 22,
                                default => 19,
                            };
                        }

                        $isZebra = false;
                        if ($type === 'data') {
                            $isZebra = ($dataRowIndex % 2) === 1;
                            $dataRowIndex++;
                        }

                        $cellsXml = '';
                        $emitCount = $mergeSpan > count($cells) ? $mergeSpan : count($cells);
                        for ($ci = 0; $ci < $emitCount; $ci++) {
                            $val = $cells[$ci] ?? '';
                            $fmt = (string) ($formats[$ci] ?? '');
                            $ref = self::columnName($ci) . $rowNumber;

                            if ($mergeSpan <= 1) {
                                $len = function_exists('mb_strlen') ? mb_strlen((string) $val, 'UTF-8') : strlen((string) $val);
                                $est = min(48, max(10, $len + ($fmt === 'money' ? 5 : 4)));
                                if (!isset($colWidths[$ci]) || $est > $colWidths[$ci]) {
                                    $colWidths[$ci] = $est;
                                }
                            }

                            $styleId = self::resolveFormattedStyle($type, $fmt, $ci, $isZebra, (string) $val);
                            $valStr = is_string($val) ? trim($val) : (string) $val;
                            $isNumeric = ($fmt === 'money' || $fmt === 'int')
                                && $valStr !== ''
                                && preg_match('/\A-?\d+(?:\.\d{1,2})?\z/', $valStr) === 1;

                            if ($isNumeric) {
                                $cellsXml .= '<c r="' . $ref . '" s="' . $styleId . '" t="n"><v>' . $valStr . '</v></c>';
                            } else {
                                $safeText = is_string($val) ? self::sanitizeCellText($val) : (string) $val;
                                $cellsXml .= '<c r="' . $ref . '" s="' . $styleId . '" t="inlineStr"><is><t xml:space="preserve">' . self::xml($safeText) . '</t></is></c>';
                            }
                        }

                        if ($mergeSpan > 1) {
                            $merges[] = 'A' . $rowNumber . ':' . self::columnName($mergeSpan - 1) . $rowNumber;
                        }

                        self::writeAll($bh, '<row r="' . $rowNumber . '" ht="' . $rowHeight . '" customHeight="1">' . $cellsXml . '</row>');
                    }
                    if (!fflush($bh)) {
                        throw new RuntimeException('Unable to flush Excel worksheet body.');
                    }
                } finally {
                    fclose($bh);
                }

                // Assemble final worksheet XML with views, cols, sheetData, autoFilter, mergeCells, pageSetup
                $fh = @fopen($finalTmp, 'wb');
                if ($fh === false) {
                    throw new RuntimeException('Unable to open final Excel worksheet file.');
                }
                try {
                    self::writeAll($fh, '<?xml version="1.0" encoding="UTF-8"?>');
                    self::writeAll($fh, '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">');
                    self::writeAll($fh, '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>');

                    $freezeRow = (int) ($spec['freeze_row'] ?? 0);
                    if ($freezeRow > 0) {
                        $topLeft = 'A' . ($freezeRow + 1);
                        self::writeAll($fh, '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . $freezeRow . '" topLeftCell="' . $topLeft . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>');
                    } else {
                        self::writeAll($fh, '<sheetViews><sheetView workbookViewId="0"/></sheetViews>');
                    }

                    self::writeAll($fh, '<cols>');
                    for ($c = 0; $c < $maxColCount; $c++) {
                        $w = $colWidths[$c] ?? 14;
                        $colIdx = $c + 1;
                        self::writeAll($fh, '<col min="' . $colIdx . '" max="' . $colIdx . '" width="' . $w . '" customWidth="1"/>');
                    }
                    self::writeAll($fh, '</cols><sheetData>');

                    $rb = @fopen($bodyTmp, 'rb');
                    if ($rb === false) {
                        throw new RuntimeException('Unable to read Excel worksheet body.');
                    }
                    try {
                        while (!feof($rb)) {
                            $chunk = fread($rb, 65536);
                            if ($chunk === false) {
                                throw new RuntimeException('Unable to stream Excel worksheet body.');
                            }
                            if ($chunk !== '') {
                                self::writeAll($fh, $chunk);
                            }
                        }
                    } finally {
                        fclose($rb);
                    }

                    self::writeAll($fh, '</sheetData>');
                    $autoFilter = trim((string) ($spec['auto_filter'] ?? ''));
                    if ($autoFilter !== '' && $rowNumber > 1) {
                        self::writeAll($fh, '<autoFilter ref="' . self::xml($autoFilter) . '"/>');
                    }
                    if ($merges !== []) {
                        self::writeAll($fh, '<mergeCells count="' . count($merges) . '">');
                        foreach ($merges as $ref) {
                            self::writeAll($fh, '<mergeCell ref="' . $ref . '"/>');
                        }
                        self::writeAll($fh, '</mergeCells>');
                    }
                    $orientation = ($spec['landscape'] ?? true) ? 'landscape' : 'portrait';
                    self::writeAll($fh, '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.25" footer="0.25"/>');
                    self::writeAll($fh, '<pageSetup paperSize="9" orientation="' . $orientation . '" fitToWidth="1" fitToHeight="0"/>');
                    self::writeAll($fh, '</worksheet>');
                    if (!fflush($fh)) {
                        throw new RuntimeException('Unable to flush final Excel worksheet.');
                    }
                } finally {
                    fclose($fh);
                }

                @unlink($bodyTmp);
                $builtSheets[] = ['no' => $sheetNo, 'name' => $sheetName, 'path' => $finalTmp];
            }

            if ($afterRows !== null) {
                $afterRows();
            }

            $ctOverrides = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
            $wbSheets = '';
            $wbRels = '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
            foreach ($builtSheets as $bs) {
                $n = $bs['no'];
                $ctOverrides .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
                $wbSheets .= '<sheet name="' . self::xml($bs['name']) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
                $wbRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            }

            $entries = [
                '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>' . $ctOverrides . '</Types>',
                '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
                'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $wbSheets . '</sheets></workbook>',
                'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels . '</Relationships>',
                'xl/styles.xml' => self::stylesXml(),
            ];

            if (class_exists('ZipArchive')) {
                $zip = new ZipArchive();
                if ($zip->open($archivePath, ZipArchive::OVERWRITE) !== true) {
                    throw new RuntimeException('Unable to create the formatted Excel archive.');
                }
                $zipOpen = true;
                foreach ($entries as $name => $contents) {
                    if ($zip->addFromString($name, $contents) !== true) {
                        throw new RuntimeException('Unable to write Excel package entry: ' . $name);
                    }
                }
                foreach ($builtSheets as $bs) {
                    if ($zip->addFile($bs['path'], 'xl/worksheets/sheet' . $bs['no'] . '.xml') !== true) {
                        throw new RuntimeException('Unable to attach Excel worksheet ' . $bs['no']);
                    }
                }
                if ($zip->close() !== true) {
                    throw new RuntimeException('Unable to finalize formatted Excel file.');
                }
                $zipOpen = false;
            } else {
                self::writePurePhpZip($archivePath, $entries, $builtSheets);
            }

            foreach ($builtSheets as $bs) {
                @unlink($bs['path']);
            }
            clearstatcache(true, $archivePath);
            $size = @filesize($archivePath);
            if (!is_file($archivePath) || $size === false || $size <= 0) {
                throw new RuntimeException('The generated Excel report is invalid.');
            }
            return $archivePath;
        } catch (Throwable $e) {
            if ($zipOpen && $zip instanceof ZipArchive) {
                try { @$zip->close(); } catch (Throwable $ignored) {}
            }
            foreach ($tempFiles as $tp) {
                if (is_string($tp) && file_exists($tp)) {
                    @unlink($tp);
                }
            }
            throw $e;
        }
    }

    /**
     * @param list<array<string,mixed>> $sheets
     * @param null|callable():void $beforeSend
     * @param null|callable():void $afterRows
     */
    public static function downloadFormattedReport(string $filename, array $sheets, ?callable $beforeSend = null, ?callable $afterRows = null): void
    {
        $path = self::createFormattedWorkbook($sheets, $afterRows);
        try {
            $size = @filesize($path);
            if ($size === false || $size <= 0) {
                throw new RuntimeException('The formatted Excel file is invalid.');
            }
            if ($beforeSend !== null) {
                $beforeSend();
            }
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"');
            header('Content-Length: ' . $size);
            header('Cache-Control: no-store');
            if (@readfile($path) === false) {
                error_log('XLSX formatted export: DOWNLOAD TRANSPORT FAILURE');
            }
        } finally {
            clearstatcache(true, $path);
            if (file_exists($path) && !@unlink($path)) {
                error_log('XLSX formatted export: temporary file cleanup failed.');
            }
        }
        exit;
    }

    private static function resolveFormattedStyle(string $type, string $fmt, int $colIndex, bool $isZebra, string $val): int
    {
        if ($type === 'title') return 1;
        if ($type === 'subtitle') return 2;
        if ($type === 'section') return 3;
        if ($type === 'meta') {
            if ($fmt === 'money') return 10;
            if ($fmt === 'int') return 12;
            return ($colIndex % 2 === 0) ? 4 : 5;
        }
        if ($type === 'header') {
            return ($fmt === 'right' || $fmt === 'money' || $fmt === 'int') ? 7 : 6;
        }
        if ($type === 'total') {
            if ($fmt === 'money') return 15;
            if ($fmt === 'int') return 16;
            return 14;
        }
        // Data row
        if ($fmt === 'money') return $isZebra ? 11 : 10;
        if ($fmt === 'int') return $isZebra ? 13 : 12;
        if ($fmt === 'status') {
            $u = strtoupper(trim($val));
            if (str_contains($u, 'VERIFIED') && !str_contains($u, 'NOT ') && !str_contains($u, 'TEST')) return 17;
            if ($u === 'COMPLETED' || $u === 'MATCH' || $u === 'BALANCED') return 17;
            if (str_contains($u, 'PENDING') || str_contains($u, 'PARTIAL') || str_contains($u, 'SUBMITTED')) return 18;
            if (str_contains($u, 'MISMATCH') || str_contains($u, 'VOID') || str_contains($u, 'REJECT') || str_contains($u, 'FAIL') || str_contains($u, 'ESCALAT') || str_contains($u, 'NOT OFFICIAL')) return 19;
        }
        return $isZebra ? 9 : 8;
    }

    private static function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2">'
            . '<numFmt numFmtId="164" formatCode="#,##0.00"/>'
            . '<numFmt numFmtId="165" formatCode="#,##0"/>'
            . '</numFmts>'
            . '<fonts count="9">'
            . '<font><sz val="10"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'                             // 0 normal
            . '<font><b/><sz val="14"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'                         // 1 title white
            . '<font><i/><sz val="10"/><color rgb="FF1E3A8A"/><name val="Calibri"/></font>'                         // 2 subtitle italic navy
            . '<font><b/><sz val="11"/><color rgb="FF1E3A8A"/><name val="Calibri"/></font>'                         // 3 section navy
            . '<font><b/><sz val="10"/><color rgb="FF334155"/><name val="Calibri"/></font>'                         // 4 meta label
            . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'                         // 5 table header white
            . '<font><b/><sz val="10"/><color rgb="FF166534"/><name val="Calibri"/></font>'                         // 6 status green
            . '<font><b/><sz val="10"/><color rgb="FF92400E"/><name val="Calibri"/></font>'                         // 7 status amber
            . '<font><b/><sz val="10"/><color rgb="FF991B1B"/><name val="Calibri"/></font>'                         // 8 status red
            . '</fonts>'
            . '<fills count="10">'
            . '<fill><patternFill patternType="none"/></fill>'                                                      // 0
            . '<fill><patternFill patternType="gray125"/></fill>'                                                   // 1
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1E3A8A"/></patternFill></fill>'               // 2 navy
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFEFF6FF"/></patternFill></fill>'               // 3 soft blue
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDBEAFE"/></patternFill></fill>'               // 4 section blue
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/></patternFill></fill>'               // 5 meta slate
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/></patternFill></fill>'               // 6 zebra
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDCFCE7"/></patternFill></fill>'               // 7 status green
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFEF3C7"/></patternFill></fill>'               // 8 status amber
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFEE2E2"/></patternFill></fill>'               // 9 status red
            . '</fills>'
            . '<borders count="4">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'                                          // 0 none
            . '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom><diagonal/></border>' // 1 grid
            . '<border><left/><right/><top/><bottom style="medium"><color rgb="FF1E3A8A"/></bottom><diagonal/></border>' // 2 section underline
            . '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FF1E3A8A"/></top><bottom style="double"><color rgb="FF1E3A8A"/></bottom><diagonal/></border>' // 3 total double bottom
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="20">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                                                                   // 0 plain
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>' // 1 title
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>' // 2 subtitle
            . '<xf numFmtId="0" fontId="3" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>' // 3 section
            . '<xf numFmtId="0" fontId="4" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>' // 4 meta label
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'             // 5 meta value
            . '<xf numFmtId="0" fontId="5" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'  // 6 header left
            . '<xf numFmtId="0" fontId="5" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf>' // 7 header right
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'             // 8 data text
            . '<xf numFmtId="0" fontId="0" fillId="6" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>' // 9 data text zebra
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 10 money
            . '<xf numFmtId="164" fontId="0" fillId="6" borderId="1" xfId="0" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 11 money zebra
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 12 int
            . '<xf numFmtId="165" fontId="0" fillId="6" borderId="1" xfId="0" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 13 int zebra
            . '<xf numFmtId="0" fontId="3" fillId="3" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>' // 14 total label
            . '<xf numFmtId="164" fontId="3" fillId="3" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 15 total money
            . '<xf numFmtId="165" fontId="3" fillId="3" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 16 total int
            . '<xf numFmtId="0" fontId="6" fillId="7" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 17 status green
            . '<xf numFmtId="0" fontId="7" fillId="8" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 18 status amber
            . '<xf numFmtId="0" fontId="8" fillId="9" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 19 status red
            . '</cellXfs>'
            . '</styleSheet>';
    }

    /**
     * Pure-PHP PKZIP (ZIP 2.0) writer fallback so formatted XLSX exports work even when ext-zip is not enabled.
     *
     * @param array<string, string> $stringEntries
     * @param list<array{no:int,name:string,path:string}> $builtSheets
     */
    private static function writePurePhpZip(string $archivePath, array $stringEntries, array $builtSheets): void
    {
        $fh = @fopen($archivePath, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Unable to open Excel ZIP archive for writing.');
        }
        $useDeflate = function_exists('gzdeflate');
        $centralDir = '';
        $offset = 0;
        $entryCount = 0;

        $appendEntry = static function (string $name, string $rawData) use ($fh, $useDeflate, &$centralDir, &$offset, &$entryCount): void {
            $uncLen = strlen($rawData);
            $crc = crc32($rawData) & 0xFFFFFFFF;
            $method = 0;
            $payload = $rawData;
            if ($useDeflate) {
                $deflated = gzdeflate($rawData, 6);
                if (is_string($deflated)) {
                    $method = 8;
                    $payload = $deflated;
                }
            }
            $compLen = strlen($payload);
            $nameLen = strlen($name);
            $localHdr = pack('VvvvvvVVVvv', 0x04034B50, 20, 0, $method, 0, 0, $crc, $compLen, $uncLen, $nameLen, 0) . $name;
            self::writeAll($fh, $localHdr);
            self::writeAll($fh, $payload);

            $centralDir .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014B50, 20, 20, 0, $method, 0, 0,
                $crc, $compLen, $uncLen, $nameLen,
                0, 0, 0, 0, 0, $offset
            ) . $name;

            $offset += strlen($localHdr) + $compLen;
            $entryCount++;
        };

        try {
            foreach ($stringEntries as $name => $contents) {
                $appendEntry($name, $contents);
            }
            foreach ($builtSheets as $bs) {
                $sheetRaw = (string) file_get_contents($bs['path']);
                $appendEntry('xl/worksheets/sheet' . $bs['no'] . '.xml', $sheetRaw);
            }
            $cdSize = strlen($centralDir);
            self::writeAll($fh, $centralDir);
            $eocd = pack('VvvvvVVv', 0x06054B50, 0, 0, $entryCount, $entryCount, $cdSize, $offset, 0);
            self::writeAll($fh, $eocd);
            if (!fflush($fh)) {
                throw new RuntimeException('Unable to flush Excel ZIP archive.');
            }
        } finally {
            fclose($fh);
        }
    }
}

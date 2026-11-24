<?php
declare(strict_types=1);

require_once __DIR__ . '/../modules/payment/includes/SimpleXlsxWriter.php';
if (!class_exists('ZipArchive')) {
    echo "SKIP: the PHP ZipArchive extension is not loaded in this PHP binary.\n";
    exit(77);
}

$scenario = $argv[1] ?? 'success';
if (!in_array($scenario, ['success', 'generatorfailure'], true)) {
    fwrite(STDERR, "Usage: php tests/payment-xlsx-failure-regression.php [success|generatorfailure]\n");
    exit(2);
}

$temporaryFiles = static function (): array {
    return array_merge(glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms2_xlsx_*') ?: [], glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms2_sheet_*') ?: []);
};
$before = $temporaryFiles();
$path = null;
$checks = [];
try {
    $rows = static function () use ($scenario): Generator {
        yield ['Reference', 'Student', 'Amount'];
        yield ['=1+1', 'O\'Neil & Sons <Test>', '1234.50'];
        yield ["Unicode 😀\x01", '+2', '-3'];
        if ($scenario === 'generatorfailure') throw new RuntimeException('Synthetic cursor failure');
    };

    try {
        $path = SimpleXlsxWriter::createWorkbook($rows(), 'Payment: Ledger/2026');
        if ($scenario === 'generatorfailure') throw new RuntimeException('Expected generator failure was not raised.');
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new RuntimeException('Generated workbook is not a valid ZIP archive.');
        foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/worksheets/sheet1.xml'] as $entry) {
            if ($zip->locateName($entry) === false) throw new RuntimeException('Missing XLSX entry: ' . $entry);
        }
        $workbookXml = (string) $zip->getFromName('xl/workbook.xml');
        $sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $workbook = new DOMDocument();
        $sheet = new DOMDocument();
        if (!$workbook->loadXML($workbookXml) || !$sheet->loadXML($sheetXml)) throw new RuntimeException('XLSX contains invalid XML.');
        $xpath = new DOMXPath($sheet);
        $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $actual = [];
        foreach ($xpath->query('//x:sheetData/x:row') as $row) {
            $cells = [];
            foreach ($xpath->query('x:c/x:is/x:t', $row) as $cell) $cells[] = $cell->textContent;
            $actual[] = $cells;
        }
        $checks['sheet_name_sanitized'] = str_contains($workbookXml, 'Payment  Ledger 2026');
        $checks['row_and_cell_values_preserved'] = $actual === [['Reference', 'Student', 'Amount'], ['=1+1', "O'Neil & Sons <Test>", '1234.50'], ['Unicode 😀', '+2', '-3']];
        $checks['all_cells_are_inline_strings'] = $xpath->query('//x:c[not(@t="inlineStr")]')->length === 0;
        $checks['no_formula_nodes'] = $xpath->query('//x:f')->length === 0;
        $checks['row_order_preserved'] = count($actual) === 3;
        @unlink($path);
        $path = null;
    } catch (Throwable $e) {
        if ($scenario === 'success') throw $e;
        $checks['generator_exception_propagated'] = $e->getMessage() === 'Synthetic cursor failure';
    }
} finally {
    if (is_string($path) && file_exists($path)) @unlink($path);
}

$after = $temporaryFiles();
$checks['temporary_files_cleaned'] = array_values(array_diff($after, $before)) === [];
if ($scenario === 'generatorfailure' && !$checks['generator_exception_propagated']) {
    fwrite(STDERR, "FAIL: expected generator failure was not observed.\n");
    exit(1);
}
if (in_array(false, $checks, true)) {
    fwrite(STDERR, 'FAIL: ' . json_encode($checks, JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(1);
}
echo 'PASS: ' . count($checks) . ' XLSX writer checks (' . $scenario . ').' . PHP_EOL;

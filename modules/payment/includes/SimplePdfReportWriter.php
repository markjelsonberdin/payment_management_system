<?php
declare(strict_types=1);

/**
 * Pure-PHP Native PDF 1.4 Report Writer (Zero external dependencies, zero float money math).
 *
 * Produces real, multi-page binary PDF reports with:
 *  - Bestlink College of the Philippines institutional navy header banner
 *  - Metadata / applied filter block & optional scope disclosure strip
 *  - Executive KPI summary cards
 *  - Auto-paginating data tables with repeating column headers, zebra striping,
 *    right-aligned numeric/PHP columns, safe column clipping, and bold Grand Total rows
 *  - Formal signatory footer & "Page X of Y" pagination
 */
final class SimplePdfReportWriter
{
    private float $pageW;
    private float $pageH;
    private float $marginL = 32.0;
    private float $marginR = 32.0;
    private float $marginT = 32.0;
    private float $marginB = 42.0;

    /** @var list<string> */
    private array $pages = [];
    private string $buf = '';
    private float $y = 0.0;
    private string $reportTitle = '';
    private string $generatedAt = '';
    private string $preparedBy = '';

    public function __construct(string $orientation = 'L')
    {
        // A4 dimensions in points (72 pt/in)
        if (strtoupper($orientation) === 'P') {
            $this->pageW = 595.28;
            $this->pageH = 841.89;
        } else {
            $this->pageW = 841.89;
            $this->pageH = 595.28;
        }
    }

    public function contentWidth(): float
    {
        return $this->pageW - $this->marginL - $this->marginR;
    }

    /**
     * Normalize UTF-8 text to crisp WinAnsi/ASCII-safe PDF Helvetica strings
     * (replaces peso sign with "PHP " so zero garbled glyphs ever appear).
     */
    public static function cleanText(mixed $value): string
    {
        $s = (string) ($value ?? '');
        $map = [
            '₱' => 'PHP ',
            '—' => ' - ',
            '–' => '-',
            '−' => '-',
            '·' => ' | ',
            '•' => '-',
            '“' => '"',
            '”' => '"',
            '‘' => "'",
            '’' => "'",
            '…' => '...',
            '×' => 'x',
            '÷' => '/',
            "\r\n" => ' ',
            "\n" => ' ',
            "\r" => ' ',
            "\t" => ' ',
        ];
        $s = strtr($s, $map);
        $s = preg_replace('/[^\x20-\x7E]/', '', $s) ?? '';
        return trim((string) preg_replace('/\s{2,}/', ' ', $s));
    }

    private static function pdfEsc(string $s): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }

    /** Approximate Helvetica glyph width in points for reliable clipping & right-alignment. */
    private static function textWidth(string $text, float $fontSize, bool $bold = false): float
    {
        $factor = $bold ? 0.56 : 0.52;
        $w = 0.0;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            if ($ch === ' ' || $ch === 'i' || $ch === 'l' || $ch === 'I' || $ch === '.' || $ch === ',' || $ch === ':' || $ch === ';' || $ch === '|' || $ch === '!') {
                $w += 0.28;
            } elseif ($ch === 'm' || $ch === 'M' || $ch === 'w' || $ch === 'W') {
                $w += 0.78;
            } elseif ($ch >= 'A' && $ch <= 'Z') {
                $w += 0.64;
            } else {
                $w += $factor;
            }
        }
        return $w * $fontSize;
    }

    private static function fitText(string $text, float $maxWidth, float $fontSize, bool $bold = false): string
    {
        $clean = self::cleanText($text);
        if ($maxWidth <= 8.0) {
            return '';
        }
        if (self::textWidth($clean, $fontSize, $bold) <= $maxWidth) {
            return $clean;
        }
        $ellipsis = '...';
        $ellW = self::textWidth($ellipsis, $fontSize, $bold);
        $target = max(4.0, $maxWidth - $ellW);
        $lo = 0;
        $hi = strlen($clean);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if (self::textWidth(substr($clean, 0, $mid), $fontSize, $bold) <= $target) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return rtrim(substr($clean, 0, $lo)) . $ellipsis;
    }

    /** Convert top-down Y coordinate to PDF bottom-up Y coordinate. */
    private function pdfY(float $topY): float
    {
        return $this->pageH - $topY;
    }

    private function setFillRgb(float $r, float $g, float $b): void
    {
        $this->buf .= sprintf("%.3F %.3F %.3F rg\n", $r, $g, $b);
    }

    private function setStrokeRgb(float $r, float $g, float $b): void
    {
        $this->buf .= sprintf("%.3F %.3F %.3F RG\n", $r, $g, $b);
    }

    private function drawRect(float $x, float $topY, float $w, float $h, bool $fill = true, bool $stroke = false, float $lineW = 0.6): void
    {
        $op = ($fill && $stroke) ? 'B' : ($fill ? 'f' : 'S');
        if ($stroke) {
            $this->buf .= sprintf("%.2F w\n", $lineW);
        }
        $this->buf .= sprintf("%.2F %.2F %.2F %.2F re %s\n", $x, $this->pdfY($topY + $h), $w, $h, $op);
    }

    private function drawLine(float $x1, float $topY1, float $x2, float $topY2, float $lineW = 0.6): void
    {
        $this->buf .= sprintf(
            "%.2F w %.2F %.2F m %.2F %.2F l S\n",
            $lineW,
            $x1,
            $this->pdfY($topY1),
            $x2,
            $this->pdfY($topY2)
        );
    }

    private function drawText(string $text, float $x, float $baselineTopY, float $fontSize = 8.5, string $font = 'F1', string $align = 'L', float $boxW = 0.0): void
    {
        $bold = ($font === 'F2');
        $safe = $boxW > 0.0 ? self::fitText($text, $boxW, $fontSize, $bold) : self::cleanText($text);
        if ($safe === '') {
            return;
        }
        $tx = $x;
        if ($boxW > 0.0 && ($align === 'R' || $align === 'C')) {
            $tw = self::textWidth($safe, $fontSize, $bold);
            if ($align === 'R') {
                $tx = $x + max(0.0, $boxW - $tw);
            } else {
                $tx = $x + max(0.0, ($boxW - $tw) / 2.0);
            }
        }
        $this->buf .= sprintf(
            "BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
            $font,
            $fontSize,
            $tx,
            $this->pdfY($baselineTopY),
            self::pdfEsc($safe)
        );
    }

    private function startNewPage(bool $isContinuation = false): void
    {
        if ($this->buf !== '') {
            $this->pages[] = $this->buf;
        }
        $this->buf = '';
        $this->y = $this->marginT;
        if ($isContinuation) {
            $w = $this->contentWidth();
            $this->setFillRgb(0.945, 0.961, 0.976);
            $this->setStrokeRgb(0.796, 0.835, 0.882);
            $this->drawRect($this->marginL, $this->y, $w, 20.0, true, true, 0.5);
            $this->setFillRgb(0.118, 0.227, 0.541);
            $this->drawText(
                'Bestlink College of the Philippines | ' . $this->reportTitle . ' (Continued)',
                $this->marginL + 8.0,
                $this->y + 13.0,
                8.5,
                'F2',
                'L',
                $w - 160.0
            );
            $this->setFillRgb(0.392, 0.455, 0.545);
            $this->drawText($this->generatedAt, $this->marginL + $w - 150.0, $this->y + 13.0, 7.5, 'F1', 'R', 142.0);
            $this->y += 28.0;
        }
    }

    private function ensureSpace(float $neededH): void
    {
        if ($this->buf === '') {
            $this->startNewPage(false);
            return;
        }
        if ($this->y + $neededH > ($this->pageH - $this->marginB)) {
            $this->startNewPage(true);
        }
    }

    /**
     * Render institutional letterhead banner + report scope metadata block.
     *
     * @param array<int, array{0:string,1:string}> $metaPairs
     */
    public function addHeader(
        string $title,
        string $subtitle,
        array $metaPairs,
        string $generatedAt,
        string $preparedBy,
        ?string $disclosureBadge = null
    ): void {
        $this->reportTitle = self::cleanText($title);
        $this->generatedAt = self::cleanText($generatedAt);
        $this->preparedBy = self::cleanText($preparedBy);
        $this->startNewPage(false);

        $w = $this->contentWidth();
        // Bestlink Navy Banner
        $bannerH = 52.0;
        $this->setFillRgb(0.118, 0.227, 0.541);
        $this->drawRect($this->marginL, $this->y, $w, $bannerH, true, false);
        $this->setFillRgb(1.0, 1.0, 1.0);
        $this->drawText('BESTLINK COLLEGE OF THE PHILIPPINES', $this->marginL + 12.0, $this->y + 19.0, 12.5, 'F2', 'L', $w - 220.0);
        $this->drawText($title, $this->marginL + 12.0, $this->y + 34.0, 10.5, 'F2', 'L', $w - 220.0);
        $this->setFillRgb(0.847, 0.898, 0.996);
        $this->drawText($subtitle, $this->marginL + 12.0, $this->y + 46.0, 8.0, 'F3', 'L', $w - 220.0);

        // Right metadata on banner
        $this->setFillRgb(1.0, 1.0, 1.0);
        $this->drawText('SMS2 Payment Management System', $this->marginL + $w - 205.0, $this->y + 19.0, 8.5, 'F2', 'R', 193.0);
        $this->setFillRgb(0.847, 0.898, 0.996);
        $this->drawText('Generated: ' . $this->generatedAt, $this->marginL + $w - 205.0, $this->y + 32.0, 7.8, 'F1', 'R', 193.0);
        $this->drawText('Prepared By: ' . $this->preparedBy, $this->marginL + $w - 205.0, $this->y + 44.0, 7.8, 'F1', 'R', 193.0);
        $this->y += $bannerH + 6.0;

        if ($disclosureBadge !== null && trim($disclosureBadge) !== '') {
            $this->setFillRgb(0.996, 0.953, 0.780);
            $this->setStrokeRgb(0.851, 0.467, 0.024);
            $this->drawRect($this->marginL, $this->y, $w, 18.0, true, true, 0.6);
            $this->setFillRgb(0.573, 0.251, 0.055);
            $this->drawText($disclosureBadge, $this->marginL + 8.0, $this->y + 12.0, 8.0, 'F2', 'L', $w - 16.0);
            $this->y += 23.0;
        }

        // Metadata 2-column grid box
        if ($metaPairs !== []) {
            $rows = (int) ceil(count($metaPairs) / 2);
            $boxH = $rows * 15.0 + 10.0;
            $this->setFillRgb(0.973, 0.980, 0.988);
            $this->setStrokeRgb(0.847, 0.878, 0.914);
            $this->drawRect($this->marginL, $this->y, $w, $boxH, true, true, 0.5);
            $halfW = ($w - 24.0) / 2.0;
            foreach ($metaPairs as $idx => [$k, $v]) {
                $col = $idx % 2;
                $row = intdiv($idx, 2);
                $mx = $this->marginL + 10.0 + ($col * ($halfW + 10.0));
                $my = $this->y + 14.0 + ($row * 15.0);
                $this->setFillRgb(0.278, 0.333, 0.412);
                $this->drawText($k . ':', $mx, $my, 8.0, 'F2', 'L', 110.0);
                $this->setFillRgb(0.059, 0.090, 0.165);
                $this->drawText($v, $mx + 112.0, $my, 8.0, 'F1', 'L', $halfW - 114.0);
            }
            $this->y += $boxH + 10.0;
        }
    }

    /**
     * Render horizontal executive KPI cards (typically 3 or 4 cards).
     *
     * @param list<array{label:string,value:string,sub?:string,tone?:string}> $cards
     */
    public function addKpiCards(array $cards): void
    {
        if ($cards === []) {
            return;
        }
        $cardH = 44.0;
        $this->ensureSpace($cardH + 10.0);
        $gap = 8.0;
        $count = count($cards);
        $w = $this->contentWidth();
        $cardW = ($w - ($gap * ($count - 1))) / $count;

        foreach ($cards as $i => $card) {
            $cx = $this->marginL + $i * ($cardW + $gap);
            $tone = (string) ($card['tone'] ?? 'navy');
            $accent = match ($tone) {
                'success' => [0.086, 0.396, 0.204],
                'danger' => [0.706, 0.137, 0.094],
                'warning' => [0.706, 0.325, 0.035],
                default => [0.118, 0.227, 0.541],
            };
            $this->setFillRgb(1.0, 1.0, 1.0);
            $this->setStrokeRgb(0.847, 0.878, 0.914);
            $this->drawRect($cx, $this->y, $cardW, $cardH, true, true, 0.6);
            // 3pt top color accent bar
            $this->setFillRgb($accent[0], $accent[1], $accent[2]);
            $this->drawRect($cx, $this->y, $cardW, 3.0, true, false);

            $this->setFillRgb(0.392, 0.455, 0.545);
            $this->drawText(strtoupper((string) $card['label']), $cx + 8.0, $this->y + 14.0, 7.0, 'F2', 'L', $cardW - 16.0);
            $this->setFillRgb($accent[0], $accent[1], $accent[2]);
            $this->drawText((string) $card['value'], $cx + 8.0, $this->y + 29.0, 11.5, 'F2', 'L', $cardW - 16.0);
            if (!empty($card['sub'])) {
                $this->setFillRgb(0.450, 0.510, 0.590);
                $this->drawText((string) $card['sub'], $cx + 8.0, $this->y + 39.5, 6.8, 'F1', 'L', $cardW - 16.0);
            }
        }
        $this->y += $cardH + 12.0;
    }

    public function addSectionTitle(string $title, ?string $subtitle = null): void
    {
        $h = $subtitle !== null ? 24.0 : 18.0;
        $this->ensureSpace($h + 36.0);
        $w = $this->contentWidth();
        $this->setFillRgb(0.933, 0.949, 0.996);
        $this->drawRect($this->marginL, $this->y, $w, $h, true, false);
        $this->setFillRgb(0.118, 0.227, 0.541);
        $this->drawRect($this->marginL, $this->y, 3.0, $h, true, false);
        $this->drawText($title, $this->marginL + 9.0, $this->y + 12.5, 9.2, 'F2', 'L', $w - 18.0);
        if ($subtitle !== null) {
            $this->setFillRgb(0.392, 0.455, 0.545);
            $this->drawText($subtitle, $this->marginL + 9.0, $this->y + 21.0, 7.2, 'F3', 'L', $w - 18.0);
        }
        $this->y += $h + 5.0;
    }

    /**
     * Render a styled, auto-paginating data table with repeating headers and optional Grand Total row.
     *
     * @param list<array{label:string,width:float,align?:string}> $columns  Widths are proportional weights or exact pts (auto-normalized to contentWidth)
     * @param iterable<list<mixed>> $rows
     * @param list<mixed>|null $totalRow
     */
    public function addTable(array $columns, iterable $rows, ?array $totalRow = null, string $emptyMessage = 'No matching records found.'): void
    {
        if ($columns === []) {
            return;
        }
        $w = $this->contentWidth();
        $sumW = 0.0;
        foreach ($columns as $col) {
            $sumW += (float) ($col['width'] ?? 1.0);
        }
        if ($sumW <= 0.0) {
            $sumW = 1.0;
        }
        $normCols = [];
        foreach ($columns as $col) {
            $normCols[] = [
                'label' => (string) ($col['label'] ?? ''),
                'w' => $w * (((float) ($col['width'] ?? 1.0)) / $sumW),
                'align' => (string) ($col['align'] ?? 'L'),
            ];
        }

        $hdrH = 19.0;
        $rowH = 16.0;
        $drawHeader = function () use ($normCols, $w, $hdrH): void {
            $this->setFillRgb(0.118, 0.227, 0.541);
            $this->drawRect($this->marginL, $this->y, $w, $hdrH, true, false);
            $this->setFillRgb(1.0, 1.0, 1.0);
            $cx = $this->marginL;
            foreach ($normCols as $c) {
                $this->drawText($c['label'], $cx + 4.0, $this->y + 12.5, 7.6, 'F2', $c['align'], $c['w'] - 8.0);
                $cx += $c['w'];
            }
            $this->y += $hdrH;
        };

        $this->ensureSpace($hdrH + $rowH + 6.0);
        $drawHeader();

        $rowIndex = 0;
        foreach ($rows as $row) {
            if ($this->y + $rowH > ($this->pageH - $this->marginB)) {
                $this->startNewPage(true);
                $drawHeader();
            }
            $isZebra = ($rowIndex % 2) === 1;
            if ($isZebra) {
                $this->setFillRgb(0.973, 0.980, 0.988);
                $this->drawRect($this->marginL, $this->y, $w, $rowH, true, false);
            }
            $this->setStrokeRgb(0.886, 0.910, 0.941);
            $this->drawLine($this->marginL, $this->y + $rowH, $this->marginL + $w, $this->y + $rowH, 0.4);

            $this->setFillRgb(0.059, 0.090, 0.165);
            $cx = $this->marginL;
            $vals = array_values($row);
            foreach ($normCols as $ci => $c) {
                $cellVal = (string) ($vals[$ci] ?? '');
                $this->drawText($cellVal, $cx + 4.0, $this->y + 11.0, 7.3, 'F1', $c['align'], $c['w'] - 8.0);
                $cx += $c['w'];
            }
            $this->y += $rowH;
            $rowIndex++;
        }

        if ($rowIndex === 0) {
            $this->setFillRgb(0.973, 0.980, 0.988);
            $this->setStrokeRgb(0.886, 0.910, 0.941);
            $this->drawRect($this->marginL, $this->y, $w, 22.0, true, true, 0.5);
            $this->setFillRgb(0.392, 0.455, 0.545);
            $this->drawText($emptyMessage, $this->marginL + 8.0, $this->y + 14.0, 8.0, 'F3', 'C', $w - 16.0);
            $this->y += 22.0;
        }

        if ($totalRow !== null) {
            if ($this->y + 20.0 > ($this->pageH - $this->marginB)) {
                $this->startNewPage(true);
                $drawHeader();
            }
            $this->setFillRgb(0.933, 0.949, 0.996);
            $this->setStrokeRgb(0.118, 0.227, 0.541);
            $this->drawRect($this->marginL, $this->y, $w, 20.0, true, false);
            $this->drawLine($this->marginL, $this->y, $this->marginL + $w, $this->y, 1.0);
            $this->drawLine($this->marginL, $this->y + 20.0, $this->marginL + $w, $this->y + 20.0, 1.2);
            $this->setFillRgb(0.118, 0.227, 0.541);
            $cx = $this->marginL;
            $vals = array_values($totalRow);
            foreach ($normCols as $ci => $c) {
                $cellVal = (string) ($vals[$ci] ?? '');
                $this->drawText($cellVal, $cx + 4.0, $this->y + 13.0, 7.9, 'F2', $c['align'], $c['w'] - 8.0);
                $cx += $c['w'];
            }
            $this->y += 20.0;
        }

        $this->y += 10.0;
    }

    public function addSignatoryBlock(string $preparedBy, string $preparedRole, string $notedLabel = 'Reviewed / Noted By'): void
    {
        $this->ensureSpace(64.0);
        $this->y += 6.0;
        $w = $this->contentWidth();
        $colW = 220.0;
        $x1 = $this->marginL + 24.0;
        $x2 = $this->marginL + $w - $colW - 24.0;

        $this->setFillRgb(0.392, 0.455, 0.545);
        $this->drawText('Prepared By:', $x1, $this->y + 10.0, 7.8, 'F2', 'L', $colW);
        $this->drawText($notedLabel . ':', $x2, $this->y + 10.0, 7.8, 'F2', 'L', $colW);

        $this->setStrokeRgb(0.278, 0.333, 0.412);
        $this->drawLine($x1, $this->y + 36.0, $x1 + $colW, $this->y + 36.0, 0.7);
        $this->drawLine($x2, $this->y + 36.0, $x2 + $colW, $this->y + 36.0, 0.7);

        $this->setFillRgb(0.059, 0.090, 0.165);
        $this->drawText($preparedBy, $x1, $this->y + 47.0, 8.5, 'F2', 'C', $colW);
        $this->drawText('Accounting Manager / Authorized Signatory', $x2, $this->y + 47.0, 8.2, 'F2', 'C', $colW);

        $this->setFillRgb(0.392, 0.455, 0.545);
        $this->drawText($preparedRole, $x1, $this->y + 57.0, 7.5, 'F1', 'C', $colW);
        $this->drawText('Bestlink College of the Philippines', $x2, $this->y + 57.0, 7.5, 'F1', 'C', $colW);
        $this->y += 64.0;
    }

    /** Compile all pages into a valid binary PDF 1.4 document string. */
    public function render(): string
    {
        if ($this->buf !== '') {
            $this->pages[] = $this->buf;
            $this->buf = '';
        }
        if ($this->pages === []) {
            $this->startNewPage(false);
            $this->pages[] = $this->buf;
            $this->buf = '';
        }

        $totalPages = count($this->pages);
        $w = $this->contentWidth();
        $footerLineY = $this->pageH - 26.0;

        // Stamp "Page X of Y" footer on every page
        for ($i = 0; $i < $totalPages; $i++) {
            $pageNo = $i + 1;
            $footer = sprintf(
                "0.847 0.878 0.914 RG 0.5 w %.2F %.2F m %.2F %.2F l S\n",
                $this->marginL,
                $this->pdfY($footerLineY),
                $this->marginL + $w,
                $this->pdfY($footerLineY)
            );
            $leftNote = self::pdfEsc(self::cleanText('Bestlink College of the Philippines - SMS2 Payment Management System | System-Generated Report'));
            $rightNote = self::pdfEsc("Page {$pageNo} of {$totalPages}");
            $rw = self::textWidth("Page {$pageNo} of {$totalPages}", 7.4, true);
            $footer .= sprintf(
                "0.450 0.510 0.590 rg BT /F1 7.40 Tf %.2F %.2F Td (%s) Tj ET\n",
                $this->marginL,
                $this->pdfY($footerLineY + 11.0),
                $leftNote
            );
            $footer .= sprintf(
                "0.118 0.227 0.541 rg BT /F2 7.40 Tf %.2F %.2F Td (%s) Tj ET\n",
                $this->marginL + $w - $rw,
                $this->pdfY($footerLineY + 11.0),
                $rightNote
            );
            $this->pages[$i] .= $footer;
        }

        // Build PDF objects:
        // 1: Catalog, 2: Pages, 3: F1 Helvetica, 4: F2 Helvetica-Bold, 5: F3 Helvetica-Oblique
        // 6..: pairs of (Page obj, Content stream obj)
        $objects = [];
        $objects[1] = ''; // placeholder
        $objects[2] = ''; // placeholder
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>';

        $pageObjIds = [];
        $nextId = 6;
        $useFlate = function_exists('gzcompress');
        foreach ($this->pages as $stream) {
            $pageId = $nextId++;
            $contentId = $nextId++;
            $pageObjIds[] = $pageId;

            if ($useFlate) {
                $compressed = gzcompress($stream, 6);
                if (is_string($compressed)) {
                    $objects[$contentId] = "<< /Filter /FlateDecode /Length " . strlen($compressed) . " >>\nstream\n" . $compressed . "\nendstream";
                } else {
                    $objects[$contentId] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
                }
            } else {
                $objects[$contentId] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
            }

            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >> >> /Contents %d 0 R >>',
                $this->pageW,
                $this->pageH,
                $contentId
            );
        }

        $kids = implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $pageObjIds));
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count {$totalPages} >>";

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        $maxId = $nextId - 1;
        for ($id = 1; $id <= $maxId; $id++) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$objects[$id]}\nendobj\n";
        }
        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 " . ($maxId + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($id = 1; $id <= $maxId; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }
        $pdf .= "trailer\n<< /Size " . ($maxId + 1) . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xrefPos}\n%%EOF\n";
        return $pdf;
    }

    public function download(string $filename, bool $inline = false): void
    {
        $binary = $this->render();
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'report.pdf';
        if (!str_ends_with(strtolower($safeName), '.pdf')) {
            $safeName .= '.pdf';
        }
        $disposition = $inline ? 'inline' : 'attachment';
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"');
        header('Content-Length: ' . strlen($binary));
        header('Cache-Control: no-store');
        echo $binary;
        exit;
    }
}

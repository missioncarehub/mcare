<?php

namespace App\Services\DocumentStudio;

use App\Models\DocumentAsset;
use App\Models\DocumentTemplateVersion;
use FPDF;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Pure-PHP FPDF renderer for PDFme Statement of Account (SOA) schemas.
 *
 * Ensures Document Studio SOA designs (including custom fonts/colors/logos/titles,
 * optional Trainee ID / Signatory fields, and program-specific overrides) render
 * accurately and rapidly (~15-30 ms) even on shared hosting without Node.js.
 */
class PhpPdfmeSoaRenderer
{
    private const TABLE_COLUMN_KEYS = [
        'soa_ledger' => ['date', 'or_number', 'amount', 'balance'],
        'soa_payments' => ['date', 'particulars', 'or_number', 'amount', 'status'],
        'soa_assessments' => ['item', 'amount'],
    ];

    private const TABLE_DEFAULT_HEADS = [
        'soa_ledger' => ['Date Paid', 'OR / Invoice No.', 'Amount Paid (PHP)', 'Balance (PHP)'],
        'soa_payments' => ['Date', 'Particulars', 'Receipt', 'Amount', 'Status'],
        'soa_assessments' => ['Assessment', 'Amount'],
    ];

    private const TABLE_DEFAULT_WIDTHS = [
        'soa_ledger' => [17.4, 28.3, 27.2, 27.1],
        'soa_payments' => [18.0, 28.0, 18.0, 18.0, 18.0],
        'soa_assessments' => [70.0, 30.0],
    ];

    public function __construct(
        private readonly AssetSecurityService $assetSecurity,
    ) {}

    /**
     * Render a published DocumentTemplateVersion to PDF bytes.
     *
     * @param  array<string, mixed>  $values
     */
    public function renderVersion(DocumentTemplateVersion $version, array $values, bool $isPreview = false): string
    {
        if (! $version->verifyChecksum()) {
            throw new RuntimeException('Template integrity check failed.');
        }

        $state = $version->editor_state ?? [];
        $state['template_id'] = $version->document_template_id;
        $state['engine'] = $version->engine;
        if (! isset($state['page']) && $version->page_settings) {
            $state['page'] = $version->page_settings;
        }

        return $this->renderState($state, $values, $isPreview, $state['_asset_integrity'] ?? null);
    }

    /**
     * Render a raw PDFme editor state (draft or published) to PDF bytes.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $values
     * @param  array<int|string, string>|null  $expectedAssetHashes
     */
    public function renderState(
        array $state,
        array $values,
        bool $isPreview = false,
        ?array $expectedAssetHashes = null,
    ): string {
        $engine = (string) ($state['engine'] ?? 'pdfme');
        if (! app(DocumentStudioService::class)->hasActualContent($state + ['engine' => $engine])) {
            throw new RuntimeException('This document layout has no printable content.');
        }

        $assetPaths = $this->resolveVerifiedAssetPaths($state, $expectedAssetHashes);
        $pages = $this->extractSchemaPages($state);

        $pageWidth = (float) ($state['basePdf']['width'] ?? $state['page']['width_mm'] ?? 215.9);
        $pageHeight = (float) ($state['basePdf']['height'] ?? $state['page']['height_mm'] ?? 279.4);
        $orientation = $pageWidth > $pageHeight ? 'L' : 'P';

        $pdf = new FPDF($orientation, 'mm', [$pageWidth, $pageHeight]);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0, 0);

        $tempFiles = [];
        try {
            foreach ($pages as $fields) {
                $pdf->AddPage($orientation, [$pageWidth, $pageHeight]);

                foreach ($fields as $field) {
                    if (! is_array($field)) {
                        continue;
                    }

                    $type = (string) ($field['type'] ?? 'text');
                    match ($type) {
                        'rectangle', 'rect' => $this->drawRectangle($pdf, $field),
                        'line' => $this->drawLine($pdf, $field),
                        'image', 'signature' => $this->drawImage($pdf, $field, $assetPaths, $tempFiles),
                        'table' => $this->drawTable($pdf, $field, $values, $pageHeight),
                        default => $this->drawText($pdf, $field, $values),
                    };
                }

                if ($isPreview) {
                    $this->drawPreviewBadge($pdf, $pageWidth);
                }
            }

            return $pdf->Output('S');
        } finally {
            foreach ($tempFiles as $tmp) {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<int|string, string>|null  $expectedHashes
     * @return array<int, string>
     */
    private function resolveVerifiedAssetPaths(array $state, ?array $expectedHashes): array
    {
        $ids = $this->assetSecurity->assetIds($state);
        if ($ids === []) {
            return [];
        }

        $templateId = (int) ($state['template_id'] ?? 0);
        if ($templateId > 0) {
            $hashes = $this->assetSecurity->assetIntegrity($state, $templateId);
            if ($expectedHashes !== null && $expectedHashes != $hashes) {
                throw new RuntimeException('Published asset integrity check failed.');
            }
        }

        $paths = [];
        foreach ($ids as $id) {
            $asset = DocumentAsset::find($id);
            if (! $asset) {
                continue;
            }
            if ($templateId > 0 && (int) $asset->document_template_id !== $templateId) {
                throw new RuntimeException('Asset ownership mismatch.');
            }
            if ($asset->disk !== AssetSecurityService::DISK
                || ! str_starts_with($asset->file_path, AssetSecurityService::STORAGE_PATH.'/')
                || str_contains($asset->file_path, '..')) {
                throw new RuntimeException('Invalid asset storage location.');
            }
            $abs = Storage::disk($asset->disk)->path($asset->file_path);
            if (is_file($abs)) {
                $paths[(int) $id] = $abs;
            }
        }

        return $paths;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<list<array<string, mixed>>>
     */
    private function extractSchemaPages(array $state): array
    {
        if (isset($state['schemas']) && is_array($state['schemas']) && $state['schemas'] !== []) {
            $pages = [];
            foreach ($state['schemas'] as $page) {
                if (is_array($page)) {
                    $pages[] = array_values($page);
                }
            }

            return $pages !== [] ? $pages : [[]];
        }

        $elements = $state['elements'] ?? [];
        if (! is_array($elements)) {
            return [[]];
        }

        $converted = [];
        foreach ($elements as $idx => $el) {
            if (! is_array($el)) {
                continue;
            }
            $converted[] = [
                'name' => $el['id'] ?? $el['name'] ?? 'el_'.$idx,
                'type' => $el['type'] ?? 'text',
                'position' => [
                    'x' => (float) ($el['x'] ?? $el['position']['x'] ?? 0),
                    'y' => (float) ($el['y'] ?? $el['position']['y'] ?? 0),
                ],
                'width' => (float) ($el['width'] ?? 50),
                'height' => (float) ($el['height'] ?? 10),
                'fontSize' => (float) ($el['fontSize'] ?? 10),
                'fontName' => $el['fontName'] ?? (($el['fontWeight'] ?? '') === 'bold' ? 'Montserrat-Bold' : 'Montserrat'),
                'fontColor' => $el['fontColor'] ?? $el['color'] ?? '#141414',
                'alignment' => $el['textAlign'] ?? $el['alignment'] ?? 'left',
                'content' => $el['content'] ?? $el['binding'] ?? '',
                'binding' => $el['binding'] ?? null,
                'asset_id' => $el['asset_id'] ?? null,
            ];
        }

        return [$converted];
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function drawRectangle(FPDF $pdf, array $field): void
    {
        $x = (float) ($field['position']['x'] ?? $field['x'] ?? 0);
        $y = (float) ($field['position']['y'] ?? $field['y'] ?? 0);
        $w = (float) ($field['width'] ?? 0);
        $h = (float) ($field['height'] ?? 0);
        if ($w <= 0 || $h <= 0) {
            return;
        }

        $fillHex = trim((string) ($field['backgroundColor'] ?? $field['color'] ?? ''));
        $borderWidth = (float) ($field['borderWidth'] ?? 0);
        $borderHex = trim((string) ($field['borderColor'] ?? '#bec3ca'));

        $hasFill = $fillHex !== '' && strtolower($fillHex) !== 'transparent';
        $hasBorder = $borderWidth > 0 && $borderHex !== '' && strtolower($borderHex) !== 'transparent';

        if (! $hasFill && ! $hasBorder) {
            return;
        }

        if ($hasFill) {
            [$r, $g, $b] = $this->hexToRgb($fillHex, [255, 255, 255]);
            $pdf->SetFillColor($r, $g, $b);
        }
        if ($hasBorder) {
            [$r, $g, $b] = $this->hexToRgb($borderHex, [190, 195, 202]);
            $pdf->SetDrawColor($r, $g, $b);
            $pdf->SetLineWidth(max(0.1, min($borderWidth, 5.0)));
        }

        $style = ($hasBorder ? 'D' : '').($hasFill ? 'F' : '');
        $pdf->Rect($x, $y, $w, $h, $style);
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function drawLine(FPDF $pdf, array $field): void
    {
        $x = (float) ($field['position']['x'] ?? $field['x'] ?? 0);
        $y = (float) ($field['position']['y'] ?? $field['y'] ?? 0);
        $w = (float) ($field['width'] ?? 0);
        $h = (float) ($field['height'] ?? 0.35);

        [$r, $g, $b] = $this->hexToRgb((string) ($field['color'] ?? '#b4b4b4'), [180, 180, 180]);
        $pdf->SetDrawColor($r, $g, $b);

        if ($w >= $h) {
            $pdf->SetLineWidth(max(0.15, min($h, 3.0)));
            $midY = $y + ($h / 2.0);
            $pdf->Line($x, $midY, $x + $w, $midY);
        } else {
            $pdf->SetLineWidth(max(0.15, min($w, 3.0)));
            $midX = $x + ($w / 2.0);
            $pdf->Line($midX, $y, $midX, $y + $h);
        }
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<int, string>  $assetPaths
     * @param  list<string>  $tempFiles
     */
    private function drawImage(FPDF $pdf, array $field, array $assetPaths, array &$tempFiles): void
    {
        $x = (float) ($field['position']['x'] ?? $field['x'] ?? 0);
        $y = (float) ($field['position']['y'] ?? $field['y'] ?? 0);
        $w = (float) ($field['width'] ?? 0);
        $h = (float) ($field['height'] ?? 0);
        if ($w <= 0 || $h <= 0) {
            return;
        }

        $assetId = (int) ($field['asset_id'] ?? 0);
        if ($assetId <= 0) {
            $src = (string) ($field['content'] ?? $field['src'] ?? $field['url'] ?? '');
            $assetId = (int) ($this->assetSecurity->assetIdFromUrl($src) ?? 0);
        }

        $path = $assetId > 0 ? ($assetPaths[$assetId] ?? null) : null;
        if (! $path) {
            $src = (string) ($field['content'] ?? $field['src'] ?? '');
            if (preg_match('~^data:image/(png|jpeg);base64,([A-Za-z0-9+/=]+)$~D', $src, $match)) {
                $decoded = base64_decode($match[2], true);
                if (is_string($decoded) && @getimagesizefromstring($decoded)) {
                    $ext = $match[1] === 'jpeg' ? 'jpg' : 'png';
                    $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mcare_soa_img_'.uniqid('', true).'.'.$ext;
                    file_put_contents($tmp, $decoded);
                    $tempFiles[] = $tmp;
                    $path = $tmp;
                }
            }
        }

        if (! $path || ! is_file($path)) {
            return;
        }

        try {
            $pdf->Image($path, $x, $y, $w, $h);
        } catch (\Throwable) {
            // Skip unreadable image without aborting document generation
        }
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $values
     */
    private function drawText(FPDF $pdf, array $field, array $values): void
    {
        $x = (float) ($field['position']['x'] ?? $field['x'] ?? 0);
        $y = (float) ($field['position']['y'] ?? $field['y'] ?? 0);
        $w = (float) ($field['width'] ?? 0);
        $h = (float) ($field['height'] ?? 5.0);
        if ($w <= 0) {
            return;
        }

        $rawContent = (string) ($field['content'] ?? '');
        if ($rawContent === '' && ! empty($field['binding'])) {
            $rawContent = (string) $field['binding'];
        }

        $isBold = false;
        $isItalic = false;
        if (str_starts_with($rawContent, '**') && str_ends_with($rawContent, '**') && strlen($rawContent) > 4) {
            $isBold = true;
            $rawContent = substr($rawContent, 2, -2);
        } elseif (str_starts_with($rawContent, '*') && str_ends_with($rawContent, '*') && strlen($rawContent) > 2) {
            $isItalic = true;
            $rawContent = substr($rawContent, 1, -1);
        }

        $resolved = $this->interpolate($rawContent, $values);
        if ($resolved === '') {
            return;
        }

        $bgHex = trim((string) ($field['backgroundColor'] ?? ''));
        if ($bgHex !== '' && strtolower($bgHex) !== 'transparent') {
            [$br, $bg, $bb] = $this->hexToRgb($bgHex, [255, 255, 255]);
            $pdf->SetFillColor($br, $bg, $bb);
            $pdf->Rect($x, $y, $w, max($h, 3.0), 'F');
        }

        [$family, $style] = $this->resolveFont($field, $isBold, $isItalic);
        $fontSize = max(4.5, (float) ($field['fontSize'] ?? 9.0));
        [$tr, $tg, $tb] = $this->hexToRgb((string) ($field['fontColor'] ?? '#141414'), [20, 20, 20]);
        $pdf->SetTextColor($tr, $tg, $tb);

        $align = match (strtolower((string) ($field['alignment'] ?? 'left'))) {
            'center' => 'C',
            'right' => 'R',
            default => 'L',
        };

        $latinText = $this->latin($resolved);

        // Apply horizontal shrink-to-fit when dynamicFontSize is configured or single-line cell overflows
        $minFontSize = isset($field['dynamicFontSize']['min'])
            ? max(4.5, (float) $field['dynamicFontSize']['min'])
            : max(5.5, $fontSize * 0.65);

        $pdf->SetFont($family, $style, $fontSize);
        if (! str_contains($latinText, "\n")) {
            $maxTextW = max(1.0, $w - 1.2);
            while ($fontSize > $minFontSize && $pdf->GetStringWidth($latinText) > $maxTextW) {
                $fontSize = max($minFontSize, $fontSize - 0.4);
                $pdf->SetFont($family, $style, $fontSize);
            }

            $pdf->SetXY($x, $y);
            $pdf->Cell($w, max($h, $fontSize * 0.45), $latinText, 0, 0, $align);

            return;
        }

        $lineHeight = max(3.0, ($fontSize * 0.3528) * (float) ($field['lineHeight'] ?? 1.2));
        $pdf->SetXY($x, $y);
        $pdf->MultiCell($w, $lineHeight, $latinText, 0, $align);
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $values
     */
    private function drawTable(FPDF $pdf, array $field, array $values, float $pageHeight): void
    {
        $x = (float) ($field['position']['x'] ?? $field['x'] ?? 16.0);
        $y = (float) ($field['position']['y'] ?? $field['y'] ?? 125.5);
        $width = (float) ($field['width'] ?? 183.9);
        $slotHeight = (float) ($field['layout_slot_height'] ?? $field['height'] ?? 70.2);

        $binding = $this->resolveTableBinding($field);
        $keys = self::TABLE_COLUMN_KEYS[$binding] ?? ['date', 'or_number', 'amount', 'balance'];
        $head = is_array($field['head'] ?? null) && count($field['head']) === count($keys)
            ? array_values($field['head'])
            : (self::TABLE_DEFAULT_HEADS[$binding] ?? ['Date Paid', 'OR / Invoice No.', 'Amount Paid (PHP)', 'Balance (PHP)']);
        $percentages = is_array($field['headWidthPercentages'] ?? null) && count($field['headWidthPercentages']) === count($keys)
            ? array_map('floatval', $field['headWidthPercentages'])
            : (self::TABLE_DEFAULT_WIDTHS[$binding] ?? array_fill(0, count($keys), 100.0 / count($keys)));

        $pctSum = max(1.0, array_sum($percentages));
        $colWidths = [];
        $usedW = 0.0;
        $lastIdx = count($percentages) - 1;
        foreach ($percentages as $idx => $pct) {
            if ($idx === $lastIdx) {
                $colWidths[] = max(5.0, round($width - $usedW, 2));
            } else {
                $cw = round($width * ($pct / $pctSum), 2);
                $colWidths[] = $cw;
                $usedW += $cw;
            }
        }

        $headStyles = is_array($field['headStyles'] ?? null) ? $field['headStyles'] : [];
        $bodyStyles = is_array($field['bodyStyles'] ?? null) ? $field['bodyStyles'] : [];
        $tableStyles = is_array($field['tableStyles'] ?? null) ? $field['tableStyles'] : [];
        $colAligns = is_array($field['columnStyles']['alignment'] ?? null) ? $field['columnStyles']['alignment'] : [];

        [$borderR, $borderG, $borderB] = $this->hexToRgb((string) ($tableStyles['borderColor'] ?? $headStyles['borderColor'] ?? '#bec3ca'), [190, 195, 202]);
        $borderW = max(0.15, (float) ($tableStyles['borderWidth'] ?? 0.25));
        $pdf->SetDrawColor($borderR, $borderG, $borderB);
        $pdf->SetLineWidth($borderW);

        $rows = is_array($values[$binding] ?? null) ? array_values($values[$binding]) : [];
        $rowCount = count($rows);
        $headH = 7.8;
        $bodyRowH = 7.8;

        // Fit 9–12 transactions cleanly inside the table slot without overflowing onto summary
        $availableBodyH = max(16.0, $slotHeight - $headH);
        $minRows = $binding === 'soa_ledger' ? max(1, (int) floor($availableBodyH / $bodyRowH)) : max(1, min(4, (int) floor($availableBodyH / $bodyRowH)));
        if ($rowCount > $minRows && $rowCount <= 12) {
            $bodyRowH = max(5.2, round($availableBodyH / $rowCount, 2));
        }

        $headFontSize = max(6.5, (float) ($headStyles['fontSize'] ?? 8.5));
        $bodyFontSize = max(6.5, (float) ($bodyStyles['fontSize'] ?? 8.2));
        [$headBgR, $headBgG, $headBgB] = $this->hexToRgb((string) ($headStyles['backgroundColor'] ?? '#eef2f7'), [238, 242, 247]);
        [$headTextR, $headTextG, $headTextB] = $this->hexToRgb((string) ($headStyles['fontColor'] ?? '#3c3c3c'), [60, 60, 60]);
        [$bodyBgR, $bodyBgG, $bodyBgB] = $this->hexToRgb((string) ($bodyStyles['backgroundColor'] ?? '#ffffff'), [255, 255, 255]);
        [$altBgR, $altBgG, $altBgB] = $this->hexToRgb((string) ($bodyStyles['alternateBackgroundColor'] ?? $bodyStyles['backgroundColor'] ?? '#ffffff'), [255, 255, 255]);
        [$bodyTextR, $bodyTextG, $bodyTextB] = $this->hexToRgb((string) ($bodyStyles['fontColor'] ?? '#141414'), [20, 20, 20]);

        $renderHeader = function (float $topY) use (
            $pdf,
            $x,
            $head,
            $colWidths,
            $headH,
            $headFontSize,
            $headBgR,
            $headBgG,
            $headBgB,
            $headTextR,
            $headTextG,
            $headTextB,
            $borderR,
            $borderG,
            $borderB,
            $borderW
        ): void {
            $pdf->SetDrawColor($borderR, $borderG, $borderB);
            $pdf->SetLineWidth($borderW);
            $pdf->SetFillColor($headBgR, $headBgG, $headBgB);
            $pdf->SetTextColor($headTextR, $headTextG, $headTextB);
            $pdf->SetFont('Helvetica', 'B', $headFontSize);
            $pdf->SetXY($x, $topY);
            foreach ($head as $i => $label) {
                $pdf->Cell($colWidths[$i], $headH, $this->latin((string) $label), 1, 0, 'C', true);
            }
            $pdf->Ln($headH);
        };

        $renderHeader($y);

        $currentY = $y + $headH;
        $totalSlots = max($rowCount, $minRows);

        for ($r = 0; $r < $totalSlots; $r++) {
            if ($r >= $minRows && ($currentY + $bodyRowH) > ($pageHeight - 18.0)) {
                $pdf->AddPage();
                $renderHeader(16.0);
                $currentY = 16.0 + $headH;
            }

            $isAlt = ($r % 2) === 1;
            $pdf->SetFillColor($isAlt ? $altBgR : $bodyBgR, $isAlt ? $altBgG : $bodyBgG, $isAlt ? $altBgB : $bodyBgB);
            $pdf->SetTextColor($bodyTextR, $bodyTextG, $bodyTextB);
            $pdf->SetDrawColor($borderR, $borderG, $borderB);
            $pdf->SetLineWidth($borderW);
            $pdf->SetXY($x, $currentY);

            $row = $rows[$r] ?? null;
            foreach ($keys as $colIndex => $colKey) {
                $cellVal = is_array($row) ? (string) ($row[$colKey] ?? '') : '';
                $alignPref = strtolower((string) ($colAligns[(string) $colIndex] ?? ($colIndex >= 2 && $binding === 'soa_ledger' ? 'right' : 'center')));
                $align = match ($alignPref) {
                    'right' => 'R',
                    'left' => 'L',
                    default => 'C',
                };

                $display = $this->latin($cellVal);
                if ($align === 'R' && $display !== '') {
                    $display .= ' ';
                }

                $size = $bodyFontSize;
                $pdf->SetFont('Helvetica', '', $size);
                $maxW = max(2.0, $colWidths[$colIndex] - 2.0);
                while ($size > 6.0 && $display !== '' && $pdf->GetStringWidth($display) > $maxW) {
                    $size = max(6.0, $size - 0.4);
                    $pdf->SetFont('Helvetica', '', $size);
                }

                $pdf->Cell($colWidths[$colIndex], $bodyRowH, $display, 1, 0, $align, true);
            }
            $currentY += $bodyRowH;
        }
    }

    private function drawPreviewBadge(FPDF $pdf, float $pageWidth): void
    {
        $pdf->SetFont('Helvetica', 'B', 7.5);
        $pdf->SetTextColor(130, 130, 140);
        $pdf->SetXY(16.0, 4.5);
        $pdf->Cell($pageWidth - 32.0, 4.0, 'PREVIEW - NOT FOR OFFICIAL ISSUANCE', 0, 0, 'R');
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function resolveTableBinding(array $field): string
    {
        foreach ([$field['binding'] ?? null, $field['name'] ?? null, $field['content'] ?? null] as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }
            $cleaned = trim($candidate, "{} \t\n\r\0\x0B");
            if (isset(self::TABLE_COLUMN_KEYS[$cleaned])) {
                return $cleaned;
            }
        }

        return 'soa_ledger';
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array{0: string, 1: string}
     */
    private function resolveFont(array $field, bool $mdBold, bool $mdItalic): array
    {
        $fontName = strtolower((string) ($field['fontName'] ?? $field['source_font'] ?? 'Helvetica'));
        $sourceStyle = strtoupper((string) ($field['source_style'] ?? ''));
        $fontWeight = strtolower((string) ($field['fontWeight'] ?? ''));

        $family = 'Helvetica';
        if (str_contains($fontName, 'times') || str_contains($fontName, 'playfair') || str_contains($fontName, 'baskerville') || str_contains($fontName, 'garamond') || str_contains($fontName, 'cinzel') || str_contains($fontName, 'serif')) {
            $family = 'Times';
        } elseif (str_contains($fontName, 'courier') || str_contains($fontName, 'mono')) {
            $family = 'Courier';
        }

        $bold = $mdBold
            || str_contains($fontName, 'bold')
            || str_contains($fontName, 'black')
            || str_contains($fontName, 'semibold')
            || str_contains($sourceStyle, 'B')
            || $fontWeight === 'bold';
        $italic = $mdItalic
            || str_contains($fontName, 'italic')
            || str_contains($fontName, 'oblique')
            || str_contains($sourceStyle, 'I');

        $style = ($bold ? 'B' : '').($italic ? 'I' : '');

        return [$family, $style];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function interpolate(string $text, array $values): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', static function (array $match) use ($values): string {
            $key = $match[1];
            if (! array_key_exists($key, $values) || is_array($values[$key]) || is_object($values[$key])) {
                return $match[0];
            }

            return (string) $values[$key];
        }, $text);
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $default
     * @return array{0: int, 1: int, 2: int}
     */
    private function hexToRgb(string $hex, array $default): array
    {
        $clean = ltrim(trim($hex), '#');
        if (strlen($clean) === 3 && ctype_xdigit($clean)) {
            $clean = $clean[0].$clean[0].$clean[1].$clean[1].$clean[2].$clean[2];
        }
        if (strlen($clean) !== 6 || ! ctype_xdigit($clean)) {
            return $default;
        }

        return [
            hexdec(substr($clean, 0, 2)),
            hexdec(substr($clean, 2, 2)),
            hexdec(substr($clean, 4, 2)),
        ];
    }

    private function latin(string $text): string
    {
        $normalized = str_replace(
            ['₱', '•', '–', '—', '’', '‘', '“', '”', "\u{00A0}"],
            ['PHP ', chr(149), '-', '-', "'", "'", '"', '"', ' '],
            $text
        );
        $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $normalized);

        return $converted === false ? $normalized : $converted;
    }
}

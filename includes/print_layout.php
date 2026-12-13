<?php
declare(strict_types=1);

/**
 * Paper size and layout for printed and emailed documents, set by an admin in Settings.
 *
 * Settings keys, for each document type ('invoice' also covers proforma invoices, and 'receipt'):
 *   {type}_paper_size   A4 | A5 | Letter | Legal
 *   {type}_orientation  portrait | landscape
 *   {type}_margins      small | medium | large
 *   {type}_scale        auto | 100 | 90 | 80 | 70
 * Empty or unknown values fall back to the defaults, which match the layout used before these settings
 * existed: A4 portrait with small margins.
 */

const PRINT_PAPER_SIZES = [
    'A4'     => ['label' => 'A4 (210 × 297 mm)',            'mm' => [210.0, 297.0]],
    'A5'     => ['label' => 'A5 (148 × 210 mm)',            'mm' => [148.0, 210.0]],
    'Letter' => ['label' => 'US Letter (8.5 × 11 in)',      'mm' => [215.9, 279.4]],
    'Legal'  => ['label' => 'US Legal (8.5 × 14 in)',       'mm' => [215.9, 355.6]],
];
const PRINT_ORIENTATIONS = ['portrait' => 'Portrait', 'landscape' => 'Landscape'];
const PRINT_MARGINS = [
    'small'  => ['label' => 'Small (6 mm)',   'mm' => 6.35],
    'medium' => ['label' => 'Medium (12 mm)', 'mm' => 12.0],
    'large'  => ['label' => 'Large (20 mm)',  'mm' => 20.0],
];
const PRINT_SCALES = [
    'auto' => 'Fit to paper width',
    '100'  => '100%',
    '90'   => '90%',
    '80'   => '80%',
    '70'   => '70%',
];
const PRINT_DOCUMENT_TYPES = ['invoice', 'receipt'];

/** Width in millimetres the documents were designed for: A4 portrait with small margins. */
const PRINT_DESIGN_WIDTH_MM = 210.0 - 2 * 6.35;

/** Settings keys and their default values. */
function printLayoutDefaults(string $type): array
{
    return [
        "{$type}_paper_size"  => 'A4',
        "{$type}_orientation" => 'portrait',
        "{$type}_margins"     => 'small',
        "{$type}_scale"       => 'auto',
    ];
}

/** Keep a submitted value only if it is one of the allowed options. */
function printLayoutClean(string $type, string $field, $value): string
{
    $allowed = [
        'paper_size'  => PRINT_PAPER_SIZES,
        'orientation' => PRINT_ORIENTATIONS,
        'margins'     => PRINT_MARGINS,
        'scale'       => PRINT_SCALES,
    ][$field];
    $value = trim((string)$value);
    return array_key_exists($value, $allowed) ? $value : printLayoutDefaults($type)["{$type}_{$field}"];
}

/** The resolved layout for one document type. */
function printLayout(array $cfg, string $type): array
{
    $type = in_array($type, PRINT_DOCUMENT_TYPES, true) ? $type : 'invoice';
    $size        = printLayoutClean($type, 'paper_size', $cfg["{$type}_paper_size"] ?? '');
    $orientation = printLayoutClean($type, 'orientation', $cfg["{$type}_orientation"] ?? '');
    $margins     = printLayoutClean($type, 'margins', $cfg["{$type}_margins"] ?? '');
    $scaleKey    = printLayoutClean($type, 'scale', $cfg["{$type}_scale"] ?? '');

    [$width, $height] = PRINT_PAPER_SIZES[$size]['mm'];
    if ($orientation === 'landscape') [$width, $height] = [$height, $width];
    $marginMm = PRINT_MARGINS[$margins]['mm'];

    // "Fit" shrinks the document so its designed width fits the printable width; it never enlarges it.
    $scale = $scaleKey === 'auto'
        ? min(1.0, ($width - 2 * $marginMm) / PRINT_DESIGN_WIDTH_MM)
        : ((int)$scaleKey) / 100;

    return [
        'size'        => $size,
        'orientation' => $orientation,
        'margins'     => $margins,
        'margin_mm'   => $marginMm,
        'scale_key'   => $scaleKey,
        'scale'       => round($scale, 3),
        'width_mm'    => $width,
        'height_mm'   => $height,
    ];
}

/**
 * CSS for printing from the browser. Put it in a <style> element on the document's page.
 * $selector is the element that holds the document.
 */
function printLayoutCss(array $layout, string $selector = '.uh-paper'): string
{
    $css = sprintf('@page { size: %s %s; margin: %smm; }', $layout['size'], $layout['orientation'], $layout['margin_mm']);
    $css .= "\n@media print { {$selector} { max-width: none; margin: 0;";
    if ($layout['scale'] < 1) $css .= ' zoom: ' . $layout['scale'] . ';';
    return $css . ' } }';
}

/** Apply the layout to a Dompdf instance before render(): paper, orientation and scale. */
function printLayoutApplyToDompdf(\Dompdf\Dompdf $dompdf, array $layout): void
{
    $dompdf->setPaper(strtolower($layout['size']), $layout['orientation']);
    // Dompdf converts CSS pixels at this resolution, so a higher value draws the same document smaller.
    $dompdf->getOptions()->set('dpi', (int)round(96 / max(0.5, $layout['scale'])));
}

/** CSS for Dompdf. Add it after the PDF's other styles so its page margin wins. */
function printLayoutPdfCss(array $layout): string
{
    return sprintf('@page { margin: %smm; }', $layout['margin_mm']);
}

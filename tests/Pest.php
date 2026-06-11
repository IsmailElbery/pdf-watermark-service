<?php

declare(strict_types=1);

use App\Config;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}
if (!defined('FPDF_FONTPATH')) {
    define('FPDF_FONTPATH', BASE_PATH . '/fonts/');
}

uses()->beforeEach(fn () => Config::reset())->in('Unit', 'Integration');

/**
 * Resolves the soffice binary, or null when LibreOffice is not installed —
 * integration tests that need it are skipped in that case.
 */
function sofficeBin(): ?string
{
    $bin = getenv('SOFFICE_BIN') ?: 'soffice';
    $which = stripos(PHP_OS_FAMILY, 'Windows') === 0 ? 'where' : 'command -v';
    exec("$which " . escapeshellarg($bin) . ' 2>&1', $out, $code);

    return $code === 0 ? trim($out[0]) : null;
}

/** Creates a simple n-page PDF fixture and returns its path. */
function makePdfFixture(string $dir, int $pages = 3): string
{
    $pdf = new \setasign\Fpdi\Tfpdf\Fpdi();
    $pdf->AddFont('Amiri', '', 'Amiri-Regular.ttf', true);
    for ($i = 1; $i <= $pages; $i++) {
        $pdf->AddPage();
        $pdf->SetFont('Amiri', '', 14);
        $pdf->Text(20, 20, "Fixture page $i");
    }
    $path = $dir . '/fixture-' . $pages . 'p.pdf';
    $pdf->Output('F', $path);

    return $path;
}

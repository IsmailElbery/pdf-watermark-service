<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ValidationException;
use App\Support\PageRange;
use App\Support\Variables;
use App\Support\WatermarkOptions;
use setasign\Fpdi\FpdiException;
use setasign\Fpdi\Tfpdf\Fpdi;

/**
 * One instance per document. Imports every source page (non-selected pages
 * are copied through unchanged) and overlays the watermark on selected
 * pages. Adds the two capabilities plain FPDF/tFPDF lacks: transparency
 * (ExtGState /ca /CA) and rotation (q ... cm operators).
 */
class Watermarker extends Fpdi
{
    private const TILE_GAP_MM = 15;
    private const TILE_ROW_STEP_MM = 30;

    /** @var array<int, array{parms: array<string, string>, n?: int}> */
    protected array $extGStates = [];
    protected float $rotationAngle = 0.0;

    public function __construct(private readonly ArabicShaper $shaper)
    {
        parent::__construct();
        $this->SetAutoPageBreak(false);
        $this->SetMargins(0, 0);
    }

    /**
     * Watermarks $sourcePath into $outputPath (written to disk, never
     * returned as a string, to avoid holding a second full copy in memory).
     */
    public function apply(string $sourcePath, string $outputPath, WatermarkOptions $o): void
    {
        try {
            $this->applyInternal($sourcePath, $outputPath, $o);
        } finally {
            // Release the source file handle even on failure, or the working
            // dir cannot be deleted on Windows while the reader holds it open
            $this->cleanUp(true);
        }
    }

    private function applyInternal(string $sourcePath, string $outputPath, WatermarkOptions $o): void
    {
        try {
            $pageCount = $this->setSourceFile($sourcePath);
        } catch (FpdiException) {
            throw new ValidationException('Encrypted or unsupported PDF.');
        }

        if ($pageCount > $o->maxPages) {
            throw new ValidationException("PDF has $pageCount pages; the maximum is $o->maxPages.");
        }

        $selected = PageRange::parse($o->pages, $pageCount);

        if ($o->text !== null) {
            $this->AddFont($o->fontFamily, '', $o->fontFile, true);
            $this->SetFont($o->fontFamily, '', $o->fontSize);
            [$r, $g, $b] = self::hexToRgb($o->color);
            $this->SetTextColor($r, $g, $b);
        }

        try {
            for ($n = 1; $n <= $pageCount; $n++) {
                $tpl = $this->importPage($n);
                $size = $this->getTemplateSize($tpl);
                $this->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $this->useTemplate($tpl);

                if (PageRange::includes($selected, $n)) {
                    $this->SetAlpha($o->opacity);
                    if ($o->text !== null) {
                        $this->drawTextWatermark($o, $n);
                    } else {
                        $this->drawImageWatermark($o);
                    }
                    $this->SetAlpha(1.0);
                }
            }
        } catch (FpdiException) {
            throw new ValidationException('Encrypted or unsupported PDF.');
        }

        $this->Output('F', $outputPath);
    }

    private function drawTextWatermark(WatermarkOptions $o, int $page): void
    {
        $text = $this->shaper->shape(Variables::substitutePage((string) $o->text, $page));
        $tw = $this->GetStringWidth($text);
        // Approximate baseline offset so the anchor point is the visual center
        $halfHeight = $this->FontSize * 0.35;

        if ($o->position === 'tiled') {
            $this->drawTiledText($text, $tw, $o->rotation);

            return;
        }

        [$x, $y] = match ($o->position) {
            'header' => [($this->w - $tw) / 2, 12.0],
            'footer' => [($this->w - $tw) / 2, $this->h - 10.0],
            default => [($this->w - $tw) / 2, $this->h / 2 + $halfHeight], // center, diagonal
        };

        $this->withRotation($o->rotation, $x + $tw / 2, $y - $halfHeight, function () use ($x, $y, $text) {
            $this->Text($x, $y, $text);
        });
    }

    private function drawTiledText(string $text, float $tw, int $rotation): void
    {
        $stepX = max($tw + self::TILE_GAP_MM, 10.0);
        $row = 0;
        for ($y = self::TILE_ROW_STEP_MM / 2; $y < $this->h + self::TILE_ROW_STEP_MM; $y += self::TILE_ROW_STEP_MM) {
            // Stagger alternate rows by half a step
            $startX = ($row % 2 === 0) ? -$stepX / 4 : -$stepX / 4 - $stepX / 2;
            for ($x = $startX; $x < $this->w; $x += $stepX) {
                $this->withRotation($rotation, $x + $tw / 2, $y, function () use ($x, $y, $text) {
                    $this->Text($x, $y, $text);
                });
            }
            $row++;
        }
    }

    private function drawImageWatermark(WatermarkOptions $o): void
    {
        $path = (string) $o->imagePath;
        $info = getimagesize($path);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            throw new ValidationException('Watermark image is not a readable PNG/JPEG.');
        }
        $ratio = $info[1] / $info[0];

        if ($o->position === 'tiled') {
            $iw = $this->w * 0.25;
            $ih = $iw * $ratio;
            $stepX = $iw + self::TILE_GAP_MM;
            $stepY = max($ih + self::TILE_GAP_MM, self::TILE_ROW_STEP_MM);
            $row = 0;
            for ($y = 0.0; $y < $this->h; $y += $stepY) {
                $startX = ($row % 2 === 0) ? 0.0 : -$stepX / 2;
                for ($x = $startX; $x < $this->w; $x += $stepX) {
                    $this->withRotation($o->rotation, $x + $iw / 2, $y + $ih / 2, function () use ($path, $x, $y, $iw) {
                        $this->Image($path, $x, $y, $iw);
                    });
                }
                $row++;
            }

            return;
        }

        // Default width: 50% of page width, aspect kept
        $iw = $this->w * 0.5;
        $ih = $iw * $ratio;
        [$x, $y] = match ($o->position) {
            'header' => [($this->w - $iw) / 2, 12.0],
            'footer' => [($this->w - $iw) / 2, $this->h - 10.0 - $ih],
            default => [($this->w - $iw) / 2, ($this->h - $ih) / 2], // center, diagonal
        };

        $this->withRotation($o->rotation, $x + $iw / 2, $y + $ih / 2, function () use ($path, $x, $y, $iw) {
            $this->Image($path, $x, $y, $iw);
        });
    }

    /** Runs $draw with the canvas rotated by $angle around ($cx, $cy). */
    private function withRotation(int $angle, float $cx, float $cy, callable $draw): void
    {
        if ($angle === 0) {
            $draw();

            return;
        }
        $this->Rotate((float) $angle, $cx, $cy);
        $draw();
        $this->Rotate(0.0);
    }

    private static function hexToRgb(string $hex): array
    {
        if (!preg_match('/^#?([0-9a-f]{6})$/i', $hex, $m)) {
            throw new ValidationException('color must be a hex value like #RRGGBB.');
        }

        return array_map('hexdec', str_split($m[1], 2));
    }

    // --- Transparency via ExtGState (classic FPDF alpha extension) ---------

    public function SetAlpha(float $alpha, string $blendMode = 'Normal'): void
    {
        $gs = $this->addExtGState([
            'ca' => sprintf('%.3F', $alpha),
            'CA' => sprintf('%.3F', $alpha),
            'BM' => '/' . $blendMode,
        ]);
        $this->_out(sprintf('/GS%d gs', $gs));
    }

    /** @param array<string, string> $parms */
    protected function addExtGState(array $parms): int
    {
        foreach ($this->extGStates as $i => $state) {
            if ($state['parms'] === $parms) {
                return $i;
            }
        }
        $n = count($this->extGStates) + 1;
        $this->extGStates[$n] = ['parms' => $parms];

        return $n;
    }

    protected function _putextgstates(): void
    {
        foreach ($this->extGStates as $i => $state) {
            $this->_newobj();
            $this->extGStates[$i]['n'] = $this->n;
            $this->_put('<</Type /ExtGState');
            foreach ($state['parms'] as $k => $v) {
                $this->_put('/' . $k . ' ' . $v);
            }
            $this->_put('>>');
            $this->_put('endobj');
        }
    }

    protected function _putresourcedict()
    {
        parent::_putresourcedict();
        if ($this->extGStates !== []) {
            $this->_put('/ExtGState <<');
            foreach ($this->extGStates as $i => $state) {
                $this->_put('/GS' . $i . ' ' . $state['n'] . ' 0 R');
            }
            $this->_put('>>');
        }
    }

    protected function _putresources()
    {
        $this->_putextgstates();
        parent::_putresources();
    }

    protected function _enddoc()
    {
        if ($this->extGStates !== [] && $this->PDFVersion < '1.4') {
            $this->PDFVersion = '1.4';
        }
        parent::_enddoc();
    }

    // --- Rotation (classic FPDF rotation extension) -------------------------

    public function Rotate(float $angle, float $x = -1.0, float $y = -1.0): void
    {
        if ($x === -1.0) {
            $x = $this->x;
        }
        if ($y === -1.0) {
            $y = $this->y;
        }
        if ($this->rotationAngle !== 0.0) {
            $this->_out('Q');
        }
        $this->rotationAngle = $angle;
        if ($angle !== 0.0) {
            $rad = $angle * M_PI / 180;
            $c = cos($rad);
            $s = sin($rad);
            $cx = $x * $this->k;
            $cy = ($this->h - $y) * $this->k;
            $this->_out(sprintf(
                'q %.5F %.5F %.5F %.5F %.2F %.2F cm 1 0 0 1 %.2F %.2F cm',
                $c,
                $s,
                -$s,
                $c,
                $cx,
                $cy,
                -$cx,
                -$cy
            ));
        }
    }

    protected function _endpage()
    {
        if ($this->rotationAngle !== 0.0) {
            $this->rotationAngle = 0.0;
            $this->_out('Q');
        }
        parent::_endpage();
    }
}

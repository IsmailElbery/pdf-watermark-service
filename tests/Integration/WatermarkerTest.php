<?php

declare(strict_types=1);

use App\Exceptions\ValidationException;
use App\Services\ArabicShaper;
use App\Services\Watermarker;
use App\Support\WatermarkOptions;
use setasign\Fpdi\Tfpdf\Fpdi;

beforeEach(function () {
    $this->dir = sys_get_temp_dir() . '/wm-test-' . bin2hex(random_bytes(4));
    mkdir($this->dir);
});

afterEach(function () {
    \App\Services\OfficeConverter::removeDir($this->dir);
});

it('keeps the page count and watermarks only the selected pages', function () {
    $source = makePdfFixture($this->dir, 3);
    $output = $this->dir . '/out.pdf';

    $watermarker = new Watermarker(new ArabicShaper());
    $watermarker->SetCompression(false);
    $watermarker->apply($source, $output, new WatermarkOptions(
        text: 'CONFIDENTIAL {page}',
        imagePath: null,
        position: 'diagonal',
        opacity: 0.3,
        pages: '2',
    ));

    $raw = file_get_contents($output);
    expect($raw)->toContain('/ExtGState');

    // The opacity ExtGState (GS1) is applied exactly once: only on page 2
    expect(substr_count($raw, '/GS1 gs'))->toBe(1);

    $reader = new Fpdi();
    expect($reader->setSourceFile($output))->toBe(3);
});

it('produces a valid, reparsable PDF from an Arabic watermark', function () {
    $source = makePdfFixture($this->dir, 2);
    $output = $this->dir . '/out-ar.pdf';

    (new Watermarker(new ArabicShaper()))->apply($source, $output, new WatermarkOptions(
        text: 'سري للغاية - صفحة {page}',
        imagePath: null,
        position: 'tiled',
        opacity: 0.2,
        fontSize: 14,
        rotation: 30,
    ));

    $reader = new Fpdi();
    expect($reader->setSourceFile($output))->toBe(2)
        ->and(filesize($output))->toBeGreaterThan(1000);
});

it('rejects an encrypted PDF with a 422-mapped ValidationException', function () {
    $source = makePdfFixture($this->dir, 1);
    // Mark the trailer as encrypted: FPDI must refuse it, we map that to 422
    $bytes = str_replace("trailer\n<<", "trailer\n<<\n/Encrypt 9999 0 R", file_get_contents($source));
    $encrypted = $this->dir . '/encrypted.pdf';
    file_put_contents($encrypted, $bytes);

    $apply = fn () => (new Watermarker(new ArabicShaper()))->apply(
        $encrypted,
        $this->dir . '/out.pdf',
        new WatermarkOptions(text: 'X', imagePath: null)
    );

    expect($apply)->toThrow(ValidationException::class, 'Encrypted or unsupported PDF.');
});

it('rejects a PDF over MAX_PAGES', function () {
    $source = makePdfFixture($this->dir, 3);

    $apply = fn () => (new Watermarker(new ArabicShaper()))->apply(
        $source,
        $this->dir . '/out.pdf',
        new WatermarkOptions(text: 'X', imagePath: null, maxPages: 2)
    );

    expect($apply)->toThrow(ValidationException::class);
});

it('stamps an image watermark', function () {
    $source = makePdfFixture($this->dir, 1);
    $png = $this->dir . '/logo.png';
    $im = imagecreatetruecolor(60, 30);
    imagefill($im, 0, 0, imagecolorallocate($im, 200, 0, 0));
    imagepng($im, $png);

    $output = $this->dir . '/out-img.pdf';
    (new Watermarker(new ArabicShaper()))->apply($source, $output, new WatermarkOptions(
        text: null,
        imagePath: $png,
        position: 'center',
        opacity: 0.4,
        rotation: 0,
    ));

    $reader = new Fpdi();
    expect($reader->setSourceFile($output))->toBe(1);
});

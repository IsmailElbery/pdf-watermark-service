<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config;
use App\Exceptions\ValidationException;
use App\Services\ArabicShaper;
use App\Services\OfficeConverter;
use App\Services\Watermarker;
use App\Support\Variables;
use App\Support\WatermarkOptions;

class WatermarkController
{
    private const POSITIONS = ['diagonal', 'header', 'footer', 'tiled', 'center'];

    /** Plausible finfo mime types per allowed extension. */
    private const MIME_MAP = [
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office'],
        'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
    ];

    public function __construct(private readonly string $basePath)
    {
    }

    public function handle(string $requestId): void
    {
        $workDir = $this->basePath . '/storage/tmp/' . $requestId;
        if (!mkdir($workDir, 0770, true)) {
            throw new \RuntimeException('Could not create working directory.');
        }
        // Backstop for fatal errors/timeouts where finally never runs
        register_shutdown_function(static fn () => OfficeConverter::removeDir($workDir));

        try {
            $this->process($workDir);
        } finally {
            OfficeConverter::removeDir($workDir);
        }
    }

    private function process(string $workDir): void
    {
        [$inputPath, $originalName, $extension] = $this->validateAndMoveFile($workDir);
        [$text, $imagePath] = $this->validateWatermarkSource($workDir);
        $position = $this->validatePosition();
        $options = new WatermarkOptions(
            text: $text,
            imagePath: $imagePath,
            position: $position,
            opacity: $this->validateOpacity(),
            fontSize: $this->validateFontSize(),
            color: $this->validateColor(),
            rotation: $this->validateRotation($position),
            pages: trim((string) ($_POST['pages'] ?? 'all')),
            maxPages: Config::getInt('MAX_PAGES'),
            fontFamily: Config::get('DEFAULT_FONT'),
        );

        if (OfficeConverter::isOfficeFile($extension)) {
            $converter = new OfficeConverter(
                Config::get('SOFFICE_BIN'),
                Config::getInt('SOFFICE_TIMEOUT')
            );
            $inputPath = $converter->toPdf($inputPath, $workDir);
        }

        if ($options->text !== null) {
            $options = new WatermarkOptions(
                text: Variables::substitute($options->text, $this->userField(), $this->clientIp()),
                imagePath: null,
                position: $options->position,
                opacity: $options->opacity,
                fontSize: $options->fontSize,
                color: $options->color,
                rotation: $options->rotation,
                pages: $options->pages,
                maxPages: $options->maxPages,
                fontFamily: $options->fontFamily,
            );
        }

        $outputPath = $workDir . '/out.pdf';
        (new Watermarker(new ArabicShaper()))->apply($inputPath, $outputPath, $options);

        $this->stream($outputPath, $originalName);
    }

    /** @return array{0: string, 1: string, 2: string} [path, original name, extension] */
    private function validateAndMoveFile(string $workDir): array
    {
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new ValidationException('file is required.');
        }
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            throw new ValidationException('file exceeds the maximum allowed size.');
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new ValidationException('file upload failed (code ' . $file['error'] . ').');
        }
        if ((int) $file['size'] > Config::maxFileSizeBytes()) {
            throw new ValidationException(
                'file exceeds the maximum allowed size of ' . Config::get('MAX_FILE_SIZE') . '.'
            );
        }

        $originalName = basename((string) $file['name']);
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!isset(self::MIME_MAP[$extension])) {
            throw new ValidationException('Unsupported file type. Allowed: pdf, doc, docx, xls, xlsx, ppt, pptx.');
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!in_array($mime, self::MIME_MAP[$extension], true)) {
            throw new ValidationException("File content ($mime) does not match its .$extension extension.");
        }

        $dest = $workDir . '/input.' . $extension;
        if (!$this->moveUpload((string) $file['tmp_name'], $dest)) {
            throw new \RuntimeException('Failed to move the uploaded file.');
        }

        return [$dest, $originalName, $extension];
    }

    /** @return array{0: ?string, 1: ?string} exactly one of [text, imagePath] */
    private function validateWatermarkSource(string $workDir): array
    {
        $text = trim((string) ($_POST['text'] ?? ''));
        $image = $_FILES['image'] ?? null;
        $hasImage = is_array($image) && ($image['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

        if (($text === '') === !$hasImage) {
            throw new ValidationException('Provide exactly one of: text or image.');
        }

        if ($text !== '') {
            return [$text, null];
        }

        if ($image['error'] !== UPLOAD_ERR_OK) {
            throw new ValidationException('image upload failed (code ' . $image['error'] . ').');
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($image['tmp_name']);
        if (!in_array($mime, ['image/png', 'image/jpeg'], true)) {
            throw new ValidationException('image must be a PNG or JPEG.');
        }
        $ext = $mime === 'image/png' ? 'png' : 'jpg';
        $dest = $workDir . '/watermark.' . $ext;
        if (!$this->moveUpload((string) $image['tmp_name'], $dest)) {
            throw new \RuntimeException('Failed to move the uploaded image.');
        }

        return [null, $dest];
    }

    private function validatePosition(): string
    {
        $position = strtolower(trim((string) ($_POST['position'] ?? 'diagonal')));
        if (!in_array($position, self::POSITIONS, true)) {
            throw new ValidationException('position must be one of: ' . implode(', ', self::POSITIONS) . '.');
        }

        return $position;
    }

    private function validateOpacity(): float
    {
        $raw = $_POST['opacity'] ?? Config::get('DEFAULT_OPACITY');
        if (!is_numeric($raw)) {
            throw new ValidationException('opacity must be a number between 0.05 and 1.0.');
        }
        $opacity = (float) $raw;
        if ($opacity < 0.05 || $opacity > 1.0) {
            throw new ValidationException('opacity must be between 0.05 and 1.0.');
        }

        return $opacity;
    }

    private function validateFontSize(): int
    {
        $raw = $_POST['font_size'] ?? '48';
        if (!preg_match('/^\d+$/', (string) $raw) || (int) $raw < 6 || (int) $raw > 200) {
            throw new ValidationException('font_size must be an integer between 6 and 200.');
        }

        return (int) $raw;
    }

    private function validateColor(): string
    {
        $color = (string) ($_POST['color'] ?? '#FF0000');
        if (!preg_match('/^#[0-9a-f]{6}$/i', $color)) {
            throw new ValidationException('color must be a hex value like #RRGGBB.');
        }

        return $color;
    }

    private function validateRotation(string $position): int
    {
        $raw = $_POST['rotation'] ?? ($position === 'diagonal' ? '45' : '0');
        if (!preg_match('/^-?\d+$/', (string) $raw) || (int) $raw < -180 || (int) $raw > 180) {
            throw new ValidationException('rotation must be an integer between -180 and 180.');
        }

        return (int) $raw;
    }

    private function userField(): ?string
    {
        $user = trim((string) ($_POST['user'] ?? ''));

        return $user === '' ? null : $user;
    }

    private function clientIp(): string
    {
        if (Config::getBool('TRUSTED_PROXY')) {
            $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
            if ($forwarded !== '') {
                return trim(explode(',', $forwarded)[0]);
            }
        }

        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    private function stream(string $outputPath, string $originalName): void
    {
        $base = pathinfo($originalName, PATHINFO_FILENAME);
        // Strip quotes and control chars so the header value cannot be broken
        $base = preg_replace('/[\x00-\x1f"\\\\]/', '', $base) ?: 'document';

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $base . '-watermarked.pdf"');
        header('Content-Length: ' . filesize($outputPath));
        // readfile streams in internal chunks; the document never enters PHP memory twice
        readfile($outputPath);
    }

    /** Test seam: integration tests override this with rename(). */
    protected function moveUpload(string $from, string $to): bool
    {
        return move_uploaded_file($from, $to);
    }
}

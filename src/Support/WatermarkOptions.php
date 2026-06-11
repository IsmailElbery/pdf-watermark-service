<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Validated watermark parameters. Exactly one of $text / $imagePath is set
 * (the controller enforces this before constructing).
 */
final class WatermarkOptions
{
    public function __construct(
        public readonly ?string $text,
        public readonly ?string $imagePath,
        public readonly string $position = 'diagonal',
        public readonly float $opacity = 0.15,
        public readonly int $fontSize = 48,
        public readonly string $color = '#FF0000',
        public readonly int $rotation = 45,
        public readonly string $pages = 'all',
        public readonly int $maxPages = 500,
        public readonly string $fontFamily = 'Amiri',
        public readonly string $fontFile = 'Amiri-Regular.ttf',
    ) {
    }
}

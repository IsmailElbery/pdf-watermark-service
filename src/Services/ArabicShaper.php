<?php

declare(strict_types=1);

namespace App\Services;

use ArPHP\I18N\Arabic;

class ArabicShaper
{
    private ?Arabic $arabic = null;

    /**
     * Shapes Arabic glyphs (joined forms, RTL order) for rendering with
     * tFPDF, which draws codepoints visually left-to-right.
     *
     * Only applied when the string actually contains Arabic codepoints:
     * utf8Glyphs() reverses pure-LTR text, so Latin-only strings must pass
     * through untouched. Mixed AR/EN strings go through whole — utf8Glyphs
     * handles the bidi runs.
     */
    public function shape(string $text): string
    {
        if (!preg_match('/\p{Arabic}/u', $text)) {
            return $text;
        }

        $this->arabic ??= new Arabic();

        return $this->arabic->utf8Glyphs($text);
    }
}

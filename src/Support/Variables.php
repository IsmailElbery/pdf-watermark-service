<?php

declare(strict_types=1);

namespace App\Support;

class Variables
{
    /**
     * Substitutes {user}, {date} and {ip}. {page} is intentionally left
     * untouched: the Watermarker replaces it per page before shaping.
     */
    public static function substitute(string $text, ?string $user, string $ip, ?\DateTimeImmutable $now = null): string
    {
        $now ??= new \DateTimeImmutable();

        return strtr($text, [
            '{user}' => $user ?? '',
            '{date}' => $now->format('Y-m-d'),
            '{ip}' => $ip,
        ]);
    }

    /** Per-page replacement, applied by the Watermarker before Arabic shaping. */
    public static function substitutePage(string $text, int $page): string
    {
        return str_replace('{page}', (string) $page, $text);
    }
}

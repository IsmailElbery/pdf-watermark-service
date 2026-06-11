<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\ValidationException;

class PageRange
{
    /**
     * Parses "all" | "3" | "1-3" | "2,5,7" | "1-3,7" into a sorted, unique,
     * 1-based page number list clamped to $pageCount. An empty result after
     * clamping is allowed (range entirely beyond the document).
     *
     * @return int[]|null null means "all pages"
     */
    public static function parse(string $input, int $pageCount): ?array
    {
        $input = trim($input);

        if ($input === '' || strtolower($input) === 'all') {
            return null;
        }

        $pages = [];
        foreach (explode(',', $input) as $part) {
            $part = trim($part);
            if (preg_match('/^(\d+)$/', $part, $m)) {
                $pages[] = (int) $m[1];
            } elseif (preg_match('/^(\d+)\s*-\s*(\d+)$/', $part, $m)) {
                $from = (int) $m[1];
                $to = (int) $m[2];
                if ($from > $to) {
                    throw new ValidationException("Invalid page range \"$part\": start is greater than end.");
                }
                for ($i = $from; $i <= $to; $i++) {
                    $pages[] = $i;
                }
            } else {
                throw new ValidationException("Invalid pages value \"$part\". Use formats like: all, 3, 1-3, 2,5,7 or 1-3,7.");
            }
        }

        $pages = array_filter($pages, fn (int $p): bool => $p >= 1 && $p <= $pageCount);
        $pages = array_values(array_unique($pages));
        sort($pages);

        if ($pages === [] && $pageCount > 0) {
            throw new ValidationException('The requested pages are outside the document.');
        }

        return $pages;
    }

    public static function includes(?array $pages, int $page): bool
    {
        return $pages === null || in_array($page, $pages, true);
    }
}

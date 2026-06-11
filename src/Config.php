<?php

declare(strict_types=1);

namespace App;

class Config
{
    /** @var array<string, string> values parsed from the .env file (lowest precedence) */
    private static array $fileValues = [];

    private const DEFAULTS = [
        'API_KEY' => '',
        'APP_DEBUG' => 'false',
        'MAX_FILE_SIZE' => '50M',
        'MAX_PAGES' => '500',
        'DEFAULT_OPACITY' => '0.15',
        'DEFAULT_FONT' => 'Amiri',
        'SOFFICE_BIN' => 'soffice',
        'SOFFICE_TIMEOUT' => '120',
        'TMP_TTL_SECONDS' => '3600',
        'TRUSTED_PROXY' => 'false',
        'RATE_LIMIT' => '60',
    ];

    /**
     * Parses KEY=VALUE lines from a .env file. Real environment variables
     * always win over file values; missing keys fall back to DEFAULTS.
     */
    public static function loadEnvFile(string $path): void
    {
        self::$fileValues = [];

        if (!is_file($path)) {
            return;
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eq));
            $value = trim(substr($line, $eq + 1));
            // Strip optional surrounding quotes
            if (strlen($value) >= 2
                && ($value[0] === '"' || $value[0] === "'")
                && $value[strlen($value) - 1] === $value[0]
            ) {
                $value = substr($value, 1, -1);
            }
            if ($key !== '') {
                self::$fileValues[$key] = $value;
            }
        }
    }

    public static function get(string $key): string
    {
        $env = getenv($key);
        if ($env !== false && $env !== '') {
            return $env;
        }

        return self::$fileValues[$key] ?? self::DEFAULTS[$key] ?? '';
    }

    public static function getBool(string $key): bool
    {
        return in_array(strtolower(self::get($key)), ['1', 'true', 'yes', 'on'], true);
    }

    public static function getInt(string $key): int
    {
        return (int) self::get($key);
    }

    public static function getFloat(string $key): float
    {
        return (float) self::get($key);
    }

    /**
     * Parses a size like "50M", "1G", "512K" or bare bytes into bytes.
     */
    public static function parseSize(string $size): int
    {
        $size = trim($size);
        if ($size === '' || !preg_match('/^(\d+(?:\.\d+)?)\s*([KMG])?B?$/i', $size, $m)) {
            throw new \InvalidArgumentException("Invalid size notation: \"$size\"");
        }

        $value = (float) $m[1];
        $multiplier = match (strtoupper($m[2] ?? '')) {
            'K' => 1024,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            default => 1,
        };

        return (int) round($value * $multiplier);
    }

    public static function maxFileSizeBytes(): int
    {
        return self::parseSize(self::get('MAX_FILE_SIZE'));
    }

    /** Test seam: reset parsed file values. */
    public static function reset(): void
    {
        self::$fileValues = [];
    }
}

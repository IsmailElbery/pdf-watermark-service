<?php

declare(strict_types=1);

use App\Config;

it('parses size notations into bytes', function (string $input, int $expected) {
    expect(Config::parseSize($input))->toBe($expected);
})->with([
    ['50M', 50 * 1024 * 1024],
    ['1G', 1024 * 1024 * 1024],
    ['512K', 512 * 1024],
    ['1048576', 1048576],
    ['10m', 10 * 1024 * 1024],
]);

it('rejects invalid size notation', function (string $bad) {
    Config::parseSize($bad);
})->with(['', 'abc', '-5M', 'M', '5T'])
    ->throws(InvalidArgumentException::class);

it('reads .env file values without overriding real environment variables', function () {
    $file = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($file, <<<ENV
        # comment line
        MAX_FILE_SIZE=10M
        DEFAULT_FONT="Cairo"
        NOT_A_PAIR
        API_KEY=from-file
        ENV);

    putenv('API_KEY=from-real-env');
    try {
        Config::loadEnvFile($file);

        expect(Config::get('MAX_FILE_SIZE'))->toBe('10M')
            ->and(Config::get('DEFAULT_FONT'))->toBe('Cairo')
            ->and(Config::get('API_KEY'))->toBe('from-real-env');
    } finally {
        putenv('API_KEY');
        unlink($file);
    }
});

it('falls back to defaults for unset keys', function () {
    expect(Config::get('SOFFICE_BIN'))->toBe('soffice')
        ->and(Config::getInt('TMP_TTL_SECONDS'))->toBe(3600)
        ->and(Config::getInt('MAX_PAGES'))->toBe(500)
        ->and(Config::getFloat('DEFAULT_OPACITY'))->toBe(0.15)
        ->and(Config::getBool('TRUSTED_PROXY'))->toBeFalse();
});

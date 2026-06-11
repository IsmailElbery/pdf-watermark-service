<?php

declare(strict_types=1);

use App\App;

/** @return array{0: int|false, 1: ?array} [status, decoded JSON body] */
function runApp(string $method, string $uri, array $server = []): array
{
    $_SERVER = array_merge([
        'REQUEST_METHOD' => $method,
        'REQUEST_URI' => $uri,
        'REMOTE_ADDR' => '127.0.0.1',
    ], $server);
    $_POST = [];
    $_FILES = [];

    http_response_code(200);
    ob_start();
    (new App(BASE_PATH))->run();
    $body = ob_get_clean();

    return [http_response_code(), json_decode($body, true)];
}

afterEach(function () {
    putenv('API_KEY');
});

it('returns 500 with an explicit message when API_KEY is not configured', function () {
    [$status, $body] = runApp('POST', '/v1/watermark');

    expect($status)->toBe(500)
        ->and($body['error'])->toContain('API_KEY')
        ->and($body['request_id'])->not->toBeEmpty();
});

it('returns 401 when the bearer token is missing', function () {
    putenv('API_KEY=topsecret');
    [$status, $body] = runApp('POST', '/v1/watermark');

    expect($status)->toBe(401)
        ->and($body['error'])->toContain('API key');
});

it('returns 401 when the bearer token is wrong', function () {
    putenv('API_KEY=topsecret');
    [$status] = runApp('POST', '/v1/watermark', [
        'HTTP_AUTHORIZATION' => 'Bearer not-the-key',
    ]);

    expect($status)->toBe(401);
});

it('passes auth with the right token and fails validation instead', function () {
    putenv('API_KEY=topsecret');
    [$status, $body] = runApp('POST', '/v1/watermark', [
        'HTTP_AUTHORIZATION' => 'Bearer topsecret',
    ]);

    expect($status)->toBe(422)
        ->and($body['error'])->toBe('file is required.');
});

it('serves health without auth', function () {
    [$status, $body] = runApp('GET', '/v1/health');

    expect($status)->toBe(200)
        ->and($body['status'])->toBeIn(['ok', 'degraded'])
        ->and($body['libreoffice'])->toBeIn(['available', 'missing'])
        ->and($body['checks'])->toHaveKeys(['tmp_writable', 'font_loaded']);
});

it('returns 404 JSON for unknown routes', function () {
    putenv('API_KEY=topsecret');
    [$status, $body] = runApp('GET', '/nope');

    expect($status)->toBe(404)
        ->and($body['error'])->toBe('Not found.');
});

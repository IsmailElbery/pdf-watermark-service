<?php

declare(strict_types=1);

namespace App;

use App\Controllers\WatermarkController;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\OfficeConverter;

final class App
{
    public const VERSION = '1.0.0';

    public function __construct(private readonly string $basePath)
    {
    }

    /**
     * Handles the current request from superglobals. Extracted from the
     * front controller so auth and routing are testable from the CLI.
     */
    public function run(): void
    {
        $requestId = self::uuid();
        header('X-Request-Id: ' . $requestId);

        try {
            $this->route($requestId);
        } catch (ValidationException $e) {
            self::json(422, ['error' => $e->getMessage(), 'request_id' => $requestId]);
        } catch (HttpException $e) {
            error_log("[$requestId] " . $e->getMessage());
            self::json($e->status, ['error' => $e->getMessage(), 'request_id' => $requestId]);
        } catch (\Throwable $e) {
            error_log(sprintf(
                '[%s] %s: %s @ %s:%d',
                $requestId,
                $e::class,
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
            $message = Config::getBool('APP_DEBUG') ? $e->getMessage() : 'Internal server error.';
            self::json(500, ['error' => $message, 'request_id' => $requestId]);
        }
    }

    private function route(string $requestId): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $path = rtrim($path, '/') ?: '/';

        if ($method === 'GET' && $path === '/v1/health') {
            $this->health();

            return;
        }

        if ($method === 'POST' && $path === '/v1/watermark') {
            $this->authenticate();
            $this->rateLimit();
            (new WatermarkController($this->basePath))->handle($requestId);

            return;
        }

        throw new HttpException(404, 'Not found.');
    }

    private function authenticate(): void
    {
        $apiKey = Config::get('API_KEY');
        if ($apiKey === '') {
            throw new HttpException(500, 'Server misconfiguration: API_KEY is not set.');
        }

        $header = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';

        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $m) || !hash_equals($apiKey, $m[1])) {
            throw new HttpException(401, 'Invalid or missing API key.');
        }
    }

    /** Fixed-window limit per API key. Requires APCu; silently disabled without it. */
    private function rateLimit(): void
    {
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            return;
        }
        $limit = Config::getInt('RATE_LIMIT');
        if ($limit <= 0) {
            return;
        }

        $key = 'rl:' . hash('sha256', Config::get('API_KEY')) . ':' . intdiv(time(), 60);
        $count = apcu_inc($key, 1, $success, 70);
        if ($count !== false && $count > $limit) {
            throw new HttpException(429, 'Rate limit exceeded.');
        }
    }

    private function health(): void
    {
        $libreoffice = OfficeConverter::binaryAvailable(Config::get('SOFFICE_BIN'))
            ? 'available'
            : 'missing';
        $checks = [
            'tmp_writable' => is_writable($this->basePath . '/storage/tmp'),
            'font_loaded' => is_file($this->basePath . '/fonts/unifont/Amiri-Regular.ttf'),
        ];

        self::json(200, [
            'status' => in_array(false, $checks, true) ? 'degraded' : 'ok',
            'libreoffice' => $libreoffice,
            'version' => self::VERSION,
            'checks' => $checks,
        ]);
    }

    /**
     * Deletes leftover working dirs older than TMP_TTL_SECONDS. flock'd so
     * concurrent workers don't race; LOCK_NB because losing the race means
     * someone else is already sweeping.
     */
    public function sweepTmp(): void
    {
        $tmp = $this->basePath . '/storage/tmp';
        if (!is_dir($tmp)) {
            return;
        }
        $lock = @fopen($tmp . '/.sweep.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }

            return;
        }

        $cutoff = time() - Config::getInt('TMP_TTL_SECONDS');
        foreach (glob($tmp . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if ((int) filemtime($dir) < $cutoff) {
                OfficeConverter::removeDir($dir);
            }
        }

        flock($lock, LOCK_UN);
        fclose($lock);
    }

    private static function json(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}

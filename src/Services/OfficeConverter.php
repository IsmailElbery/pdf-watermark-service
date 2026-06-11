<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ValidationException;

/**
 * Converts Office documents to PDF with LibreOffice headless.
 *
 * Each call gets its own -env:UserInstallation profile so concurrent
 * conversions never share a profile (shared profiles make headless
 * LibreOffice misbehave). HOME is forced to a writable tmp dir because
 * LibreOffice silently fails without one under www-data.
 */
class OfficeConverter
{
    private const KILL_GRACE_SECONDS = 3;

    public function __construct(
        private readonly string $sofficeBin = 'soffice',
        private readonly int $timeoutSeconds = 120,
    ) {
    }

    public static function isOfficeFile(string $extension): bool
    {
        return in_array(strtolower($extension), ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'], true);
    }

    public static function binaryAvailable(string $bin): bool
    {
        $which = stripos(PHP_OS_FAMILY, 'Windows') === 0 ? 'where' : 'command -v';
        exec("$which " . escapeshellarg($bin) . ' 2>&1', $out, $code);

        return $code === 0;
    }

    /**
     * Converts $inputPath to PDF inside $outDir and returns the PDF path.
     */
    public function toPdf(string $inputPath, string $outDir): string
    {
        $profileDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'lo-' . bin2hex(random_bytes(8));
        $profileUri = 'file:///' . str_replace(['\\', ' '], ['/', '%20'], ltrim($profileDir, '/'));

        $cmd = implode(' ', [
            escapeshellarg($this->sofficeBin),
            '--headless',
            '--norestore',
            escapeshellarg('-env:UserInstallation=' . $profileUri),
            '--convert-to', 'pdf',
            '--outdir', escapeshellarg($outDir),
            escapeshellarg($inputPath),
        ]);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $env = getenv();
        $env['HOME'] = sys_get_temp_dir();

        $proc = proc_open($cmd, $descriptors, $pipes, $outDir, $env);
        if (!is_resource($proc)) {
            throw new \RuntimeException('Failed to start LibreOffice process.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $this->timeoutSeconds;
        $timedOut = false;

        try {
            while (true) {
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    break;
                }
                if (microtime(true) > $deadline) {
                    $timedOut = true;
                    $this->kill($proc);
                    break;
                }
                usleep(100_000);
            }
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            self::removeDir($profileDir);
        }

        if ($timedOut) {
            throw new ValidationException(
                "Office to PDF conversion timed out after {$this->timeoutSeconds}s."
            );
        }

        $pdfPath = $outDir . DIRECTORY_SEPARATOR
            . pathinfo($inputPath, PATHINFO_FILENAME) . '.pdf';

        if (!is_file($pdfPath) || filesize($pdfPath) === 0) {
            error_log('soffice conversion failed. stdout: ' . trim($stdout) . ' stderr: ' . trim($stderr));
            throw new ValidationException('Could not convert the Office document to PDF.');
        }

        return $pdfPath;
    }

    /** proc_terminate, short grace, then SIGKILL — soffice ignores polite signals when wedged. */
    private function kill($proc): void
    {
        proc_terminate($proc);
        $graceUntil = microtime(true) + self::KILL_GRACE_SECONDS;
        while (microtime(true) < $graceUntil) {
            if (!proc_get_status($proc)['running']) {
                return;
            }
            usleep(100_000);
        }
        // 9 = SIGKILL (no effect on Windows, where proc_terminate already hard-kills)
        proc_terminate($proc, 9);
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}

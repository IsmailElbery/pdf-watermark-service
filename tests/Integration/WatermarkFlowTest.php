<?php

declare(strict_types=1);

use App\Controllers\WatermarkController;
use App\Exceptions\ValidationException;

/** Controller with the move_uploaded_file() seam swapped for rename(). */
function testableController(): WatermarkController
{
    return new class(BASE_PATH) extends WatermarkController {
        protected function moveUpload(string $from, string $to): bool
        {
            return rename($from, $to);
        }
    };
}

function fakeUpload(string $path, string $name): array
{
    return [
        'name' => $name,
        'type' => 'application/octet-stream',
        'tmp_name' => $path,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($path),
    ];
}

beforeEach(function () {
    $this->stage = sys_get_temp_dir() . '/wm-flow-' . bin2hex(random_bytes(4));
    mkdir($this->stage);
    $_POST = [];
    $_FILES = [];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
});

afterEach(function () {
    \App\Services\OfficeConverter::removeDir($this->stage);
});

it('removes the working dir after a successful request and streams a PDF', function () {
    $pdf = makePdfFixture($this->stage, 2);
    $_FILES['file'] = fakeUpload($pdf, 'report.pdf');
    $_POST['text'] = 'CONFIDENTIAL - {user}';
    $_POST['user'] = 'ahmed';

    $requestId = 'test-success-' . bin2hex(random_bytes(4));
    ob_start();
    testableController()->handle($requestId);
    $body = ob_get_clean();

    expect(substr($body, 0, 5))->toBe('%PDF-')
        ->and(is_dir(BASE_PATH . '/storage/tmp/' . $requestId))->toBeFalse();
});

it('removes the working dir after a failed request too', function () {
    $bad = $this->stage . '/notes.txt';
    file_put_contents($bad, 'plain text, not a document');
    $_FILES['file'] = fakeUpload($bad, 'notes.txt');
    $_POST['text'] = 'X';

    $requestId = 'test-failure-' . bin2hex(random_bytes(4));

    try {
        ob_start();
        testableController()->handle($requestId);
        expect()->fail('Expected a ValidationException');
    } catch (ValidationException) {
        // expected: .txt is not an allowed type
    } finally {
        ob_end_clean();
    }

    expect(is_dir(BASE_PATH . '/storage/tmp/' . $requestId))->toBeFalse();
});

it('rejects a file whose content does not match its extension', function () {
    $fake = $this->stage . '/fake.pdf';
    file_put_contents($fake, 'this is not a pdf at all');
    $_FILES['file'] = fakeUpload($fake, 'fake.pdf');
    $_POST['text'] = 'X';

    $run = function () {
        ob_start();
        try {
            testableController()->handle('test-mime-' . bin2hex(random_bytes(4)));
        } finally {
            ob_end_clean();
        }
    };

    expect($run)->toThrow(ValidationException::class);
});

it('converts and watermarks a docx end-to-end', function () {
    $bin = sofficeBin();
    if ($bin === null) {
        $this->markTestSkipped('LibreOffice (soffice) is not installed.');
    }

    $docx = $this->stage . '/minimal.docx';
    copy(BASE_PATH . '/tests/fixtures/minimal.docx', $docx);
    $_FILES['file'] = fakeUpload($docx, 'minimal.docx');
    $_POST['text'] = 'سري - {date}';

    putenv('SOFFICE_BIN=' . $bin);
    try {
        ob_start();
        testableController()->handle('test-docx-' . bin2hex(random_bytes(4)));
        $body = ob_get_clean();
    } finally {
        putenv('SOFFICE_BIN');
    }

    expect(substr($body, 0, 5))->toBe('%PDF-');
});

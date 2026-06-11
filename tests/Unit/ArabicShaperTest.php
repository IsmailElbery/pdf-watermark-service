<?php

declare(strict_types=1);

use App\Services\ArabicShaper;

it('transforms Arabic text into shaped glyph form', function () {
    $shaper = new ArabicShaper();
    $input = 'سري للغاية';
    $shaped = $shaper->shape($input);

    expect($shaped)->not->toBe($input)
        ->and($shaped)->not->toBe('');
});

it('returns pure-Latin text completely untouched', function () {
    $shaper = new ArabicShaper();
    $input = 'CONFIDENTIAL - ahmed - 2026-06-11';

    expect($shaper->shape($input))->toBe($input);
});

it('shapes mixed Arabic/Latin strings without dropping the Latin run', function () {
    $shaper = new ArabicShaper();
    $shaped = $shaper->shape('سري - ahmed - {page}');

    expect($shaped)->toContain('ahmed');
});

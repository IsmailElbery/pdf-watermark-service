<?php

declare(strict_types=1);

use App\Support\Variables;

it('substitutes user, date and ip', function () {
    $now = new DateTimeImmutable('2026-06-11');
    $out = Variables::substitute('{user} saw this on {date} from {ip}', 'ahmed', '10.0.0.9', $now);

    expect($out)->toBe('ahmed saw this on 2026-06-11 from 10.0.0.9');
});

it('replaces an absent user with an empty string', function () {
    $out = Variables::substitute('CONFIDENTIAL {user}', null, '127.0.0.1');

    expect($out)->toBe('CONFIDENTIAL ');
});

it('leaves {page} untouched for the per-page pass', function () {
    $out = Variables::substitute('Page {page} - {user}', 'sara', '127.0.0.1');

    expect($out)->toBe('Page {page} - sara');
});

it('replaces {page} in the per-page pass', function () {
    expect(Variables::substitutePage('Page {page} of doc', 7))->toBe('Page 7 of doc');
});

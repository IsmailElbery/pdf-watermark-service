<?php

declare(strict_types=1);

use App\Exceptions\ValidationException;
use App\Support\PageRange;

it('returns null for "all" and empty input', function () {
    expect(PageRange::parse('all', 10))->toBeNull()
        ->and(PageRange::parse('ALL', 10))->toBeNull()
        ->and(PageRange::parse('', 10))->toBeNull();
});

it('parses a single page', function () {
    expect(PageRange::parse('3', 10))->toBe([3]);
});

it('parses a dash range', function () {
    expect(PageRange::parse('1-3', 10))->toBe([1, 2, 3]);
});

it('parses a comma list', function () {
    expect(PageRange::parse('2,5,7', 10))->toBe([2, 5, 7]);
});

it('parses a combined range and list', function () {
    expect(PageRange::parse('1-3,7', 10))->toBe([1, 2, 3, 7]);
});

it('deduplicates, sorts and clamps to the page count', function () {
    expect(PageRange::parse('7,1-3,2,99', 8))->toBe([1, 2, 3, 7]);
});

it('rejects garbage input', function (string $bad) {
    PageRange::parse($bad, 10);
})->with(['x', '1-', '-3', '1--3', '3-1', '1,a', '1;3', '0.5'])
    ->throws(ValidationException::class);

it('rejects ranges entirely outside the document', function () {
    PageRange::parse('11-20', 10);
})->throws(ValidationException::class);

it('answers membership including the null all-pages case', function () {
    expect(PageRange::includes(null, 5))->toBeTrue()
        ->and(PageRange::includes([1, 3], 3))->toBeTrue()
        ->and(PageRange::includes([1, 3], 2))->toBeFalse();
});

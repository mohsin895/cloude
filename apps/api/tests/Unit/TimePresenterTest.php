<?php

declare(strict_types=1);

use App\Core\Support\Time\TimePresenter;
use Carbon\CarbonImmutable;

it('presents UTC instants in the display timezone with an offset', function () {
    $t = new TimePresenter('Asia/Dhaka');
    expect($t->iso(CarbonImmutable::parse('2026-12-19 10:00:00', 'UTC')))->toBe('2026-12-19T16:00:00+06:00');
});

it('ignores invalid timezones', function () {
    $t = new TimePresenter('Nowhere/City');
    expect($t->timezone())->toBe('UTC')->and($t->use('Also/Invalid'))->toBeFalse();
});

it('formats machine timestamps in UTC', function () {
    expect(TimePresenter::utc(CarbonImmutable::parse('2026-12-19 16:00:00', 'Asia/Dhaka')))->toBe('2026-12-19T10:00:00Z');
});

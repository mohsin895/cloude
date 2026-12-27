<?php

declare(strict_types=1);

use App\Core\Support\Money\MoneyMath;

it('converts to integer minor units with half-up rounding', function () {
    expect(MoneyMath::toMinor(MoneyMath::of('1150.005', 'BDT')))->toBe(115001)
        ->and(MoneyMath::toMinor(MoneyMath::of('1150.004', 'BDT')))->toBe(115000)
        ->and(MoneyMath::toMinor(MoneyMath::of('5.99', 'USD')))->toBe(599);
});

it('keeps four decimal places for intermediate maths', function () {
    $vat = MoneyMath::percentOf(MoneyMath::of('999.00', 'BDT'), '15');
    expect(MoneyMath::toDecimalString($vat))->toBe('149.8500');
});

it('round-trips minor units', function () {
    expect(MoneyMath::toDecimalString(MoneyMath::fromMinor(79000, 'BDT')))->toBe('790.0000')
        ->and(MoneyMath::toApi(MoneyMath::fromMinor(599, 'USD')))->toBe(['amount_minor' => 599, 'currency' => 'USD']);
});

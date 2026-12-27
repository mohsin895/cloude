<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $enabled = config('nelsis.money.enabled_currencies');

        $currencies = array_map(fn (array $c) => [
            'code' => $c[0], 'name' => $c[1], 'minor_unit' => $c[2], 'symbol' => $c[3],
            'enabled' => in_array($c[0], $enabled, true), 'created_at' => $now, 'updated_at' => $now,
        ], require __DIR__.'/data/currencies.php');
        DB::table('currencies')->upsert($currencies, ['code'], ['name', 'minor_unit', 'symbol', 'enabled', 'updated_at']);

        $defaults = ['BD' => 'BDT', 'US' => 'USD'];
        $countries = array_map(fn (array $c) => [
            'code' => $c[0], 'alpha3' => $c[1], 'name' => $c[2], 'default_currency' => $defaults[$c[0]] ?? null,
            'sanctioned' => false, 'created_at' => $now, 'updated_at' => $now,
        ], require __DIR__.'/data/countries.php');
        // `sanctioned` is maintained by compliance staff and is not overwritten on re-seed.
        DB::table('countries')->upsert($countries, ['code'], ['alpha3', 'name', 'updated_at']);
    }
}

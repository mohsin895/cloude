<?php

declare(strict_types=1);

namespace App\Modules\Domains\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every domain is a service, and a service needs a product and plan. Domains are priced per TLD, so
 * this internal product and plan carry no prices; they are created on first use and kept hidden from
 * the catalogue (an existing domain product is reused).
 */
final class DomainProduct
{
    /** @return object{id:string, product_id:string, name:string} */
    public static function plan(): object
    {
        $existing = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where('p.kind', 'domain')
            ->orderByRaw("pl.slug = 'registration' desc")->orderBy('pl.sort')->first(['pl.id', 'pl.product_id', 'pl.name']);
        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () {
            $now = now();
            $productId = DB::table('products')->where('kind', 'domain')->value('id');
            if (! $productId) {
                $groupId = DB::table('product_groups')->where('slug', 'domains')->value('id');
                if (! $groupId) {
                    $groupId = strtolower((string) Str::ulid());
                    DB::table('product_groups')->insert(['id' => $groupId, 'slug' => 'domains', 'name' => 'Domains', 'visible' => false, 'sort' => 900, 'created_at' => $now, 'updated_at' => $now]);
                }
                $productId = strtolower((string) Str::ulid());
                DB::table('products')->insert(['id' => $productId, 'product_group_id' => $groupId, 'slug' => 'domain-registration', 'name' => 'Domain registration',
                    'kind' => 'domain', 'summary' => 'Domain names, priced per extension.', 'status' => 'active', 'visibility' => 'hidden', 'created_at' => $now, 'updated_at' => $now]);
            }
            $planId = strtolower((string) Str::ulid());
            DB::table('plans')->insert(['id' => $planId, 'product_id' => $productId, 'slug' => 'registration', 'name' => 'Domain registration', 'specs' => '[]', 'features' => '[]',
                'status' => 'active', 'visibility' => 'hidden', 'created_at' => $now, 'updated_at' => $now]);

            return (object) ['id' => $planId, 'product_id' => $productId, 'name' => 'Domain registration'];
        });
    }
}

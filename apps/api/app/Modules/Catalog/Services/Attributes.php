<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Typed package attributes. Definitions (catalog_attributes) belong to an attribute set; each plan
 * stores one value per definition. Values are presented as text for display and as numbers where
 * they can be compared, filtered or used for recommendations.
 */
final class Attributes
{
    /** The attribute sets the catalog understands, with the product types they describe. */
    public const SETS = [
        'hosting' => 'Hosting (shared, WordPress, cloud, reseller, business)',
        'server' => 'Servers (VPS, VDS, dedicated)',
        'gpu' => 'GPU servers',
        'email' => 'Business email',
        'ssl' => 'SSL certificates',
        'backup' => 'Backup',
        'cdn' => 'CDN',
        'generic' => 'Other products',
    ];

    /** @return Collection<int, \stdClass> */
    public function definitions(string $set): Collection
    {
        return DB::table('catalog_attributes')->where('attribute_set', $set)->orderBy('sort')->orderBy('label')->get()
            ->map(function ($d) {
                $d->options = $d->options ? json_decode($d->options, true) : null;

                return $d;
            });
    }

    /**
     * @param  list<string>  $planIds
     * @return array<string, list<array{key:string, label:string, unit:?string, data_type:string, value:string, number:float|null, unlimited:bool, bool:?bool, list:?array, highlight:bool, comparable:bool, filterable:bool}>>
     */
    public function forPlans(array $planIds): array
    {
        if ($planIds === []) {
            return [];
        }
        $rows = DB::table('plan_attribute_values as v')->join('catalog_attributes as a', 'a.id', '=', 'v.catalog_attribute_id')
            ->whereIn('v.plan_id', $planIds)->orderBy('a.sort')->orderBy('a.label')
            ->get(['v.*', 'a.key', 'a.label', 'a.unit', 'a.data_type', 'a.highlight', 'a.comparable', 'a.filterable']);
        $out = [];
        foreach ($rows as $r) {
            $out[$r->plan_id][] = $this->present($r);
        }

        return $out;
    }

    /** @return array{key:string, label:string, unit:?string, data_type:string, value:string, number:float|null, unlimited:bool, bool:?bool, list:?array, highlight:bool, comparable:bool, filterable:bool} */
    public function present(object $r): array
    {
        $list = $r->value_list ? json_decode((string) $r->value_list, true) : null;
        $number = $r->value_number !== null ? (float) $r->value_number : null;
        $value = match (true) {
            (bool) $r->unlimited => 'Unlimited',
            $r->display !== null && $r->display !== '' => (string) $r->display,
            in_array($r->data_type, ['integer', 'decimal'], true) && $number !== null => self::number($number).($r->unit ? ' '.$r->unit : ''),
            $r->data_type === 'boolean' => $r->value_bool ? 'Included' : 'Not included',
            $r->data_type === 'list' => implode(', ', $list ?? []),
            default => (string) ($r->value_text ?? ''),
        };

        return [
            'key' => $r->key, 'label' => $r->label, 'unit' => $r->unit, 'data_type' => $r->data_type, 'value' => $value,
            'number' => $r->unlimited ? null : $number, 'unlimited' => (bool) $r->unlimited,
            'bool' => $r->value_bool === null ? null : (bool) $r->value_bool, 'list' => $list,
            'highlight' => (bool) $r->highlight, 'comparable' => (bool) $r->comparable, 'filterable' => (bool) $r->filterable,
        ];
    }

    /**
     * Comparable value for "at least" checks: unlimited counts as infinite.
     *
     * @param  list<array<string, mixed>>  $attrs
     */
    public static function amount(array $attrs, string $key): ?float
    {
        foreach ($attrs as $a) {
            if ($a['key'] === $key) {
                return $a['unlimited'] ? INF : $a['number'];
            }
        }

        return null;
    }

    public static function number(float $n): string
    {
        return fmod($n, 1.0) === 0.0 ? number_format($n, 0, '.', ',') : rtrim(rtrim(number_format($n, 2, '.', ','), '0'), '.');
    }
}

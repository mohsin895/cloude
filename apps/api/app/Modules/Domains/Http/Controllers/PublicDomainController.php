<?php

declare(strict_types=1);

namespace App\Modules\Domains\Http\Controllers;

use App\Core\Http\ApiResponse;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Domains\Models\Tld;
use App\Modules\Domains\Models\TldPrice;
use App\Modules\Domains\Registrar\Registrar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class PublicDomainController
{
    private const SUGGEST = ['.com', '.net', '.org', '.xyz', '.io', '.co', '.online', '.store'];

    public function __construct(private readonly Registrar $registrar) {}

    public function tlds(): JsonResponse
    {
        return ApiResponse::ok($this->activeTlds()->map(fn (Tld $tld) => [
            'tld' => $tld->tld,
            'prices' => $this->tldPriceRows($tld),
            'privacy_available' => $tld->privacy_available,
            'promo' => $tld->prices->contains(fn (TldPrice $p) => $p->promo),
            'manual' => $tld->manual,
        ])->values());
    }

    public function check(Request $request): JsonResponse
    {
        $data = $request->validate(['query' => ['required', 'string', 'max:253']]);
        $q = strtolower(trim($data['query']));
        $q = preg_replace(['#^https?://#', '#/.*$#', '#^www\.#'], '', $q) ?? '';

        if (! preg_match('/^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9.-]{2,})?$/', $q, $m)) {
            return ApiResponse::ok(['results' => [['domain' => $q !== '' ? $q : '(empty)', 'status' => 'invalid', 'premium' => false, 'prices' => []]]]);
        }
        $label = $m[1];
        $ext = $m[2] ?? null;
        $tlds = $this->activeTlds()->keyBy('tld');
        $exts = $ext ? array_values(array_unique([$ext, ...array_slice(self::SUGGEST, 0, 6)])) : self::SUGGEST;
        $exts = array_slice($exts, 0, 8);

        $domains = array_map(fn ($e) => $label.$e, $exts);
        $online = array_values(array_filter($domains, fn ($d, $i) => ($t = $tlds->get($exts[$i])) && ! $t->manual, ARRAY_FILTER_USE_BOTH));
        $answers = $online ? $this->registrar->checkAvailability($online) : [];

        $results = [];
        foreach ($exts as $i => $e) {
            $domain = $domains[$i];
            $answer = $answers[$domain] ?? ['status' => 'unknown', 'premium' => false];
            $tld = $tlds->get($e);
            // Premium names are priced by the registry; never show the standard price for them.
            $prices = $answer['status'] === 'available' && $tld && ! $answer['premium']
                ? $tld->prices->where('action', 'register')->where('years', 1)
                    ->map(fn (TldPrice $p) => ['currency' => $p->currency, 'register_minor' => MoneyMath::toMinor($p->amount)])->values()->all()
                : [];
            $results[] = ['domain' => $domain, 'status' => $answer['status'], 'premium' => $answer['premium'], 'prices' => $prices];
        }

        return ApiResponse::ok(['results' => $results], ['registrar' => $this->registrar->name()]);
    }

    public function transferCheck(Request $request): JsonResponse
    {
        $data = $request->validate(['domain' => ['required', 'string', 'max:253']]);
        $d = strtolower(trim($data['domain']));

        if (! preg_match('/^[a-z0-9-]+(\.[a-z0-9-]{2,})+$/', $d)) {
            return ApiResponse::ok(['domain' => $d, 'eligible' => false, 'reasons' => ['Enter a full domain name such as example.com.'], 'prices' => []]);
        }
        $tld = $this->activeTlds()->sortByDesc(fn (Tld $t) => strlen($t->tld))->first(fn (Tld $t) => str_ends_with($d, $t->tld));
        if (! $tld || $tld->manual) {
            return ApiResponse::ok(['domain' => $d, 'eligible' => false, 'reasons' => ['This extension cannot be transferred online. Contact support and we will handle it manually.'], 'prices' => []]);
        }

        $answer = $this->registrar->checkTransfer($d);
        $prices = $tld->prices->where('action', 'transfer')->where('years', 1)
            ->map(fn (TldPrice $p) => ['currency' => $p->currency, 'transfer_minor' => MoneyMath::toMinor($p->amount)])->values()->all();

        if ($answer['eligible'] === null) {
            return ApiResponse::ok(['domain' => $d, 'eligible' => false, 'reasons' => [
                'Transfer eligibility cannot be checked online yet. Our team verifies it with the registry after you submit the transfer.',
                'Unlock the domain at your current registrar and get the authorization (EPP) code before you start.',
            ], 'prices' => $prices]);
        }

        return ApiResponse::ok(['domain' => $d, 'eligible' => $answer['eligible'], 'reasons' => $answer['reasons'], 'prices' => $answer['eligible'] ? $prices : []]);
    }

    /** @return Collection<int, Tld> */
    private function activeTlds(): Collection
    {
        return Tld::query()->where('active', true)
            ->with(['prices' => fn ($q) => $q->whereIn('currency', config('nelsis.money.enabled_currencies'))])
            ->orderBy('sort')->orderBy('tld')->get();
    }

    /** @return list<array{currency:string, register_minor:int|null, renew_minor:int|null, transfer_minor:int|null}> */
    private function tldPriceRows(Tld $tld): array
    {
        $rows = [];
        $currencies = $tld->prices->pluck('currency')->unique()->values()->all() ?: [config('nelsis.money.default_currency')];
        foreach ($currencies as $currency) {
            $find = fn (string $action) => $tld->prices->first(fn (TldPrice $p) => $p->currency === $currency && $p->action === $action && $p->years === 1);
            $minor = fn (?TldPrice $p) => $p ? MoneyMath::toMinor($p->amount) : null;
            $rows[] = ['currency' => $currency, 'register_minor' => $minor($find('register')), 'renew_minor' => $minor($find('renew')), 'transfer_minor' => $minor($find('transfer'))];
        }

        return $rows;
    }
}

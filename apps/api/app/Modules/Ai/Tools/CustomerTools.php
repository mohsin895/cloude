<?php

declare(strict_types=1);

namespace App\Modules\Ai\Tools;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Ai\Services\AiContext;
use App\Modules\Catalog\Services\CatalogSearch;
use App\Modules\Pricing\Services\PriceBook;
use Illuminate\Support\Facades\DB;

/** Tools for customers. Every query is filtered by the organisation of the signed-in member, taken from the session and never from the model. */
final class CustomerTools
{
    public static function money(int|string|null $minor, string $cur): ?string
    {
        return $minor === null ? null : MoneyMath::toProviderDecimal(MoneyMath::fromMinor((int) $minor, $cur)).' '.$cur;
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private static function planCard(array $p, string $cur): array
    {
        return ['plan_id' => $p['id'], 'name' => $p['name'], 'product' => $p['product']['name'], 'availability' => $p['availability'],
            'from_price_per_month' => self::money($p['price']['monthly_equivalent_minor'] ?? null, $cur), 'billed_as' => isset($p['price']) ? self::money($p['price']['amount_minor'], $cur).' per '.$p['price']['cycle'] : null,
            'specs' => array_slice(array_map(fn ($a) => $a['label'].': '.$a['value'], $p['attributes']), 0, 8)];
    }

    /** @return list<AiTool> */
    public static function all(): array
    {
        $cur = ['type' => 'string', 'description' => '3-letter currency code, e.g. BDT or USD'];
        $set = ['type' => 'string', 'enum' => ['hosting', 'server', 'gpu', 'email'], 'description' => 'Product family'];

        return [
            new AiTool('kb_search', 'Search the public knowledge base (articles, FAQs, troubleshooting guides). Returns titles, summaries and an excerpt of the best matches. Use it before answering how-to or troubleshooting questions.',
                ['customer', 'admin', 'infra'], ['type' => 'object', 'properties' => ['query' => ['type' => 'string'], 'kind' => ['type' => 'string', 'enum' => ['article', 'troubleshooting']]], 'required' => ['query']],
                ['query' => ['required', 'string', 'min:2', 'max:120'], 'kind' => ['sometimes', 'nullable', 'in:article,troubleshooting']],
                function (array $a): array {
                    $rows = DB::table('kb_articles as a')->join('kb_categories as c', 'c.id', '=', 'a.kb_category_id')->where('a.status', 'published')
                        ->whereRaw("a.search @@ websearch_to_tsquery('english', ?)", [$a['query']])->when($a['kind'] ?? null, fn ($q, $k) => $q->where('a.kind', $k))
                        ->selectRaw("a.slug, a.title, a.summary, a.kind, c.name as category, left(a.body_md, 900) as excerpt, ts_rank(a.search, websearch_to_tsquery('english', ?)) as rank", [$a['query']])
                        ->orderByDesc('rank')->limit(4)->get();

                    return ['matches' => $rows->map(fn ($r) => ['slug' => $r->slug, 'title' => $r->title, 'kind' => $r->kind, 'category' => $r->category, 'summary' => $r->summary, 'excerpt' => $r->excerpt, 'url_path' => '/knowledge-base/'.$r->slug])->all(),
                        'note' => $rows->isEmpty() ? 'No published article matches this query.' : 'Cite the article titles you rely on.', '_sources' => $rows->pluck('slug')->all()];
                }),

            new AiTool('search_plans', 'Search the public product catalog for plans by words and an optional maximum monthly budget. Returns plan ids, names, specs and list prices.',
                ['customer'], ['type' => 'object', 'properties' => ['set' => $set, 'query' => ['type' => 'string'], 'max_monthly' => ['type' => 'number', 'description' => 'Maximum monthly price in the currency'], 'currency' => $cur], 'required' => ['currency']],
                ['set' => ['sometimes', 'nullable', 'in:hosting,server,gpu,email'], 'query' => ['sometimes', 'nullable', 'string', 'max:120'], 'max_monthly' => ['sometimes', 'nullable', 'numeric', 'min:0'], 'currency' => ['required', 'alpha', 'size:3']],
                function (array $a): array {
                    $cur = strtoupper($a['currency']);
                    $max = isset($a['max_monthly']) ? MoneyMath::toMinor(MoneyMath::of((string) $a['max_monthly'], $cur)) : null;
                    $plans = app(CatalogSearch::class)->search((string) ($a['query'] ?? ''), $a['set'] ?? null, [], $max, $cur, null, 'price');

                    return ['plans' => array_map(fn ($p) => self::planCard($p, $cur), array_slice($plans, 0, 8)), 'count' => count($plans), 'note' => 'Prices are list prices; tax is calculated at checkout from the billing country.'];
                }),

            new AiTool('recommend_plans', 'Recommend the cheapest listed plan that meets stated needs (the same engine as the website recommender). Needs by family: hosting: websites, storage_gb, databases, email_accounts, ram_gb, cpu; server: vcpu, ram_gb, storage_gb, bandwidth_tb, ipv4; gpu: gpu_count, vram_gb, vcpu, ram_gb, storage_gb; email: mailboxes, storage_gb, domains.',
                ['customer'], ['type' => 'object', 'properties' => ['set' => $set, 'needs' => ['type' => 'object', 'additionalProperties' => ['type' => 'number']], 'max_monthly' => ['type' => 'number'], 'currency' => $cur], 'required' => ['set', 'needs', 'currency']],
                ['set' => ['required', 'in:hosting,server,gpu,email'], 'needs' => ['required', 'array', 'min:1', 'max:8'], 'needs.*' => ['numeric', 'min:0', 'max:100000'], 'max_monthly' => ['sometimes', 'nullable', 'numeric', 'min:0'], 'currency' => ['required', 'alpha', 'size:3']],
                function (array $a): array {
                    $cur = strtoupper($a['currency']);
                    $max = isset($a['max_monthly']) ? MoneyMath::toMinor(MoneyMath::of((string) $a['max_monthly'], $cur)) : null;
                    $r = app(CatalogSearch::class)->recommend($a['set'], $a['needs'], $cur, $max, null);

                    return ['match' => $r['match'], 'recommended' => $r['recommended'] ? self::planCard($r['recommended'], $cur) + ['why' => $r['recommended']['reasons']] : null,
                        'alternatives' => array_map(fn ($p) => self::planCard($p, $cur) + ['gaps' => array_map(fn ($g) => $g['label'].': wanted '.$g['wanted'].', plan has '.($g['has'] ?? 'unknown'), $p['gaps'] ?? [])], $r['alternatives']), 'message' => $r['message'] ?? null];
                }),

            new AiTool('explain_price', 'List every billing cycle price of one plan (with setup fee and the regular price when discounted) so the price can be explained. Use plan ids from search_plans or recommend_plans.',
                ['customer'], ['type' => 'object', 'properties' => ['plan_id' => ['type' => 'string'], 'currency' => $cur], 'required' => ['plan_id', 'currency']],
                ['plan_id' => ['required', 'regex:/^[0-9a-z]{26}$/'], 'currency' => ['required', 'alpha', 'size:3']],
                function (array $a): array {
                    $cur = strtoupper($a['currency']);
                    $plan = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where('pl.id', $a['plan_id'])->where('pl.status', 'active')->where('pl.visibility', 'public')->first(['pl.name', 'p.name as product']);
                    abort_if($plan === null, 404);
                    $book = app(PriceBook::class);
                    $months = $book->cycles();
                    $out = [];
                    foreach ($book->planPrices([$a['plan_id']])[$a['plan_id']] ?? [] as $key => $row) {
                        [$cycle, $c] = explode('|', $key);
                        if ($c !== $cur) {
                            continue;
                        }
                        $minor = MoneyMath::toMinor(MoneyMath::of((string) $row->amount, $c));
                        $out[] = ['cycle' => $cycle, 'price' => self::money($minor, $c), 'per_month_equivalent' => self::money($book->monthlyEquivalent($minor, $cycle), $c),
                            'setup_fee' => $row->setup_fee && (float) $row->setup_fee > 0 ? self::money(MoneyMath::toMinor(MoneyMath::of((string) $row->setup_fee, $c)), $c) : null,
                            'regular_price' => $row->regular_amount ? self::money(MoneyMath::toMinor(MoneyMath::of((string) $row->regular_amount, $c)), $c) : null, 'label' => $row->label, 'months' => $months[$cycle] ?? null];
                    }

                    return ['plan' => $plan->product.' '.$plan->name, 'currency' => $cur, 'cycles' => $out, 'note' => $out ? 'List prices before tax, which is calculated at checkout from the billing country. Longer cycles usually lower the monthly equivalent.' : 'No price is listed in this currency.'];
                }),

            new AiTool('my_services', "List this organisation's services with status, plan and next renewal.", ['customer'], ['type' => 'object', 'properties' => new \stdClass],
                [], function (array $a, AiContext $ctx): array {
                    $rows = DB::table('services as s')->join('plans as pl', 'pl.id', '=', 's.plan_id')->join('products as p', 'p.id', '=', 's.product_id')->leftJoin('subscriptions as sub', 'sub.service_id', '=', 's.id')
                        ->where('s.organization_id', $ctx->organizationId)->whereNotIn('s.status', ['terminated', 'cancelled'])->orderBy('s.created_at')->limit(30)
                        ->get(['s.id', 's.label', 's.status', 'p.name as product', 'pl.name as plan', 'sub.status as sub_status', 'sub.cycle', 'sub.amount', 'sub.currency', 'sub.current_period_end', 'sub.auto_renew']);

                    return ['services' => $rows->map(fn ($r) => ['service_id' => $r->id, 'label' => $r->label, 'product' => $r->product, 'plan' => $r->plan, 'status' => $r->status, 'billing_status' => $r->sub_status,
                        'price' => $r->amount !== null ? MoneyMath::toProviderDecimal(MoneyMath::of((string) $r->amount, $r->currency)).' '.$r->currency.' per '.$r->cycle : null, 'renews_or_ends' => $r->current_period_end, 'auto_renew' => $r->auto_renew])->all()];
                }, 'services.view'),

            new AiTool('billing_summary', 'Unpaid invoices and upcoming renewals for this organisation.', ['customer'], ['type' => 'object', 'properties' => new \stdClass], [],
                function (array $a, AiContext $ctx): array {
                    $inv = DB::table('invoices')->where('organization_id', $ctx->organizationId)->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])->orderBy('due_at')->limit(15)->get(['number', 'status', 'currency', 'total', 'amount_paid', 'due_at']);
                    $subs = DB::table('subscriptions as s')->join('services as sv', 'sv.id', '=', 's.service_id')->where('s.organization_id', $ctx->organizationId)->whereIn('s.status', ['active', 'past_due', 'trialing'])
                        ->orderBy('s.next_due_at')->limit(15)->get(['sv.label', 's.status', 's.cycle', 's.amount', 's.currency', 's.next_due_at', 's.auto_renew']);
                    $fmt = fn ($v, $c) => MoneyMath::toProviderDecimal(MoneyMath::of((string) $v, $c)).' '.$c;

                    return ['unpaid_invoices' => $inv->map(fn ($i) => ['number' => $i->number, 'status' => $i->status, 'total' => $fmt($i->total, $i->currency), 'paid' => $fmt($i->amount_paid, $i->currency), 'due' => $i->due_at])->all(),
                        'upcoming_renewals' => $subs->map(fn ($s) => ['service' => $s->label, 'status' => $s->status, 'amount' => $fmt($s->amount, $s->currency), 'cycle' => $s->cycle, 'next_due' => $s->next_due_at, 'auto_renew' => $s->auto_renew])->all()];
                }, 'billing.view'),

            new AiTool('explain_invoice', 'Show one invoice of this organisation with its lines, tax and payments so it can be explained.', ['customer'],
                ['type' => 'object', 'properties' => ['number' => ['type' => 'string']], 'required' => ['number']], ['number' => ['required', 'string', 'max:40']],
                function (array $a, AiContext $ctx): array {
                    $i = DB::table('invoices')->where('organization_id', $ctx->organizationId)->where('number', $a['number'])->whereNotIn('status', ['draft'])->first();
                    abort_if($i === null, 404);
                    $c = $i->currency;
                    $fmt = fn ($v) => MoneyMath::toProviderDecimal(MoneyMath::of((string) $v, $c)).' '.$c;
                    $lines = DB::table('invoice_lines')->where('invoice_id', $i->id)->orderBy('created_at')->get(['description', 'quantity', 'unit_amount', 'tax_name', 'tax_rate_percent', 'tax_amount', 'total', 'kind', 'period_start', 'period_end']);

                    return ['number' => $i->number, 'status' => $i->status, 'kind' => $i->kind, 'issued' => $i->issued_at, 'due' => $i->due_at, 'subtotal' => $fmt($i->subtotal), 'tax' => $fmt($i->tax_total), 'total' => $fmt($i->total),
                        'paid' => $fmt($i->amount_paid), 'credited' => $fmt($i->amount_credited), 'balance_due' => $fmt(max(0, (float) $i->total - (float) $i->amount_paid - (float) $i->amount_credited)),
                        'lines' => $lines->map(fn ($l) => ['description' => $l->description, 'quantity' => (float) $l->quantity, 'unit' => $fmt($l->unit_amount), 'tax' => $l->tax_name ? $l->tax_name.' '.(float) $l->tax_rate_percent.'%' : null, 'total' => $fmt($l->total), 'period' => $l->period_start ? $l->period_start.' to '.$l->period_end : null])->all()];
                }, 'billing.view'),

            new AiTool('server_usage', "Resource usage of one of this organisation's servers over recent days (CPU, memory, disk) from monitoring samples, with a plain right-sizing signal.", ['customer'],
                ['type' => 'object', 'properties' => ['server_id' => ['type' => 'string'], 'days' => ['type' => 'integer']], 'required' => ['server_id']], ['server_id' => ['required', 'regex:/^[0-9a-z]{26}$/'], 'days' => ['sometimes', 'integer', 'min:1', 'max:30']],
                function (array $a, AiContext $ctx): array {
                    $sv = DB::table('servers')->where('id', $a['server_id'])->where('organization_id', $ctx->organizationId)->first(['id', 'hostname', 'vcpu', 'ram_mb', 'disk_gb', 'status']);
                    abort_if($sv === null, 404);

                    return ['server' => ['hostname' => $sv->hostname, 'vcpu' => $sv->vcpu, 'ram_mb' => $sv->ram_mb, 'disk_gb' => $sv->disk_gb, 'status' => $sv->status]] + UsageStats::summary($sv->id, (int) ($a['days'] ?? 7), (int) $sv->disk_gb);
                }, 'services.view'),

            new AiTool('list_departments', 'Support departments and categories a ticket can be filed under.', ['customer'], ['type' => 'object', 'properties' => new \stdClass], [],
                fn () => ['departments' => DB::table('support_departments')->where('active', true)->orderBy('sort')->get(['id', 'slug', 'name'])->map(fn ($d) => (array) $d)->all()], 'support.view'),

            new AiTool('draft_ticket', 'Prepare a support ticket for the customer to review and submit. It does NOT create the ticket: the customer sees the draft and must confirm. Use after the knowledge base did not solve the problem. Write the message as the customer, with the facts gathered in the conversation (never include passwords or keys).', ['customer'],
                ['type' => 'object', 'properties' => ['department_id' => ['type' => 'string'], 'subject' => ['type' => 'string'], 'message' => ['type' => 'string'], 'priority' => ['type' => 'string', 'enum' => ['low', 'normal', 'high', 'urgent']], 'service_id' => ['type' => 'string']], 'required' => ['department_id', 'subject', 'message']],
                ['department_id' => ['required', 'regex:/^[0-9a-z]{26}$/'], 'subject' => ['required', 'string', 'min:4', 'max:200'], 'message' => ['required', 'string', 'min:10', 'max:6000'], 'priority' => ['sometimes', 'in:low,normal,high,urgent'], 'service_id' => ['sometimes', 'nullable', 'regex:/^[0-9a-z]{26}$/']],
                function (array $a, AiContext $ctx): array {
                    $dept = DB::table('support_departments')->where('id', $a['department_id'])->where('active', true)->value('name') ?? abort(422, 'Unknown department.');
                    if (! empty($a['service_id'])) {
                        abort_unless(DB::table('services')->where('id', $a['service_id'])->where('organization_id', $ctx->organizationId)->exists(), 422, 'That service is not in this organisation.');
                    }
                    $a['priority'] = $a['priority'] ?? 'normal';

                    return ['summary' => "Open a {$a['priority']}-priority ticket in {$dept}: {$a['subject']}", 'params' => $a, 'department' => $dept];
                }, 'support.manage', 'proposal', 'ticket.create'),
        ];
    }
}

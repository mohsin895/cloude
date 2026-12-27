<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Catalog\Models\QuoteRequest;
use App\Modules\Catalog\Notifications\QuoteReady;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

/** Staff review of custom configuration and enterprise pricing requests. Requires quotes.manage. */
final class QuoteRequestAdminController
{
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(['new', 'reviewing', 'quoted', 'accepted', 'declined', 'expired', 'withdrawn', 'open'])], 'search' => ['nullable', 'string', 'max:100']]);
        $rows = DB::table('quote_requests as q')->leftJoin('products as p', 'p.id', '=', 'q.product_id')->leftJoin('plans as pl', 'pl.id', '=', 'q.plan_id')->leftJoin('organizations as o', 'o.id', '=', 'q.organization_id')
            ->when($f['status'] ?? null, fn ($q, $s) => $s === 'open' ? $q->whereIn('q.status', ['new', 'reviewing']) : $q->where('q.status', $s))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('q.number', 'ilike', '%'.addcslashes($s, '%_').'%')->orWhere('q.contact_email', 'ilike', '%'.addcslashes($s, '%_').'%')->orWhere('q.company', 'ilike', '%'.addcslashes($s, '%_').'%')))
            ->orderByRaw("q.status in ('new','reviewing') desc")->orderByDesc('q.created_at')
            ->paginate(25, ['q.id', 'q.number', 'q.status', 'q.contact_name', 'q.contact_email', 'q.company', 'q.currency', 'q.created_at', 'q.valid_until', 'p.name as product', 'pl.name as plan', 'o.name as organization']);

        return ApiResponse::ok($rows);
    }

    public function show(string $quote): JsonResponse
    {
        $q = QuoteRequest::query()->findOrFail($quote);

        return ApiResponse::ok($q->toArray() + [
            'product' => $q->product_id ? DB::table('products')->where('id', $q->product_id)->first(['id', 'name', 'slug']) : null,
            'plan' => $q->plan_id ? DB::table('plans')->where('id', $q->plan_id)->first(['id', 'name', 'slug']) : null,
            'organization' => $q->organization_id ? DB::table('organizations')->where('id', $q->organization_id)->first(['id', 'name']) : null,
        ]);
    }

    public function update(Request $request, string $quote): JsonResponse
    {
        $q = QuoteRequest::query()->findOrFail($quote);
        $data = $request->validate(['status' => ['required', Rule::in(['reviewing', 'declined', 'expired'])]]);
        if (in_array($q->status, ['accepted', 'withdrawn'], true)) {
            throw ApiException::make('quote.closed', 'This request is closed.', 409);
        }
        $q->update($data);

        return $this->show($quote);
    }

    /** Sends a priced quote to the contact. The quote is valid until the date given. */
    public function respond(Request $request, string $quote): JsonResponse
    {
        $q = QuoteRequest::query()->findOrFail($quote);
        if (in_array($q->status, ['accepted', 'withdrawn', 'declined'], true)) {
            throw ApiException::make('quote.closed', 'This request is closed.', 409);
        }
        $data = $request->validate([
            'currency' => ['required', Rule::in((array) config('nelsis.money.enabled_currencies'))],
            'quoted_recurring' => ['required', 'string', CatalogAdminController::MONEY],
            'quoted_setup' => ['nullable', 'string', CatalogAdminController::MONEY],
            'quoted_cycle' => ['required', 'string', 'exists:billing_cycles,code'],
            'quoted_terms' => ['required', 'string', 'min:10', 'max:5000'],
            'valid_until' => ['required', 'date', 'after:now', 'before:+1 year'],
        ]);
        $q->update(array_merge($data, ['quoted_setup' => $data['quoted_setup'] ?? '0', 'status' => 'quoted', 'quoted_by' => $request->user()?->getKey(), 'quoted_at' => now()]));
        Notification::route('mail', $q->contact_email)->notify(new QuoteReady($q->fresh()));

        return $this->show($quote);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Portal\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Shared list behaviour for portal endpoints: search, whitelisted sorting, bounded pagination and CSV
 * export (`?format=csv`, same filters, up to 10 000 rows, streamed).
 */
final class ListQuery
{
    public const CSV_LIMIT = 10000;

    public static function perPage(Request $request): int
    {
        return max(1, min((int) config('nelsis.api.max_page_size', 100), (int) $request->query('per_page', (string) config('nelsis.api.page_size', 25))));
    }

    /**
     * `?sort=field` ascending, `?sort=-field` descending; only whitelisted fields (public name => column).
     *
     * @param  array<string, string|Expression>  $allowed  public name => column or SQL expression
     */
    public static function sort(Builder|QueryBuilder $query, Request $request, array $allowed, string $default): void
    {
        $sort = (string) $request->query('sort', $default);
        $desc = str_starts_with($sort, '-');
        $field = ltrim($sort, '-');
        if (! isset($allowed[$field])) {
            throw ApiException::make('validation.failed', 'Unsupported sort field.', 422, ['errors' => ['sort' => ['Allowed: '.implode(', ', array_keys($allowed)).'.']]]);
        }
        $query->orderBy($allowed[$field], $desc ? 'desc' : 'asc');
    }

    /** Case-insensitive "contains" search; % and _ in the term are matched literally. */
    public static function like(string $term): string
    {
        return '%'.addcslashes(trim($term), '%_\\').'%';
    }

    public static function wantsCsv(Request $request): bool
    {
        return $request->query('format') === 'csv';
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<array<int, scalar|null>>  $rows
     */
    public static function csv(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        return new StreamedResponse(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so spreadsheet apps detect the encoding
            fputcsv($out, $headers, escape: '');
            foreach ($rows as $row) {
                // Neutralise spreadsheet formula injection in text cells.
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v, $row), escape: '');
            }
            fclose($out);
        }, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'-'.now()->format('Ymd-His').'.csv"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** Decimal string at the currency's precision, for exports (e.g. "1150.0000" BDT → "1150.00"). */
    public static function decimal(?string $amount, ?string $currency): string
    {
        if ($amount === null || $currency === null) {
            return '';
        }

        return (string) MoneyMath::rounded(MoneyMath::of($amount, $currency))->getAmount();
    }

    /** Decimal string (e.g. "1150.0000") → integer minor units for `currency`, without floats. */
    public static function minor(?string $amount, string $currency): ?int
    {
        return $amount === null ? null : MoneyMath::toMinor(MoneyMath::of($amount, $currency));
    }
}

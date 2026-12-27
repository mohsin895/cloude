<?php

declare(strict_types=1);

namespace App\Modules\Portal\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Portal\Services\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Business email: mail domains with their DNS authentication status (SPF, DKIM, DMARC), mailboxes and
 * storage. Mailbox creation and password changes run on the mail platform and arrive with its adapter.
 */
final class EmailController
{
    public function domains(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $rows = DB::table('mail_domains as md')->join('services as s', 's.id', '=', 'md.service_id')
            ->where('md.organization_id', $ctx->organization->id)->where('s.organization_id', $ctx->organization->id)
            ->orderBy('md.domain')
            ->get(['md.id', 'md.domain', 'md.service_id', 's.status', 'md.spf_status', 'md.dkim_status', 'md.dmarc_status', 'md.verified_at']);

        $boxes = DB::table('mailboxes')->whereIn('mail_domain_id', $rows->pluck('id'))
            ->groupBy('mail_domain_id')->selectRaw('mail_domain_id, count(*) as n, sum(quota_mb) as quota')->get()->keyBy('mail_domain_id');
        $used = self::latestUsage($rows->pluck('service_id')->all(), 'storage_used_mb');

        return ApiResponse::ok($rows->map(fn ($d) => [
            'id' => $d->id, 'domain' => $d->domain, 'service_id' => $d->service_id, 'service_status' => $d->status,
            'dns' => ['spf' => $d->spf_status, 'dkim' => $d->dkim_status, 'dmarc' => $d->dmarc_status],
            'mailboxes' => (int) ($boxes[$d->id]->n ?? 0), 'quota_mb' => (int) ($boxes[$d->id]->quota ?? 0),
            'used_mb' => isset($used[$d->service_id]) ? (int) round($used[$d->service_id]) : null,
        ]));
    }

    public function mailboxes(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $d = DB::table('mail_domains')->where(['organization_id' => $ctx->organization->id, 'id' => $domain])->first()
            ?? throw ApiException::make('email.domain_not_found', 'Mail domain not found.', 404);
        $search = (string) $request->query('search', '');

        $page = DB::table('mailboxes')->where('mail_domain_id', $d->id)
            ->when($search !== '', fn ($q) => $q->where('local_part', 'ilike', ListQuery::like($search)))
            ->orderBy('local_part')->paginate(ListQuery::perPage($request))
            ->through(fn ($m) => ['id' => $m->id, 'address' => $m->local_part.'@'.$d->domain, 'quota_mb' => (int) $m->quota_mb, 'status' => $m->status]);

        return ApiResponse::ok($page, ['domain' => ['id' => $d->id, 'domain' => $d->domain]]);
    }

    /** @param list<string> $serviceIds @return array<string, float> latest sample per service */
    public static function latestUsage(array $serviceIds, string $metric): array
    {
        if ($serviceIds === []) {
            return [];
        }

        return DB::table('usage_samples')->whereIn('service_id', $serviceIds)->where('metric', $metric)
            ->where('sampled_at', '>=', now()->subDays(2))
            ->selectRaw('distinct on (service_id) service_id, value')->orderBy('service_id')->orderByDesc('sampled_at')
            ->pluck('value', 'service_id')->map(fn ($v) => (float) $v)->all();
    }
}

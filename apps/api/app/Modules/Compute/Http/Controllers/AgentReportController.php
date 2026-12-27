<?php

declare(strict_types=1);

namespace App\Modules\Compute\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Compute\Services\ComputeAgent;
use App\Modules\Servers\Models\Server;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/v1/agent/report: resource figures pushed by the agent on a customer's own server. The bearer
 * token identifies exactly one server and grants nothing else; the response never carries instructions.
 */
final class AgentReportController
{
    public function __invoke(Request $request, ComputeAgent $agent): JsonResponse
    {
        $token = (string) $request->bearerToken();
        $server = $token !== '' && str_starts_with($token, 'nca_') ? Server::query()->where('agent_token_hash', hash('sha256', $token))->first() : null;
        if (! $server || ! $agent->authenticate($server, $token)) {
            throw ApiException::make('agent.unauthorized', 'Unknown or revoked agent token.', 401);
        }
        $d = $request->validate(['sampled_at' => ['nullable', 'date'], 'cpu_pct' => ['nullable', 'numeric', 'between:0,100'], 'mem_used_mb' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'mem_total_mb' => ['nullable', 'integer', 'min:0', 'max:100000000'], 'disk_used_gb' => ['nullable', 'numeric', 'min:0', 'max:100000000'], 'net_in_bytes' => ['nullable', 'integer', 'min:0'],
            'net_out_bytes' => ['nullable', 'integer', 'min:0'], 'gpus' => ['nullable', 'array', 'max:16'], 'gpus.*.index' => ['required', 'integer', 'between:0,15'], 'gpus.*.utilization_pct' => ['required', 'numeric', 'between:0,100'],
            'gpus.*.vram_used_mb' => ['nullable', 'integer', 'min:0', 'max:10000000'], 'gpus.*.vram_total_mb' => ['nullable', 'integer', 'min:0', 'max:10000000'], 'gpus.*.temperature_c' => ['nullable', 'integer', 'between:0,150'],
            'gpus.*.power_w' => ['nullable', 'integer', 'between:0,5000']]);
        $agent->ingest($server, $d);

        return ApiResponse::ok(['accepted' => true]);
    }
}

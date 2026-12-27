<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Hosting\Services\HostingWebhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/v1/hosting/webhooks/{server}: signed notifications from panel hook scripts. */
final class HostingWebhookController
{
    public function __invoke(Request $request, string $server, HostingWebhooks $webhooks): JsonResponse
    {
        $s = preg_match('/^[0-9a-z]{26}$/', $server) ? HostingServer::query()->whereNot('status', 'disabled')->find($server) : null;
        if (! $s) {
            throw ApiException::make('webhook.unknown', 'Unknown server.', 404);
        }
        $event = $webhooks->receive($s, (string) $request->header('X-Nelsis-Event-Id'), (string) $request->header('X-Nelsis-Timestamp'),
            (string) $request->header('X-Nelsis-Signature'), (string) $request->getContent());

        return ApiResponse::ok(['event' => $event->id, 'status' => $event->status]);
    }
}

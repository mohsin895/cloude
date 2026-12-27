<?php

declare(strict_types=1);

namespace App\Modules\Marketing\Http\Controllers;

use App\Core\Http\ApiResponse;
use App\Modules\Marketing\Models\Lead;
use App\Modules\Marketing\Notifications\NewLeadReceived;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Website contact form (called server-side by Next.js with X-Site-Key). Stores a lead and notifies the
 * configured inbox. Support and abuse topics are turned into tickets by staff triage in a later phase.
 */
final class PublicContactController
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:320'],
            'company' => ['nullable', 'string', 'max:160'],
            'topic' => ['required', 'in:sales,enterprise,support,billing,partnership,abuse'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
            'client_ip' => ['nullable', 'ip'],
            'user_agent' => ['nullable', 'string', 'max:500'],
        ]);

        $lead = Lead::query()->create([
            'reference' => 'NC-'.Str::upper(Str::random(8)),
            'name' => $data['name'],
            'email' => Str::lower($data['email']),
            'company' => $data['company'] ?? null,
            'topic' => $data['topic'],
            'message' => $data['message'],
            'status' => 'new',
            // The site forwards the visitor's IP; the request IP is the website server.
            'source_ip' => $data['client_ip'] ?? $request->ip(),
            'user_agent' => $data['user_agent'] ?? null,
        ]);

        $inbox = in_array($data['topic'], ['support', 'abuse', 'billing'], true)
            ? config('nelsis.notifications.support_email') ?? config('nelsis.notifications.sales_email')
            : config('nelsis.notifications.sales_email');
        if ($inbox) {
            Notification::route('mail', $inbox)->notify(new NewLeadReceived($lead));
        }

        return ApiResponse::accepted(['reference' => $lead->reference]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Status\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Status\Notifications\StatusAnnouncement;
use App\Modules\Status\Services\StatusBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

final class PublicStatusController
{
    public function __construct(private readonly StatusBoard $board) {}

    public function summary(): JsonResponse
    {
        return ApiResponse::ok($this->board->summary());
    }

    public function history(Request $request): JsonResponse
    {
        return ApiResponse::ok($this->board->history(min(365, max(7, (int) $request->query('days', 90)))));
    }

    public function incident(string $incident): JsonResponse
    {
        $i = $this->board->find($incident);
        if (! $i || ! $i->published) {
            throw ApiException::make('status.incident_not_found', 'Incident not found.', 404);
        }

        return ApiResponse::ok($this->board->incident(DB::table('status_incidents')->find($i->id)));
    }

    /** Double opt-in: nothing is sent to an address until its owner follows the confirmation link. */
    public function subscribe(Request $request): JsonResponse
    {
        $d = $request->validate(['email' => ['required', 'email:rfc', 'max:320']]);
        $email = mb_strtolower($d['email']);
        $row = DB::table('status_subscribers')->where('email', $email)->first();
        // The same reply for new, pending and existing addresses, so the form cannot be used to probe who subscribed.
        if (! $row || $row->unsubscribed_at || ! $row->confirmed_at) {
            $confirm = Str::random(48);
            $id = $row->id ?? strtolower((string) Str::ulid());
            $values = ['confirm_token_hash' => hash('sha256', $confirm), 'unsubscribe_token_hash' => hash('sha256', StatusBoard::unsubscribeToken($id)), 'confirmed_at' => null, 'unsubscribed_at' => null, 'signup_ip' => $request->ip(), 'updated_at' => now()];
            $row ? DB::table('status_subscribers')->where('id', $id)->update($values) : DB::table('status_subscribers')->insert($values + ['id' => $id, 'email' => $email, 'created_at' => now()]);
            $base = rtrim((string) config('nelsis.portal_url'), '/');
            Notification::route('mail', $email)->notify(new StatusAnnouncement('Confirm your subscription to Nelsis status updates', 'Confirmation needed',
                'Open this link to confirm: '.$base.'/status/confirm/'.$confirm.'. If you did not ask for this, ignore this message and nothing will be sent.', $base.'/status/unsubscribe/'.StatusBoard::unsubscribeToken($id)));
        }

        return ApiResponse::ok(['message' => 'If this address can be subscribed, a confirmation link is on its way.']);
    }

    public function confirm(string $token): JsonResponse
    {
        $n = DB::table('status_subscribers')->where('confirm_token_hash', hash('sha256', $token))->whereNull('unsubscribed_at')->update(['confirmed_at' => now(), 'updated_at' => now()]);

        return $n ? ApiResponse::ok(['confirmed' => true]) : throw ApiException::make('status.token_invalid', 'This link is not valid.', 404);
    }

    public function unsubscribe(string $token): JsonResponse
    {
        $id = StatusBoard::subscriberFromToken($token) ?? throw ApiException::make('status.token_invalid', 'This link is not valid.', 404);
        DB::table('status_subscribers')->where('id', $id)->update(['unsubscribed_at' => now(), 'updated_at' => now()]);

        return ApiResponse::ok(['unsubscribed' => true]);
    }
}

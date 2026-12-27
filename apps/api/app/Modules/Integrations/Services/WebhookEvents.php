<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Orders\Services\OrderStateMachine;

/** The events customers and staff can subscribe to. This list is what the portal shows and what the API accepts. */
final class WebhookEvents
{
    /** @return array<string, string> event type → what it means */
    public static function all(): array
    {
        $events = ['webhook.test' => 'Sent when you press “Send test event”.'];
        foreach (OrderStateMachine::STATUSES as $s) {
            $events['order.'.$s] = 'An order moved to “'.str_replace('_', ' ', $s).'”.';
        }

        return $events + [
            'invoice.issued' => 'An invoice was issued.',
            'invoice.paid' => 'An invoice was fully paid.',
            'invoice.void' => 'An invoice was voided.',
            'ticket.created' => 'A support ticket was opened.',
        ];
    }

    /** @param  list<string>  $subscribed  event types or a prefix wildcard such as "order.*" or "*" */
    public static function matches(array $subscribed, string $type): bool
    {
        foreach ($subscribed as $s) {
            if ($s === '*' || $s === $type || (str_ends_with($s, '.*') && str_starts_with($type, substr($s, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $events @return list<string> */
    public static function validate(array $events): array
    {
        $all = array_keys(self::all());
        $out = [];
        foreach ($events as $e) {
            $ok = $e === '*' || in_array($e, $all, true) || (str_ends_with($e, '.*') && collect($all)->contains(fn ($x) => str_starts_with($x, substr($e, 0, -1))));
            if (! $ok) {
                throw ApiException::make('webhook.event_unknown', "“{$e}” is not an event you can subscribe to.", 422);
            }
            $out[] = $e;
        }

        return array_values(array_unique($out));
    }
}

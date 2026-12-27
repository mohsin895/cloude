<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Core\Database\AuthModel;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Notifications\SecurityAlert;
use App\Modules\Notifications\Services\Notifier;

final class SecurityNotifier
{
    /** @param array<string, string|int|null> $context */
    public function send(AuthModel $to, string $type, array $context = []): void
    {
        $to->notify(new SecurityAlert($type, $context));

        // Email and the in-app notice are sent above. Customers who chose SMS, push or WhatsApp for security
        // also get the high-risk events there.
        if ($to instanceof User && in_array($type, ['new_device', 'password_changed', 'mfa_disabled', 'mfa_reset', 'recovery_code_used', 'account_locked'], true)) {
            Notifier::quietly(fn (Notifier $n) => $n->send($to, 'security.alert', ['title' => SecurityAlert::TYPES[$type]], only: ['sms', 'push', 'whatsapp']));
        }
    }
}

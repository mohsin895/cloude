<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Channels;

/** The message was not sent for a stated, non-error reason (no verified phone, no device, not configured ...). */
final class SkipDelivery extends \RuntimeException {}

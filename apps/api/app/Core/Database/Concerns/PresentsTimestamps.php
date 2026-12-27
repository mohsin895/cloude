<?php

declare(strict_types=1);

namespace App\Core\Database\Concerns;

use App\Core\Support\Time\TimePresenter;
use DateTimeInterface;

trait PresentsTimestamps
{
    protected function serializeDate(DateTimeInterface $date): string
    {
        return app(TimePresenter::class)->iso($date);
    }
}

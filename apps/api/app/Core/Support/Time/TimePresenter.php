<?php

declare(strict_types=1);

namespace App\Core\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Converts stored UTC instants into the presentation timezone for the current request.
 *
 * Resolution order (ResolveDisplayTimezone middleware): X-Timezone header → authenticated user's
 * timezone → APP_DISPLAY_TIMEZONE → UTC. Invalid identifiers are ignored. Storage is never affected.
 */
final class TimePresenter
{
    private DateTimeZone $zone;

    public function __construct(string $timezone = 'UTC')
    {
        $this->zone = self::validZone($timezone) ?? new DateTimeZone('UTC');
    }

    public static function validZone(?string $timezone): ?DateTimeZone
    {
        if ($timezone === null || $timezone === '' || ! in_array($timezone, DateTimeZone::listIdentifiers(), true) && $timezone !== 'UTC') {
            return null;
        }

        return new DateTimeZone($timezone);
    }

    public function use(string $timezone): bool
    {
        $zone = self::validZone($timezone);
        if ($zone === null) {
            return false;
        }
        $this->zone = $zone;

        return true;
    }

    public function timezone(): string
    {
        return $this->zone->getName();
    }

    /** ISO 8601 with offset in the display timezone, e.g. 2026-12-19T16:30:00+06:00. */
    public function iso(DateTimeInterface $date): string
    {
        return CarbonImmutable::instance($date)->setTimezone($this->zone)->format(DateTimeInterface::ATOM);
    }

    /** ISO 8601 in UTC, for machine fields such as meta.generated_at. */
    public static function utc(?DateTimeInterface $date = null): string
    {
        return CarbonImmutable::instance($date ?? CarbonImmutable::now())->utc()->format('Y-m-d\TH:i:s\Z');
    }
}

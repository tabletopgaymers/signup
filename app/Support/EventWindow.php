<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeZone;

final readonly class EventWindow
{
    private function __construct(public CarbonImmutable $start, public CarbonImmutable $end) {}

    /** Convert each local midnight independently so offset changes cannot shift the exclusive end. */
    public static function fromDates(string $startDate, string $stopDate, string $timezone): self
    {
        $zone = new DateTimeZone($timezone);
        $dayAfterStop = CarbonImmutable::createFromFormat('!Y-m-d', $stopDate, 'UTC')->addDay()->toDateString();

        return new self(
            self::firstMidnight($startDate, $zone),
            self::firstMidnight($dayAfterStop, $zone),
        );
    }

    private static function firstMidnight(string $date, DateTimeZone $zone): CarbonImmutable
    {
        $local = CarbonImmutable::createFromFormat('!Y-m-d', $date, $zone);
        $earliest = $local->utc();
        $wallTime = $date.' 00:00:00';

        // Keep PHP's normalization when the clock skips the requested midnight.
        if ($local->toDateTimeString() !== $wallTime) {
            return $earliest;
        }

        $timestamp = $local->getTimestamp();
        $wallTimestamp = $timestamp + $local->getOffset();

        // A repeated midnight can also use an earlier offset. Look back two days
        // to cover even historical date-line changes and verify each candidate in its zone.
        foreach ($zone->getTransitions($timestamp - 172800, $timestamp) ?: [] as $transition) {
            $candidate = CarbonImmutable::createFromTimestampUTC($wallTimestamp - $transition['offset']);
            if ($candidate < $earliest && $candidate->setTimezone($zone)->toDateTimeString() === $wallTime) {
                $earliest = $candidate;
            }
        }

        return $earliest;
    }
}

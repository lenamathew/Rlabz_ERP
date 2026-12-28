<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Time rules for meetings.scheduled_at.
 *
 * scheduled_at is a DATETIME holding the wall-clock time the meeting was entered
 * with (no zone attached), in config('app.meeting_timezone') — Asia/Kolkata by
 * default — while the application itself runs in UTC. Every "is this meeting
 * past / upcoming / today?" check must therefore compare against the current
 * wall-clock time in the meeting zone, never against now()/time()/date(), which
 * are UTC. Because both sides are 'Y-m-d H:i:s' strings in the same zone, they
 * can be compared directly in SQL or PHP.
 */
class MeetingTime
{
    public static function zone(): string
    {
        return (string) config('app.meeting_timezone', 'Asia/Kolkata');
    }

    /** Current time in the meeting zone. */
    public static function now(): Carbon
    {
        return Carbon::now(self::zone());
    }

    /** Current wall-clock time in the meeting zone, 'Y-m-d H:i:s' (comparable with scheduled_at). */
    public static function nowString(): string
    {
        return self::now()->format('Y-m-d H:i:s');
    }

    /** Today's date in the meeting zone, 'Y-m-d'. */
    public static function todayString(): string
    {
        return self::now()->toDateString();
    }

    public static function todayStartString(): string
    {
        return self::todayString() . ' 00:00:00';
    }

    public static function todayEndString(): string
    {
        return self::todayString() . ' 23:59:59';
    }

    /** A stored scheduled_at value as a Carbon instance in the meeting zone. */
    public static function parse(string $scheduledAt): Carbon
    {
        return Carbon::parse($scheduledAt, self::zone());
    }

    /** True when the meeting's scheduled date/time has been reached or passed. */
    public static function hasPassed(?string $scheduledAt): bool
    {
        if (!$scheduledAt) {
            return false;
        }
        return self::parse($scheduledAt)->lessThanOrEqualTo(self::now());
    }
}

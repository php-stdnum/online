<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Internal;

use DateTimeImmutable;
use DateTimeZone;
use SensitiveParameter;

/**
 * @internal
 *
 * @see https://www.rfc-editor.org/rfc/rfc9110.html#section-5.6.7
 * @see https://www.rfc-editor.org/rfc/rfc9110.html#section-10.2.3
 */
final class RetryAfter
{
    private const array MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /**
     * Retry-After has one value by specification. If an intermediary appends
     * another field or combines them, never shorten a recognizable delay.
     *
     * @param string[] $fields
     */
    public static function longest(#[SensitiveParameter] array $fields, DateTimeImmutable $now): ?int
    {
        $longest = null;
        foreach ($fields as $field) {
            $offset = 0;
            while ($offset < strlen($field)) {
                $end = self::valueEnd($field, $offset);
                $delay = self::seconds(substr($field, $offset, $end - $offset), $now);
                if ($delay !== null) {
                    $longest = max($longest ?? 0, $delay);
                }
                $offset = $end + 1;
            }
        }

        return $longest;
    }

    private static function valueEnd(#[SensitiveParameter] string $field, #[SensitiveParameter] int $offset): int
    {
        // Skip the comma inside an IMF-fixdate or RFC 850 date.
        if (preg_match('/\G[ \t]*[A-Z][a-z]{2,8}, \d\d[ -][A-Z][a-z]{2}[ -]\d/', $field, $match, 0, $offset)) {
            $offset += strlen($match[0]);
        }
        $end = strpos($field, ',', $offset);

        return $end === false ? strlen($field) : $end;
    }

    public static function seconds(#[SensitiveParameter] string $value, DateTimeImmutable $now): ?int
    {
        $value = trim($value, " \t");
        // Also honor a nonstandard explicit unit such as "3 seconds".
        if (preg_match('/^([0-9]+)(?:[ \t]+seconds?)?$/iD', $value, $parts)) {
            // Casting an extremely long integer through a float can yield zero.
            $digits = ltrim($parts[1], '0');
            $max = (string) PHP_INT_MAX;
            if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
                return PHP_INT_MAX;
            }

            return (int) $digits;
        }

        // Match the shape first. A round trip below checks separators, weekday,
        // calendar date and time without letting a date parser shift weekdays.
        if (preg_match('/^[A-Z][a-z]{2,8}, (\d\d)[ -]([A-Z][a-z]{2})[ -](\d{2}|\d{4}) (\d\d:\d\d:\d\d) GMT$/D', $value, $parts)) {
            [, $day, $month, $year, $time] = $parts;
            $format = strlen($year) === 2 ? 'l, d-M-y H:i:s \G\M\T' : 'D, d M Y H:i:s \G\M\T';
        } elseif (preg_match('/^[A-Z][a-z]{2} ([A-Z][a-z]{2}) ([ \d]\d) (\d\d:\d\d:\d\d) (\d{4})$/D', $value, $parts)) {
            [, $month, $day, $time, $year] = $parts;
            if ($value[8] === ' ') {
                $value[8] = '0';
            }
            $format = 'D M d H:i:s Y';
        } else {
            return null;
        }

        $index = array_search($month, self::MONTHS, true);
        if ($index === false) {
            return null;
        }
        $utc = $now->setTimezone(new DateTimeZone('UTC'));
        $fullYear = (int) $year;
        if (strlen($year) === 2) {
            // RFC 850 dates use a sliding window ending fifty years from now.
            $limit = (int) $utc->format('Y') + 50;
            $fullYear += intdiv($limit, 100) * 100;
            $monthDayTime = sprintf('%02d%02d%s', $index + 1, (int) $day, $time);
            if ($fullYear > $limit || ($fullYear === $limit && $monthDayTime > $utc->format('mdH:i:s'))) {
                $fullYear -= 100;
            }
        }

        [$h, $m, $s] = explode(':', $time);
        $date = $utc->setDate($fullYear, $index + 1, (int) $day)->setTime((int) $h, (int) $m, (int) $s);

        return $date->format($format) === $value ? max(0, $date->getTimestamp() - $now->getTimestamp()) : null;
    }
}

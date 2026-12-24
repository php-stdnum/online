<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Internal;

use SensitiveParameter;
use stdClass;
use Stdnum\Online\Outcome;

/** @internal */
final class Fields
{
    /** For exact-key searches with a total count. The caller still checks the returned key. */
    public static function single(#[SensitiveParameter] mixed $total, #[SensitiveParameter] mixed $rows): stdClass|Outcome
    {
        if (! is_int($total) || ! is_array($rows) || count($rows) > $total) {
            return Outcome::Malformed;
        }
        if ($total === 0) {
            return Outcome::NotFound;
        }
        $row = $rows[0] ?? null;
        if (! $row instanceof stdClass) {
            return Outcome::Malformed;
        }

        return $total === 1 ? $row : Outcome::Ambiguous;
    }

    /** The documented error object of a provider. Null for a proxy page, an empty body or none. */
    public static function object(#[SensitiveParameter] ?string $json): ?stdClass
    {
        $root = $json === null ? null : Json::decode($json, 16);

        return $root instanceof stdClass ? $root : null;
    }

    public static function text(#[SensitiveParameter] mixed $value, int $maxBytes = 128): ?string
    {
        if (! is_string($value) || strlen($value) > $maxBytes || preg_match('/[\x00-\x1F\x7F]/u', $value) !== 0) {
            return null;
        }
        $text = trim($value);

        return $text === '' ? null : $text;
    }

    public static function date(#[SensitiveParameter] mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : null;
    }

    public static function localTime(#[SensitiveParameter] mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(.{10})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,9})?$/D', $value, $parts)) {
            return null;
        }

        return self::date($parts[1]) === null ? null : $value;
    }
}

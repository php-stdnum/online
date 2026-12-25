<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Internal;

use SensitiveParameter;
use Stdnum\Online\Outcome;

/** @internal JSON replies already bounded in bytes by Transport. */
final class Json
{
    // Tiny objects cost far more in PHP than their wire representation.
    // Bound containers and wide collections separately, across the entire reply.
    private const MAX_CONTAINERS = 100_000;
    private const MAX_SEPARATORS = 200_000;
    // Many populated objects can exhaust a 64 MiB process within both caps.
    private const MAX_MEMBERS = 80_000;
    // Names can be chosen to collide in a PHP hash table. Each insertion then walks
    // through the earlier ones, so a single object needs a cap of its own.
    private const MAX_NAMES = 1_000;

    /** @param int<1, 64> $depth */
    public static function decode(#[SensitiveParameter] string $bytes, int $depth = 64): mixed
    {
        // Validate syntax and bound the stack before scanning. json_decode alone
        // would silently replace an earlier member of the same name.
        if (! json_validate($bytes, $depth)) {
            return null;
        }

        return self::inspect($bytes) ?? json_decode($bytes, false, $depth);
    }

    private static function inspect(#[SensitiveParameter] string $bytes): ?Outcome
    {
        $objects = [];
        $containers = $separators = $members = 0;
        $length = strlen($bytes);
        for ($i = 0; $i < $length; $i++) {
            $token = $bytes[$i];
            if (($token === '{' || $token === '[') && ++$containers > self::MAX_CONTAINERS) {
                return Outcome::TooLarge;
            }
            if ($token === ',' && ++$separators > self::MAX_SEPARATORS) {
                return Outcome::TooLarge;
            }
            if ($token === '{') {
                $objects[] = [];
            } elseif ($token === '}') {
                array_pop($objects);
            } elseif ($token === '"') {
                $start = $i;
                $i = self::closingQuote($bytes, $i + 1);
                // Only member names can precede a colon in valid JSON.
                $next = $i + 1 + strspn($bytes, " \t\r\n", $i + 1);
                if (($bytes[$next] ?? null) !== ':') {
                    continue;
                }

                $object = count($objects) - 1;
                if (++$members > self::MAX_MEMBERS || count($objects[$object]) === self::MAX_NAMES) {
                    return Outcome::TooLarge;
                }
                $name = json_decode(substr($bytes, $start, $i - $start + 1));
                if (! is_string($name) || isset($objects[$object][$name])) {
                    return Outcome::Malformed;
                }
                $objects[$object][$name] = true;
            }
        }

        return null;
    }

    private static function closingQuote(#[SensitiveParameter] string $bytes, #[SensitiveParameter] int $offset): int
    {
        // A backslash escapes the next byte. The syntax check guarantees a closing quote.
        while (true) {
            $offset += strcspn($bytes, '"\\', $offset);
            if ($bytes[$offset] === '"') {
                return $offset;
            }
            $offset += 2;
        }
    }
}

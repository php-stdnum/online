<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Krs;

use SensitiveParameter;
use stdClass;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;
use Stdnum\PL\Krs;
use Stdnum\PL\Vat;

/** @see https://prs.ms.gov.pl/krs/openApi */
final readonly class KrsClient
{
    use RedactsDebugInfo;

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /** @return Result<Extract> */
    public function lookup(#[SensitiveParameter] Krs $krs, #[SensitiveParameter] Register $register): Result
    {
        return $this->transport->json(
            'Ministerstwo Sprawiedliwości • KRS OdpisAktualny '.$register->value,
            'https://api-krs.ms.gov.pl/api/krs/OdpisAktualny/'.$krs->value.'?rejestr='.$register->value.'&format=json',
            static function (#[SensitiveParameter] stdClass $root) use ($krs, $register): Extract|Outcome {
                $extract = $root->odpis ?? null;
                if (! $extract instanceof stdClass) {
                    return Outcome::Malformed;
                }
                $header = $extract->naglowekA ?? null;
                $data = $extract->dane ?? null;
                if (! $header instanceof stdClass || ! $data instanceof stdClass || ($header->numerKRS ?? null) !== $krs->value) {
                    return Outcome::Malformed;
                }
                // The selected register belongs to the request. Reject a conflicting echo.
                if (isset($header->rejestr) && ! in_array($header->rejestr, [$register->value, 'Rej'.$register->value], true)) {
                    return Outcome::Malformed;
                }

                $asOf = self::date($header->stanZDnia ?? null);
                $generatedAt = self::date($header->dataCzasOdpisu ?? null, true);
                $partial = $asOf === null || $generatedAt === null;
                $nip = $register === Register::Entrepreneurs ? self::nip($data, $partial) : null;

                return new Extract(
                    krs: $krs,
                    register: $register,
                    asOf: $asOf,
                    generatedAt: $generatedAt,
                    nip: $nip,
                    partial: $partial,
                );
            },
            1500000,
            // The service documents this status for a missing entity, but no body that sets it apart from a gateway or a retired route.
            signal: static fn (int $status): ?Outcome => $status === 404 ? Outcome::Unknown : null,
        );
    }

    private static function nip(#[SensitiveParameter] stdClass $data, bool &$partial): ?Vat
    {
        // The entity section varies with legal form. REGON can be a storage
        // representation rather than a checked local unit and is never used.
        foreach (['dzial1', 'danePodmiotu', 'identyfikatory'] as $field) {
            $child = $data->{$field} ?? null;
            if (! $child instanceof stdClass) {
                $partial = $partial || $child !== null;

                return null;
            }
            $data = $child;
        }
        $raw = $data->nip ?? null;
        $nip = is_string($raw) && preg_match('/^[0-9]{10}$/D', $raw) ? Vat::tryParse($raw) : null;
        $partial = $partial || ($raw !== null && $nip === null);

        return $nip;
    }

    private static function date(#[SensitiveParameter] mixed $value, bool $withTime = false): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d\d)\.(\d\d)\.(\d{4})(?: (\d\d:\d\d:\d\d))?$/D', $value, $parts)) {
            return null;
        }
        $date = $parts[3].'-'.$parts[2].'-'.$parts[1];
        if (isset($parts[4])) {
            return $withTime ? Fields::localTime($date.'T'.$parts[4]) : null;
        }

        return $withTime ? null : Fields::date($date);
    }
}

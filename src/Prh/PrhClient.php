<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Prh;

use SensitiveParameter;
use stdClass;
use Stdnum\FI\Postinumero;
use Stdnum\FI\Ytunnus;
use Stdnum\FI\YtunnusFormat;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;

/** @see https://avoindata.prh.fi/opendata-ytj-api/v3/schema?lang=en */
final readonly class PrhClient
{
    use RedactsDebugInfo;

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /** @return Result<Company> */
    public function lookup(#[SensitiveParameter] Ytunnus $businessId): Result
    {
        $key = $businessId->format(YtunnusFormat::Separated);

        return $this->transport->json(
            'PRH • Finnish Business Information System v3 (CC BY 4.0)',
            'https://avoindata.prh.fi/opendata-ytj-api/v3/companies?businessId='.$key,
            static function (#[SensitiveParameter] stdClass $root) use ($key, $businessId): Company|Outcome {
                $row = Fields::single($root->totalResults ?? null, $root->companies ?? null);
                if ($row instanceof Outcome) {
                    return $row;
                }
                $id = $row->businessId ?? null;
                if (! $id instanceof stdClass || ($id->value ?? null) !== $key) {
                    return Outcome::Malformed;
                }

                $status = is_string($row->status ?? null) ? BusinessStatus::tryFrom($row->status) : null;
                $trade = $row->tradeRegisterStatus ?? null;
                if (! in_array($trade, ['0', '1', '2', '3', '4'], true)) {
                    $trade = null;
                }
                $modified = Fields::localTime($row->lastModified ?? null);
                $partial = $status === null || $trade === null || $modified === null;
                $entries = self::vatEntries($row->registeredEntries ?? null, $partial);
                [$street, $mail] = self::postalCodes($row->addresses ?? null, $partial);

                return new Company(
                    businessId: $businessId,
                    businessStatus: $status,
                    tradeRegisterStatus: $trade,
                    lastModified: $modified,
                    vatEntries: $entries,
                    partial: $partial,
                    streetPostalCode: $street,
                    mailingPostalCode: $mail,
                );
            },
            524288,
        );
    }

    /**
     * PRH v3 Address.type 1 is the street address and 2 is the postal address.
     * A consistent municipality token is a fallback only for an omitted, null or blank country.
     *
     * @return array{?Postinumero, ?Postinumero}
     */
    private static function postalCodes(#[SensitiveParameter] mixed $addresses, bool &$partial): array
    {
        if ($addresses === null) {
            return [null, null];
        }
        if (! is_array($addresses) || count($addresses) > 2) {
            $partial = true;

            return [null, null];
        }
        $codes = [];
        foreach ($addresses as $address) {
            if (! $address instanceof stdClass) {
                $partial = true;
                continue;
            }
            if (($address->postCode ?? '') === '') {
                continue;
            }
            $type = $address->type ?? null;
            if (! in_array($type, [1, 2], true)) {
                $partial = true;
                continue;
            }
            $country = $address->country ?? '';
            $valid = $country === ''
                ? self::hasConsistentMunicipality($address->postOffices ?? null)
                : is_string($country) && preg_match('/^[A-Z]{2}$/D', $country) === 1;
            if (array_key_exists($type, $codes) || ! $valid) {
                $partial = true;
                $codes[$type] = null;
                continue;
            }
            if ($country !== '' && $country !== 'FI') {
                $codes[$type] = null;
                continue;
            }
            $codes[$type] = is_string($address->postCode) ? Postinumero::tryParse($address->postCode) : null;
            $partial = $partial || $codes[$type] === null;
        }

        return [$codes[1] ?? null, $codes[2] ?? null];
    }

    /** PRH v3 PostOffice.municipalityCode is a nullable code of three characters. */
    private static function hasConsistentMunicipality(#[SensitiveParameter] mixed $offices): bool
    {
        $municipality = null;
        foreach (is_array($offices) ? $offices : [] as $office) {
            $code = $office instanceof stdClass ? $office->municipalityCode ?? null : false;
            if ($code === null) {
                continue;
            }
            if (! is_string($code) || ! preg_match('/^[0-9]{3}$/D', $code) || ($municipality !== null && $municipality !== $code)) {
                return false;
            }
            $municipality = $code;
        }

        return $municipality !== null;
    }

    /** @return list<VatEntry>|null */
    private static function vatEntries(#[SensitiveParameter] mixed $rows, bool &$partial): ?array
    {
        if (! is_array($rows)) {
            $partial = true;

            return null;
        }
        $entries = [];
        foreach ($rows as $row) {
            if (! $row instanceof stdClass || ! is_string($row->register ?? null)) {
                $partial = true;
                continue;
            }
            if ($row->register !== '6') {
                continue;
            }

            $role = is_string($row->type ?? null) ? VatRole::tryFrom($row->type) : null;
            if ($role === null) {
                // Includes 6_99, a line flagged as incorrect by PRH.
                $partial = true;
                continue;
            }
            $start = Fields::date($row->registrationDate ?? null);
            $end = Fields::date($row->endDate ?? null);
            if ($end !== null && $start !== null && $end < $start) {
                $end = null;
            }
            if ($start === null || (isset($row->endDate) && $end === null)) {
                $partial = true;
            }
            $entries[] = new VatEntry($role, $start, $end);
        }

        return $entries;
    }
}

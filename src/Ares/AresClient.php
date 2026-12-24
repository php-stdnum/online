<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Ares;

use SensitiveParameter;
use stdClass;
use Stdnum\CZ\Ico;
use Stdnum\CZ\Psc;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;

/** @see https://data.mf.gov.cz/api/ares.html */
final readonly class AresClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'Ministerstvo financí ČR • ARES (selected fields)';

    /** Czech Statistical Office, code list 56: every natural person, including forms closed by 2013. */
    private const NATURAL_PERSONS = ['101', '102', '103', '104', '105', '106', '107', '108', '424', '425'];

    /** Code list 149, used by the Register of Persons. */
    private const NATURAL_PERSONS_ROS = ['100', '424', '425'];

    /** Code list 56: "Zatím neurčeno", not determined yet. */
    private const UNDETERMINED = '000';

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /**
     * @param bool $institutional Pass true only for a known organization. False returns OutOfScope without sending a request.
     * @return Result<Organization>
     */
    public function lookup(#[SensitiveParameter] Ico $ico, #[SensitiveParameter] bool $institutional): Result
    {
        if (! $institutional) {
            return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
        }
        return $this->transport->json(
            self::SOURCE,
            'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/'.$ico->compact(),
            static fn (#[SensitiveParameter] stdClass $root): Organization|Outcome => self::organization($root, $ico),
            262144,
            signal: static fn (int $status, #[SensitiveParameter] ?string $body): ?Outcome => $status === 404 && self::missing($body) ? Outcome::NotFound : null,
        );
    }

    private static function organization(#[SensitiveParameter] stdClass $root, #[SensitiveParameter] Ico $ico): Organization|Outcome
    {
        if (($root->ico ?? null) !== $ico->compact()) {
            return Outcome::Malformed;
        }
        $code = $root->pravniForma ?? null;
        $form = is_string($code) && preg_match('/^[0-9]{3}$/D', $code) ? $code : null;
        if (in_array($form, self::NATURAL_PERSONS, true) || in_array($root->pravniFormaRos ?? null, self::NATURAL_PERSONS_ROS, true)) {
            return Outcome::OutOfScope;
        }

        $hasForm = $form !== null && $form !== self::UNDETERMINED;
        $updated = Fields::date($root->datumAktualizace ?? null);
        $partial = ! $hasForm || $updated === null;
        $formed = self::optionalDate($root->datumVzniku ?? null, $partial);
        $ended = self::optionalDate($root->datumZaniku ?? null, $partial);

        // Only an explicit legal-entity DIČ. A group number cannot supply this observation.
        $dic = $hasForm && ($root->dic ?? null) === 'CZ'.$ico->value ? $ico->toVat() : null;
        $partial = $partial || (isset($root->dic) && $dic === null);
        $postalCode = $hasForm ? self::postalCode($root->sidlo ?? null, $partial) : null;

        return new Organization(
            ico: $ico,
            legalForm: $form,
            updated: $updated,
            formed: $formed,
            ended: $ended,
            partial: $partial,
            seatPostalCode: $postalCode,
            reportedDic: $dic,
        );
    }

    private static function optionalDate(#[SensitiveParameter] mixed $value, bool &$partial): ?string
    {
        $date = Fields::date($value);
        $partial = $partial || ($value !== null && $date === null);

        return $date;
    }

    private static function missing(#[SensitiveParameter] ?string $body): bool
    {
        $error = Fields::object($body);
        if ($error === null || ($error->kod ?? null) !== 'NENALEZENO') {
            return false;
        }

        // A Chyba carrying fields of an EkonomickySubjektZaklad is inconclusive.
        $record = ['ico', 'pravniForma', 'pravniFormaRos', 'dic', 'sidlo', 'datumVzniku', 'datumZaniku', 'datumAktualizace'];

        return array_intersect($record, array_keys(get_object_vars($error))) === [];
    }

    /** ARES Adresa.psc, only on a standardized Czech seat. Never coerce pscTxt. */
    private static function postalCode(#[SensitiveParameter] mixed $seat, bool &$partial): ?Psc
    {
        if ($seat === null) {
            return null;
        }
        if (! $seat instanceof stdClass || ! is_string($seat->kodStatu ?? null)) {
            $partial = true;

            return null;
        }
        if ($seat->kodStatu !== 'CZ') {
            return null;
        }
        if (! isset($seat->psc)) {
            $partial = $partial || isset($seat->pscTxt);

            return null;
        }
        $code = ($seat->standardizaceAdresy ?? null) === true && ! isset($seat->pscTxt)
            && ($seat->nazevStatu ?? 'Česká republika') === 'Česká republika' && is_int($seat->psc)
            ? Psc::tryParse((string) $seat->psc) : null;
        $partial = $partial || $code === null;

        return $code;
    }
}

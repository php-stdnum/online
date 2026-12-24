<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Brreg;

use SensitiveParameter;
use stdClass;
use Stdnum\NO\Organisasjonsnummer;
use Stdnum\NO\Postnummer;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;

/** @see https://data.brreg.no/enhetsregisteret/api/dokumentasjon/no/index.html */
final readonly class BrregClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'Brønnøysundregistrene • Enhetsregisteret v2 (NLOD 2.0)';

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /**
     * Query a main unit already known to be an institution.
     *
     * @param bool $institutional Pass true only for a known organization. False returns OutOfScope without sending a request.
     * @return Result<Entity>
     */
    public function lookup(#[SensitiveParameter] Organisasjonsnummer $number, #[SensitiveParameter] bool $institutional): Result
    {
        if (! $institutional) {
            return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
        }

        return $this->transport->json(
            self::SOURCE,
            'https://data.brreg.no/enhetsregisteret/api/enheter/'.$number->value,
            static function (#[SensitiveParameter] stdClass $root) use ($number): Entity|Outcome {
                if (($root->organisasjonsnummer ?? null) !== $number->value) {
                    return Outcome::Malformed;
                }
                $form = $root->organisasjonsform ?? null;
                $form = $form instanceof stdClass ? Fields::text($form->kode ?? null) : null;
                if (in_array($form, ['ENK', 'PERS'], true)) {
                    return Outcome::OutOfScope;
                }
                $deleted = Fields::date($root->slettedato ?? null);
                if ($form === null) {
                    return new Entity($number, null, null, $deleted, true);
                }

                $registered = $root->registrertIMvaregisteret ?? null;
                $since = Fields::date($root->registreringsdatoMerverdiavgiftsregisteret ?? null);

                // SlettetEnhet, the form of a deleted unit, has no MVA fields.
                $partial = ($registered === null ? $deleted === null : ! is_bool($registered))
                    || (isset($root->registreringsdatoMerverdiavgiftsregisteret) && $since === null)
                    || (isset($root->slettedato) && $deleted === null);
                $code = self::businessPostalCode($root, $partial);

                return new Entity(
                    number: $number,
                    vatRegistered: is_bool($registered) ? $registered : null,
                    vatRegisteredOn: $since,
                    deletedOn: $deleted,
                    partial: $partial,
                    businessPostalCode: $code,
                );
            },
            262144,
            ['Accept' => 'application/vnd.brreg.enhetsregisteret.enhet.v2+json;charset=UTF-8'],
            signal: static fn (int $status, #[SensitiveParameter] ?string $body): ?Outcome => match (true) {
                $status === 404 && $body === '' => Outcome::NotFound,
                $status === 410 && (Fields::object($body)->organisasjonsnummer ?? null) === $number->value => Outcome::Removed,
                default => null,
            },
        );
    }

    /** Enhetsregisteret v2, Enhet. A business address can have its own annotation. */
    private static function businessPostalCode(#[SensitiveParameter] stdClass $root, bool &$partial): ?Postnummer
    {
        $office = $root->forretningsadresse ?? null;
        if ($office === null || isset($root->slettedato)) {
            return null;
        }
        $notes = $root->paategninger ?? [];
        if (! $office instanceof stdClass || ! is_array($notes) || ! is_string($office->landkode ?? null)) {
            $partial = true;

            return null;
        }
        if ($office->landkode !== 'NO' || ! isset($office->postnummer)) {
            return null;
        }
        foreach ($notes as $note) {
            if (! $note instanceof stdClass || ! is_string($note->infotype ?? null) || $note->infotype === 'FADR') {
                $partial = true;

                return null;
            }
        }
        $code = is_string($office->postnummer) ? Postnummer::tryParse($office->postnummer) : null;
        $partial = $partial || $code === null;

        return $code;
    }
}

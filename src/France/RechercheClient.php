<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\France;

use SensitiveParameter;
use stdClass;
use Stdnum\FR\CodePostal;
use Stdnum\FR\Siren;
use Stdnum\FR\Siret;
use Stdnum\FR\Vat;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;

/**
 * Direct queries ignore filters. Establish institutional scope before calling.
 *
 * @see https://recherche-entreprises.api.gouv.fr/openapi.json
 */
final readonly class RechercheClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'DINUM Recherche d’entreprises • INSEE Sirene';

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /**
     * @param bool $institutional Pass true only for a known organization. False returns OutOfScope without sending a request.
     * @return Result<LegalUnit>
     */
    public function entity(#[SensitiveParameter] Siren $siren, #[SensitiveParameter] bool $institutional): Result
    {
        return $this->search($siren, $institutional, false);
    }

    /**
     * @param bool $institutional Pass true only for a known organization. False returns OutOfScope without sending a request.
     * @return Result<LegalUnit>
     */
    public function establishment(#[SensitiveParameter] Siret $siret, #[SensitiveParameter] bool $institutional): Result
    {
        return $this->search($siret, $institutional, false);
    }

    /**
     * An explicit null or empty list yields no numbers. A missing or unreadable
     * field leaves vatNumbers null and marks the record partial.
     *
     * @param bool $institutional Pass true only for a known organization. False returns OutOfScope without sending a request.
     * @return Result<LegalUnit>
     */
    public function vatNumbers(#[SensitiveParameter] Siren $siren, #[SensitiveParameter] bool $institutional): Result
    {
        return $this->search($siren, $institutional, true);
    }

    /** @return Result<LegalUnit> */
    private function search(#[SensitiveParameter] Siren|Siret $key, #[SensitiveParameter] bool $institutional, bool $vat): Result
    {
        $source = $vat ? self::SOURCE.' • DGFiP' : self::SOURCE;
        if (! $institutional) {
            return $this->transport->reject($source, Outcome::OutOfScope);
        }
        $include = $vat ? 'tva' : 'siege,matching_etablissements';

        return $this->transport->json(
            $source,
            'https://recherche-entreprises.api.gouv.fr/search?q='.$key->value.'&minimal=true&include='.$include,
            static function (#[SensitiveParameter] stdClass $root) use ($key, $vat): LegalUnit|Outcome {
                $row = Fields::single($root->total_results ?? null, $root->results ?? null);
                if ($row instanceof Outcome) {
                    return $row;
                }
                $siren = is_string($row->siren ?? null) ? Siren::tryParse($row->siren) : null;
                if ($siren === null || $row->siren !== $siren->value || $row->siren !== ($key instanceof Siret ? $key->siren : $key->value)) {
                    return Outcome::Malformed;
                }

                $visibility = $row->statut_diffusion ?? null;
                if (in_array($visibility, [null, 'P', 'N'], true)) {
                    return Outcome::OutOfScope;
                }

                return $visibility !== 'O' ? Outcome::Malformed : self::excluded($row->nature_juridique ?? null) ?? self::project($row, $siren, $key instanceof Siret ? $key : null, $vat);
            },
            524288,
            ['User-Agent' => 'php-stdnum (institutional SIREN/SIRET lookup)'],
        );
    }

    /** INSEE legal categories. The service sends null for a code that it does not know. */
    private static function excluded(#[SensitiveParameter] mixed $category): ?Outcome
    {
        if ($category === null) {
            return Outcome::OutOfScope;
        }
        if (! is_string($category) || ! preg_match('/^[0-9]{4}$/D', $category)) {
            return Outcome::Malformed;
        }

        // Level I "1" is a sole trader. The other three are groups "entre personnes physiques".
        return $category[0] === '1' || in_array($category, ['2110', '2210', '2310'], true) ? Outcome::OutOfScope : null;
    }

    private static function project(
        #[SensitiveParameter] stdClass $row,
        #[SensitiveParameter] Siren $siren,
        #[SensitiveParameter] ?Siret $siret,
        bool $vat,
    ): LegalUnit|Outcome {
        $active = match ($row->etat_administratif ?? null) {
            'A' => true,
            'C' => false,
            default => null,
        };
        // The unit's own date_mise_a_jour follows the search index, not the INSEE record.
        $insee = property_exists($row, 'date_mise_a_jour_insee') ? $row->date_mise_a_jour_insee : false;
        $updated = Fields::localTime($insee);
        $opposed = $row->opposition_diffusion_commerciale ?? null;
        $partial = $active === null || ($updated === null && $insee !== null) || ($opposed !== null && ! is_bool($opposed));
        $postalCode = $retained = $headquarters = $establishmentActive = $numbers = null;
        if ($vat) {
            $numbers = self::numbers(property_exists($row, 'tva') ? $row->tva : false, $siren, $partial);
        } elseif ($siret !== null) {
            $matches = $row->matching_etablissements ?? null;
            if (! is_array($matches)) {
                return Outcome::Malformed;
            }
            if ($matches === []) {
                return Outcome::Unknown;
            }
            $match = Fields::single(count($matches), $matches);
            if ($match instanceof Outcome) {
                return $match;
            }
            if (($match->siret ?? null) !== $siret->value) {
                return Outcome::Malformed;
            }
            $establishmentActive = self::establishmentStatus($match, $row->siege ?? null);
            $partial = $partial || $establishmentActive === null;
            $postalCode = self::postalCode($match, $row->siege ?? null, $partial);
        } else {
            // A direct SIREN search normally returns an empty matching_etablissements.
            $retained = self::retained($row->siren_conserve ?? null, $siren, $partial);
            $headquarters = self::headquarters($row->siege ?? null, $siren, $partial);
        }

        return new LegalUnit(
            siren: $siren,
            active: $active,
            unitUpdatedAt: $updated,
            headquarters: $headquarters,
            establishment: $siret,
            establishmentActive: $establishmentActive,
            vatNumbers: $numbers,
            partial: $partial,
            retainedSiren: $retained,
            headquartersPostalCode: $postalCode,
            prospectingOpposed: is_bool($opposed) ? $opposed : null,
        );
    }

    private static function establishmentStatus(#[SensitiveParameter] stdClass $site, #[SensitiveParameter] mixed $office): ?bool
    {
        $state = $site->etat_administratif ?? null;
        if ($office instanceof stdClass && ($office->siret ?? null) === $site->siret
            && isset($office->etat_administratif) && $office->etat_administratif !== $state) {
            return null;
        }

        return match ($state) {
            'A' => true,
            'F' => false,
            default => null,
        };
    }

    /** INSEE reports a separate reference key for duplicate assignments. */
    private static function retained(#[SensitiveParameter] mixed $raw, #[SensitiveParameter] Siren $siren, bool &$partial): ?Siren
    {
        $retained = is_string($raw) ? Siren::tryParse($raw) : null;
        if ($retained !== null && $retained->value === $raw && $raw !== $siren->value) {
            return $retained;
        }
        $partial = $partial || $raw !== null;

        return null;
    }

    private static function headquarters(#[SensitiveParameter] mixed $office, #[SensitiveParameter] Siren $siren, bool &$partial): ?Siret
    {
        $raw = $office instanceof stdClass ? ($office->siret ?? null) : null;
        $headquarters = is_string($raw) ? Siret::tryParse($raw) : null;
        if ($headquarters !== null && $headquarters->value === $raw && $headquarters->siren === $siren->value) {
            return $headquarters;
        }
        $partial = true;

        return null;
    }

    /** A public legal unit does not establish that its location is public. */
    private static function postalCode(#[SensitiveParameter] stdClass $site, #[SensitiveParameter] mixed $office, bool &$partial): ?CodePostal
    {
        if (! is_bool($site->est_siege ?? null)) {
            $partial = true;

            return null;
        }
        if (! $site->est_siege || ! isset($site->code_postal)) {
            return null;
        }
        if (! $office instanceof stdClass || ($office->siret ?? null) !== $site->siret) {
            $partial = true;

            return null;
        }
        foreach ([$site, $office] as $location) {
            $status = $location->statut_diffusion_etablissement ?? null;
            if (in_array($status, ['P', 'N'], true) || isset($location->code_pays_etranger)
                || isset($location->libelle_pays_etranger) || isset($location->libelle_commune_etranger)) {
                return null;
            }
            if ($status !== 'O' || ($location->est_siege ?? null) !== true) {
                $partial = true;

                return null;
            }
        }
        $raw = $site->code_postal;
        $code = is_string($raw) && $raw === ($office->code_postal ?? null)
            && property_exists($office, 'code_pays_etranger') && is_string($office->commune ?? null)
            && $office->commune !== '' && $office->commune === ($site->commune ?? null)
            ? CodePostal::tryParse($raw) : null;
        $partial = $partial || $code === null;

        return $code;
    }

    /** @return list<Vat>|null */
    private static function numbers(#[SensitiveParameter] mixed $list, #[SensitiveParameter] Siren $siren, bool &$partial): ?array
    {
        if ($list === null) {
            // The requested field is present, but the provider lists no numbers.
            return [];
        }
        if (! is_array($list)) {
            $partial = true;

            return null;
        }
        $numbers = [];
        foreach ($list as $raw) {
            $vat = is_string($raw) ? Vat::tryParse($raw) : null;
            if ($vat === null || 'FR'.$vat->value !== $raw || $vat->siren !== $siren->value) {
                $partial = true;
                continue;
            }
            $numbers[$vat->value] = $vat;
        }

        return array_values($numbers);
    }
}

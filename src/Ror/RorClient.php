<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Ror;

use SensitiveParameter;
use stdClass;
use Stdnum\Global\Isni;
use Stdnum\Global\IsniFormat;
use Stdnum\Global\Ror;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;

/** @see https://ror.readme.io/docs/mapping */
final readonly class RorClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'ROR v2';

    private const URL = 'https://api.ror.org/v2/organizations';

    private const MAX_BYTES = 1_048_576;

    private const PAGE_SIZE = 20;

    private const LAST_PAGE = 500;

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /** @return Result<Organization> */
    public function lookup(#[SensitiveParameter] Ror $ror): Result
    {
        return $this->transport->json(
            self::SOURCE,
            self::URL.'/'.$ror->value,
            static function (#[SensitiveParameter] stdClass $root) use ($ror): Organization|Outcome {
                if (isset($root->errors)) {
                    return Outcome::ServiceError;
                }
                $record = self::organization($root);

                return $record?->ror->value === $ror->value ? $record : Outcome::Malformed;
            },
            self::MAX_BYTES,
            // Another 404 text rejects the spelling of an identifier.
            signal: static fn (int $status, #[SensitiveParameter] ?string $body): ?Outcome => $status === 404 && self::missing($body, $ror) ? Outcome::NotFound : null,
        );
    }

    private static function missing(#[SensitiveParameter] ?string $body, #[SensitiveParameter] Ror $ror): bool
    {
        $error = Fields::object($body);
        if ($error === null || ($error->errors ?? null) !== ["ROR ID 'https://ror.org/{$ror->value}' does not exist"]) {
            return false;
        }

        $record = ['id', 'admin', 'external_ids', 'relationships'];
        $status = $error->status ?? null;

        return array_intersect($record, array_keys(get_object_vars($error))) === []
            && (! is_string($status) || Status::tryFrom($status) === null);
    }

    /**
     * Only query an ISNI already known by the caller to identify an institution.
     * A Found page can be empty.
     *
     * @param bool $institutional Pass true only for a known organization. False returns OutOfScope without sending a request.
     * @return Result<Matches>
     */
    public function byIsni(#[SensitiveParameter] Isni $isni, #[SensitiveParameter] bool $institutional, #[SensitiveParameter] int $page = 1): Result
    {
        if (! $institutional || $page < 1 || $page > self::LAST_PAGE) {
            return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
        }
        $query = rawurlencode('"'.$isni->format(IsniFormat::Separated).'"');

        return $this->transport->json(
            self::SOURCE,
            self::URL.'?query='.$query.'&all_status&page='.$page,
            static fn (#[SensitiveParameter] stdClass $root): Matches|Outcome => self::matches($root, $isni, $page),
            self::MAX_BYTES,
        );
    }

    /** @see https://ror.readme.io/docs/api-paging */
    private static function matches(#[SensitiveParameter] stdClass $root, #[SensitiveParameter] Isni $isni, int $page): Matches|Outcome
    {
        if (isset($root->errors)) {
            return Outcome::ServiceError;
        }
        $total = $root->number_of_results ?? null;
        $items = $root->items ?? null;
        if (! is_int($total) || $total < 0 || ! is_array($items)) {
            return Outcome::Malformed;
        }
        $expected = min(self::PAGE_SIZE, max(0, $total - ($page - 1) * self::PAGE_SIZE));
        if (count($items) > $expected) {
            return Outcome::Malformed;
        }

        $more = $page * self::PAGE_SIZE < $total;
        $partial = count($items) !== $expected || ($more && $page === self::LAST_PAGE);
        $matches = self::matchingOrganizations($items, $isni, $partial);

        return new Matches($isni, $matches, $total, $more && $page < self::LAST_PAGE ? $page + 1 : null, $partial);
    }

    /**
     * @param array<mixed> $items
     * @return list<Organization>
     */
    private static function matchingOrganizations(#[SensitiveParameter] array $items, #[SensitiveParameter] Isni $isni, bool &$partial): array
    {
        $records = [];
        foreach ($items as $item) {
            $record = self::organization($item);
            if ($record === null) {
                $partial = true;
                continue;
            }
            $id = $record->ror->value;
            if (array_key_exists($id, $records) && $records[$id] != $record) {
                // Inconsistent duplicates cannot establish a single record.
                $partial = true;
                $records[$id] = null;
                continue;
            }
            $records[$id] = $record;
            $partial = $partial || $record->partial;
        }
        $matches = [];
        foreach ($records as $record) {
            if ($record !== null && in_array($isni->value, array_column($record->isnis, 'value'), true)) {
                $matches[] = $record;
            }
        }

        return $matches;
    }

    /** @see https://ror.readme.io/docs/fields */
    private static function organization(#[SensitiveParameter] mixed $item): ?Organization
    {
        if (! $item instanceof stdClass || ! is_string($item->id ?? null) || ($ror = Ror::tryParse($item->id)) === null) {
            return null;
        }
        $status = is_string($item->status ?? null) ? Status::tryFrom($item->status) : null;
        $admin = $item->admin ?? null;
        $modified = $admin instanceof stdClass ? ($admin->last_modified ?? null) : null;
        $date = $modified instanceof stdClass ? Fields::date($modified->date ?? null) : null;
        $partial = $status === null || $date === null;
        [$isnis, $preferred] = self::isnis($item->external_ids ?? null, $partial);
        $links = self::relationships($item->relationships ?? null, $ror, $partial);

        return new Organization(
            ror: $ror,
            status: $status,
            lastModified: $date,
            isnis: $isnis,
            preferredIsni: $preferred,
            partial: $partial,
            relationships: $links,
        );
    }

    /** @return array{list<Isni>, Isni|null} */
    private static function isnis(#[SensitiveParameter] mixed $external, bool &$partial): array
    {
        if (! is_array($external)) {
            $partial = true;

            return [[], null];
        }
        $all = $preferred = [];
        foreach ($external as $group) {
            if (! $group instanceof stdClass || ! is_string($group->type ?? null)) {
                $partial = true;
                continue;
            }
            if ($group->type !== 'isni') {
                continue;
            }
            if (! is_array($group->all ?? null)) {
                $partial = true;
                continue;
            }
            foreach ($group->all as $raw) {
                self::indexIsni($raw, $all, $partial);
            }
            if (isset($group->preferred)) {
                self::indexIsni($group->preferred, $preferred, $partial);
            }
        }
        // Accept a single preference only if it also appears in the combined list.
        $choice = count($preferred) === 1 ? ($all[array_key_first($preferred)] ?? null) : null;
        $partial = $partial || ($preferred !== [] && $choice === null);

        return [array_values($all), $choice];
    }

    /** @param array<array-key, Isni> $index */
    private static function indexIsni(#[SensitiveParameter] mixed $raw, #[SensitiveParameter] array &$index, bool &$partial): void
    {
        $isni = is_string($raw) ? Isni::tryParse($raw) : null;
        if ($isni === null) {
            $partial = true;

            return;
        }
        $index[$isni->value] = $isni;
    }

    /** @return list<Relationship>|null */
    private static function relationships(#[SensitiveParameter] mixed $rows, #[SensitiveParameter] Ror $source, bool &$partial): ?array
    {
        if (! is_array($rows)) {
            $partial = $partial || $rows !== null;

            return null;
        }
        $links = [];
        foreach ($rows as $row) {
            $role = $row instanceof stdClass && is_string($row->type ?? null) ? Role::tryFrom($row->type) : null;
            $target = $row instanceof stdClass && is_string($row->id ?? null) ? Ror::tryParse($row->id) : null;
            if ($role === null || $target === null || $target->value === $source->value) {
                $partial = true;
                continue;
            }
            $links[$role->value.':'.$target->value] = new Relationship($role, $target);
        }

        return array_values($links);
    }
}

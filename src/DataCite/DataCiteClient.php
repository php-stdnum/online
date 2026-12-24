<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\DataCite;

use SensitiveParameter;
use stdClass;
use Stdnum\Global\Doi;
use Stdnum\Global\Isbn10;
use Stdnum\Global\Isbn13;
use Stdnum\Global\Issn;
use Stdnum\Global\Ror;
use Stdnum\Online\Internal\DoiPath;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;

/** @see https://support.datacite.org/docs/api-get-doi */
final readonly class DataCiteClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'DataCite Public REST';

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /** @return Result<FindableRecord> */
    public function lookup(#[SensitiveParameter] Doi $doi): Result
    {
        $path = DoiPath::encode($doi);
        if ($path === null) {
            return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
        }

        return $this->transport->json(
            self::SOURCE,
            'https://api.datacite.org/dois/'.$path.'?publisher=true',
            static fn (#[SensitiveParameter] stdClass $root): FindableRecord|Outcome => self::record($root, $doi),
            524288,
            ['Accept' => 'application/vnd.api+json', 'User-Agent' => 'php-stdnum'],
            signal: static fn (int $status, #[SensitiveParameter] ?string $body): ?Outcome => $status === 404 && self::missing($body) ? Outcome::NotFound : null,
        );
    }

    /** Also the reply for a draft, for a registered DOI and for a DOI of another agency. */
    private static function missing(#[SensitiveParameter] ?string $body): bool
    {
        $root = Fields::object($body);
        // JSON:API forbids data alongside errors, including null primary data.
        if ($root === null || property_exists($root, 'data')) {
            return false;
        }
        $errors = $root->errors ?? null;

        return is_array($errors) && count($errors) === 1 && $errors[0] instanceof stdClass
            && ($errors[0]->status ?? null) === '404' && ($errors[0]->title ?? null) === "The resource you are looking for doesn't exist.";
    }

    /** Both the resource identifier and the metadata must name the requested DOI. */
    private static function findableAttributes(#[SensitiveParameter] stdClass $root, #[SensitiveParameter] Doi $doi): stdClass|Outcome
    {
        if (isset($root->errors)) {
            return Outcome::ServiceError;
        }
        $data = $root->data ?? null;
        if (! $data instanceof stdClass || ($data->type ?? null) !== 'dois' || ! self::matchesDoi($data->id ?? null, $doi)) {
            return Outcome::Malformed;
        }
        $attributes = $data->attributes ?? null;
        if (! $attributes instanceof stdClass || ($attributes->state ?? null) !== 'findable' || ! self::matchesDoi($attributes->doi ?? null, $doi)) {
            return Outcome::Malformed;
        }

        return $attributes;
    }

    private static function matchesDoi(#[SensitiveParameter] mixed $raw, #[SensitiveParameter] Doi $doi): bool
    {
        return is_string($raw) && Doi::tryParse($raw)?->value === $doi->value;
    }

    private static function record(#[SensitiveParameter] stdClass $root, #[SensitiveParameter] Doi $doi): FindableRecord|Outcome
    {
        $attributes = self::findableAttributes($root, $doi);
        if ($attributes instanceof Outcome) {
            return $attributes;
        }
        $types = $attributes->types ?? null;
        $type = $types instanceof stdClass ? ($types->resourceTypeGeneral ?? null) : null;
        if (! is_string($type) || ! preg_match('/^[A-Za-z]{1,128}$/D', $type)) {
            $type = null;
        }
        $updated = $attributes->updated ?? null;
        if (! is_string($updated) || ! str_ends_with($updated, 'Z') || Fields::localTime(substr($updated, 0, -1)) === null) {
            $updated = null;
        }

        $partial = $type === null || $updated === null;
        $publisher = self::publisher($attributes->publisher ?? null, $partial);
        [$versions, $others, $containers] = self::relations($attributes, $partial);

        return new FindableRecord(
            doi: $doi,
            resourceTypeGeneral: $type,
            updated: $updated,
            versions: $versions,
            otherDoiRelations: $others,
            partial: $partial,
            publisherRor: $publisher,
            containers: $containers,
        );
    }

    /** @return array{list<VersionLink>|null, ?int, list<ContainerLink>|null} */
    private static function relations(#[SensitiveParameter] stdClass $attributes, bool &$partial): array
    {
        $items = self::items($attributes->relatedItems ?? null, $partial);
        $related = $attributes->relatedIdentifiers ?? null;
        if (! is_array($related)) {
            // An empty item list alone cannot stand for the missing collection.
            $partial = true;

            return [null, null, $items === [] ? null : array_values($items)];
        }
        $versions = $containers = [];
        $others = 0;
        foreach ($related as $entry) {
            if (! $entry instanceof stdClass || ! is_string($entry->relatedIdentifierType ?? null)) {
                $partial = true;
                continue;
            }
            $relation = $entry->relationType ?? null;
            $raw = $entry->relatedIdentifier ?? null;
            if ($entry->relatedIdentifierType !== 'DOI') {
                $containers += self::container($entry->relatedIdentifierType, $relation, $raw, $partial);
                continue;
            }
            $target = is_string($raw) ? Doi::tryParse($raw) : null;
            if ($target === null || ! is_string($relation) || $relation === '') {
                $partial = true;
                continue;
            }
            $role = VersionRole::tryFrom($relation);
            if ($role === null) {
                ++$others;
                continue;
            }
            $versions[$role->value.':'.$target->value] = new VersionLink($role, $target);
        }

        return [array_values($versions), $others, array_values($containers + $items)];
    }

    /**
     * A related item can describe a container by title only. It then has no identifier to link.
     *
     * @see https://datacite-metadata-schema.readthedocs.io/en/4.7/properties/relateditem/
     * @return array<string, ContainerLink>
     */
    private static function items(#[SensitiveParameter] mixed $items, bool &$partial): array
    {
        if (! is_array($items)) {
            $partial = true;

            return [];
        }
        $links = [];
        foreach ($items as $item) {
            $id = $item instanceof stdClass ? $item->relatedItemIdentifier ?? null : false;
            if ($id === null) {
                continue;
            }
            if (! $id instanceof stdClass || ! is_string($id->relatedItemIdentifierType ?? null)) {
                $partial = true;
                continue;
            }
            $links += self::container($id->relatedItemIdentifierType, $item->relationType ?? null, $id->relatedItemIdentifier ?? null, $partial);
        }

        return $links;
    }

    /**
     * @see https://datacite-metadata-schema.readthedocs.io/en/4.7/appendices/appendix-1/relationType/
     * @return array<string, ContainerLink> Keyed by role and target, or empty.
     */
    private static function container(string $kind, #[SensitiveParameter] mixed $relation, #[SensitiveParameter] mixed $raw, bool &$partial): array
    {
        if (! in_array($kind, ['ISBN', 'ISSN', 'EISSN', 'LISSN'], true)) {
            return [];
        }
        if (! is_string($relation) || $relation === '') {
            $partial = true;

            return [];
        }
        $role = ContainerRole::tryFrom($relation);
        if ($role === null) {
            // Cites, HasPart and other relations do not identify a container.
            return [];
        }
        $target = ! is_string($raw) ? null : match ($kind) {
            'ISBN' => Isbn10::tryParse($raw) ?? Isbn13::tryParse($raw),
            default => Issn::tryParse($raw),
        };
        if ($target === null) {
            $partial = true;

            return [];
        }

        return [$role->value.':'.$target->value => new ContainerLink($role, $target)];
    }

    /** @see https://support.datacite.org/docs/datacite-rest-api-affiliation-and-publisher-default-change */
    private static function publisher(#[SensitiveParameter] mixed $publisher, bool &$partial): ?Ror
    {
        if ($publisher === null) {
            return null;
        }
        if (! $publisher instanceof stdClass) {
            $partial = true;

            return null;
        }
        $id = $publisher->publisherIdentifier ?? null;
        $scheme = $publisher->publisherIdentifierScheme ?? null;
        if (! is_string($scheme) || trim($scheme) === '') {
            // A name alone is valid. An identifier needs a readable scheme.
            $partial = $partial || $id !== null || $scheme !== null;

            return null;
        }
        if ($scheme !== 'ROR') {
            // A recognizable misspelling is a lost link. Other schemes are outside this projection.
            $partial = $partial || in_array(strtolower(trim($scheme)), [
                'ror', 'https://ror.org', 'https://ror.org/', 'http://ror.org', 'http://ror.org/',
            ], true);

            return null;
        }

        $uri = $publisher->schemeUri ?? 'https://ror.org';
        $ror = is_string($id) && in_array($uri, ['https://ror.org', 'https://ror.org/'], true)
            ? Ror::tryParse($id) : null;
        $partial = $partial || $ror === null;

        return $ror;
    }
}

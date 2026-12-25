<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Crossref;

use Closure;
use SensitiveParameter;
use stdClass;
use Stdnum\Global\Doi;
use Stdnum\Global\Isbn10;
use Stdnum\Global\Isbn13;
use Stdnum\Global\Issn;
use Stdnum\Global\IssnFormat;
use Stdnum\Online\Internal\DoiPath;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;

/** @see https://api.crossref.org/swagger-ui/index.html */
final readonly class CrossrefClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'Crossref REST v1';
    private const URL = 'https://api.crossref.org/v1/';
    private const SELECT = '&select=DOI,ISSN,issn-type,type,ISBN';
    private const HEADERS = ['User-Agent' => 'php-stdnum'];
    private const ROWS = 20;

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /** @return Result<Agency> */
    public function agency(#[SensitiveParameter] Doi $doi): Result
    {
        $path = DoiPath::encode($doi);
        if ($path === null) {
            return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
        }

        return $this->transport->json(
            self::SOURCE,
            self::URL.'works/'.$path.'/agency',
            static function (#[SensitiveParameter] stdClass $root) use ($doi): Agency|Outcome {
                $data = self::message($root, 'work-agency');
                if ($data instanceof Outcome) {
                    return $data;
                }
                $agency = $data->agency ?? null;
                $id = $agency instanceof stdClass ? self::token($agency->id ?? null) : null;

                return self::doi($data)?->value === $doi->value && $id !== null
                    ? new Agency($doi, $id) : Outcome::Malformed;
            },
            16384,
            self::HEADERS,
            // The route sends the same reply when its own query to doi.org fails.
            signal: static fn (int $status, #[SensitiveParameter] ?string $body): ?Outcome => self::missing($status, $body) ? Outcome::Unknown : null,
        );
    }

    private static function missing(int $status, #[SensitiveParameter] ?string $body): bool
    {
        return $status === 404 && $body === 'Resource not found.';
    }

    /** An expired or invalid cursor also has status 404. Start again from the first page. */
    private static function staleCursor(int $status, #[SensitiveParameter] ?string $body): ?Outcome
    {
        $errors = $status === 404 ? Fields::object($body)->message ?? null : null;
        $error = is_array($errors) ? $errors[0] ?? null : null;

        return $error instanceof stdClass && in_array($error->type ?? null, ['cursor-expired', 'cursor-invalid'], true)
            ? Outcome::ServiceError : null;
    }

    /** @return Result<Work> */
    public function work(#[SensitiveParameter] Doi $doi): Result
    {
        // Commas delimit multiple filters, even after query decoding.
        if (str_contains($doi->value, ',')) {
            return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
        }

        return $this->transport->json(
            self::SOURCE,
            self::URL.'works?filter=doi:'.rawurlencode($doi->value).'&rows=1'.self::SELECT,
            static function (#[SensitiveParameter] stdClass $root) use ($doi): Work|Outcome {
                $list = self::workList($root);
                if ($list instanceof Outcome) {
                    return $list;
                }
                [$total, $items] = $list;
                $row = Fields::single($total, $items);
                if ($row instanceof Outcome) {
                    return $row;
                }
                $work = self::readWork($row);

                return $work?->doi->value === $doi->value ? $work : Outcome::Malformed;
            },
            65536,
            self::HEADERS,
        );
    }

    /** @return Result<Journal> */
    public function journal(#[SensitiveParameter] Issn $issn): Result
    {
        return $this->transport->json(
            self::SOURCE,
            self::URL.'journals/'.$issn->format(IssnFormat::Separated),
            static function (#[SensitiveParameter] stdClass $root) use ($issn): Journal|Outcome {
                $data = self::message($root, 'journal');
                if ($data instanceof Outcome) {
                    return $data;
                }
                [$serials, $partial] = self::serials($data);

                return $serials !== null && self::contains($serials, $issn)
                    ? new Journal($issn, $serials, $partial) : Outcome::Malformed;
            },
            131072,
            self::HEADERS,
            signal: static fn (int $status, #[SensitiveParameter] ?string $body): ?Outcome => self::missing($status, $body) ? Outcome::NotFound : null,
        );
    }

    /**
     * List one page of works that report this ISSN. A Found page can be empty.
     *
     * @return Result<Works>
     */
    public function works(#[SensitiveParameter] Issn $issn, #[SensitiveParameter] ?string $cursor = null): Result
    {
        return $this->search(
            $issn,
            $cursor,
            static fn (#[SensitiveParameter] array $page): Works => new Works($issn, ...$page),
        );
    }

    /**
     * Search the ISBN metadata of works, including chapters that inherit a book ISBN.
     * Each retained work must explicitly report the same ISBN at the same length.
     * A Found page can be empty.
     *
     * @return Result<IsbnWorks>
     *
     * @see https://www.crossref.org/documentation/retrieve-metadata/rest-api/rest-api-filters/
     */
    public function worksByIsbn(#[SensitiveParameter] Isbn10|Isbn13 $isbn, #[SensitiveParameter] ?string $cursor = null): Result
    {
        return $this->search(
            $isbn,
            $cursor,
            static fn (#[SensitiveParameter] array $page): IsbnWorks => new IsbnWorks($isbn, ...$page),
        );
    }

    /**
     * @template T of Works|IsbnWorks
     * @param Closure(array{list<Work>, int, ?string, bool}): T $record
     * @return Result<T>
     */
    private function search(
        #[SensitiveParameter] Issn|Isbn10|Isbn13 $query,
        #[SensitiveParameter] ?string $cursor,
        #[SensitiveParameter] Closure $record,
    ): Result {
        if ($cursor !== null && ! self::validCursor($cursor)) {
            return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
        }

        $path = $query instanceof Issn
            ? 'journals/'.$query->format(IssnFormat::Separated).'/works?'
            : 'works?filter=isbn:'.$query->value.'&';

        return $this->transport->json(
            self::SOURCE,
            self::URL.$path.'rows='.self::ROWS.self::SELECT.'&cursor='.($cursor === null ? '*' : rawurlencode($cursor)),
            static function (#[SensitiveParameter] stdClass $root) use ($query, $cursor, $record): object {
                $page = self::page($root, $query, $cursor);

                return $page instanceof Outcome ? $page : $record($page);
            },
            262144,
            self::HEADERS,
            signal: self::staleCursor(...),
        );
    }

    private static function validCursor(#[SensitiveParameter] string $cursor): bool
    {
        return strlen($cursor) <= 8192 && preg_match('~^[0-9A-Za-z+/=_-]+$~D', $cursor) === 1;
    }

    /** @return array{list<Work>, int, ?string, bool}|Outcome */
    private static function page(#[SensitiveParameter] stdClass $root, #[SensitiveParameter] Issn|Isbn10|Isbn13 $query, #[SensitiveParameter] ?string $cursor): array|Outcome
    {
        $list = self::workList($root);
        if ($list instanceof Outcome) {
            return $list;
        }
        [$total, $items, $next] = $list;
        if (count($items) > self::ROWS) {
            return Outcome::Malformed;
        }
        $more = count($items) === self::ROWS && $total > self::ROWS;
        $continuation = $more && is_string($next) && self::validCursor($next) && $next !== $cursor ? $next : null;
        // The last page has no cursor, even when it is full. A first page below the total cannot be the last.
        $ended = $cursor !== null && $next === null;
        $partial = ($more && $continuation === null && ! $ended) || ($cursor === null && count($items) < min($total, self::ROWS));
        $works = [];
        foreach ($items as $item) {
            $work = self::readWork($item);
            if ($work === null || ! self::matches($work, $query)) {
                $partial = true;
                continue;
            }
            $key = $work->doi->value;
            if (array_key_exists($key, $works) && $works[$key] != $work) {
                $works[$key] = null;
                $partial = true;
                continue;
            }
            $works[$key] = $work;
            $partial = $partial || $work->partial;
        }

        return [array_values(array_filter($works)), $total, $continuation, $partial];
    }

    private static function matches(#[SensitiveParameter] Work $work, #[SensitiveParameter] Issn|Isbn10|Isbn13 $query): bool
    {
        if ($query instanceof Issn) {
            return self::contains($work->serials ?? [], $query);
        }
        foreach ($work->isbns ?? [] as $isbn) {
            if ($isbn->value === $query->value) {
                return true;
            }
        }

        return false;
    }

    private static function message(#[SensitiveParameter] stdClass $root, string $kind): stdClass|Outcome
    {
        if (($root->status ?? null) === 'failed') {
            return Outcome::ServiceError;
        }

        return ($root->status ?? null) === 'ok' && ($root->{'message-type'} ?? null) === $kind
            && ($root->message ?? null) instanceof stdClass ? $root->message : Outcome::Malformed;
    }

    /** @return array{int, list<mixed>, mixed}|Outcome */
    private static function workList(#[SensitiveParameter] stdClass $root): array|Outcome
    {
        $data = self::message($root, 'work-list');
        if ($data instanceof Outcome) {
            return $data;
        }
        $items = $data->items ?? null;
        $total = $data->{'total-results'} ?? null;
        if (! is_array($items) || ! array_is_list($items) || ! is_int($total) || $total < count($items)) {
            return Outcome::Malformed;
        }

        return [$total, $items, $data->{'next-cursor'} ?? null];
    }

    private static function token(#[SensitiveParameter] mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9._-]{1,128}$/D', $value) === 1 ? $value : null;
    }

    private static function doi(#[SensitiveParameter] stdClass $item): ?Doi
    {
        return is_string($item->DOI ?? null) ? Doi::tryParse($item->DOI) : null;
    }

    private static function readWork(#[SensitiveParameter] mixed $item): ?Work
    {
        if (! $item instanceof stdClass || ($doi = self::doi($item)) === null) {
            return null;
        }
        [$serials, $partial] = self::serials($item);
        $type = self::token($item->type ?? null);
        [$isbns, $incomplete] = self::isbns($item);

        return new Work($doi, $type, $serials, $partial || $incomplete || $type === null, $isbns);
    }

    /** @return array{list<Isbn10|Isbn13>|null, bool} */
    private static function isbns(#[SensitiveParameter] stdClass $item): array
    {
        if (! is_array($item->ISBN ?? null)) {
            return [null, property_exists($item, 'ISBN')];
        }
        $values = [];
        $partial = false;
        foreach ($item->ISBN as $raw) {
            $isbn = is_string($raw) ? (Isbn10::tryParse($raw) ?? Isbn13::tryParse($raw)) : null;
            if ($isbn === null) {
                $partial = true;
                continue;
            }
            $values[$isbn->value] = $isbn;
        }

        return [array_values($values), $partial];
    }

    /** @param list<Serial> $serials */
    private static function contains(#[SensitiveParameter] array $serials, #[SensitiveParameter] Issn $issn): bool
    {
        foreach ($serials as $serial) {
            if ($serial->issn->value === $issn->value) {
                return true;
            }
        }

        return false;
    }

    /** @return array{list<Serial>|null, bool} */
    private static function serials(#[SensitiveParameter] stdClass $data): array
    {
        if (! is_array($data->ISSN ?? null)) {
            return [null, property_exists($data, 'ISSN') || isset($data->{'issn-type'})];
        }
        $values = $media = [];
        $types = $data->{'issn-type'} ?? [];
        $partial = ! is_array($types);
        foreach ($data->ISSN as $raw) {
            $issn = is_string($raw) ? Issn::tryParse($raw) : null;
            if ($issn === null) {
                $partial = true;
                continue;
            }
            $values[$issn->value] = $issn;
        }
        foreach (is_array($types) ? $types : [] as $entry) {
            $raw = $entry instanceof stdClass ? ($entry->value ?? null) : null;
            $id = is_string($raw) ? Issn::tryParse($raw)?->value : null;
            if (! $entry instanceof stdClass || $id === null || ! isset($values[$id])) {
                $partial = true;
                continue;
            }
            $medium = $entry->type ?? null;
            if ($medium === null) {
                continue;
            }
            if (! in_array($medium, ['print', 'electronic', 'linking', 'pissn', 'eissn', 'lissn'], true)
                || (array_key_exists($id, $media) && $media[$id] !== $medium)) {
                $media[$id] = null;
                $partial = true;
                continue;
            }
            $media[$id] = $medium;
        }
        $serials = [];
        foreach ($values as $id => $issn) {
            $serials[] = new Serial($issn, $media[$id] ?? null);
        }

        return [$serials, $partial];
    }
}

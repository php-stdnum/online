<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\Global\Doi;
use Stdnum\Global\Isbn10;
use Stdnum\Global\Isbn13;
use Stdnum\Global\Issn;
use Stdnum\Online\Crossref\CrossrefClient;
use Stdnum\Online\Crossref\Work;
use Stdnum\Online\Outcome;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic Crossref v1 messages (https://api.crossref.org/swagger-ui/index.html).
// For ISSN bodies 000000n the MOD11 controls are (11 - 2n) mod 11.
function crossrefMessage(string $type, array $message): array
{
    return ['status' => 'ok', 'message-type' => $type, 'message' => $message];
}

function crossrefList(array $items, ?int $total = null, ?string $cursor = null): array
{
    return crossrefMessage('work-list', [
        'items' => $items, 'total-results' => $total ?? count($items), 'next-cursor' => $cursor,
    ]);
}

function crossrefWork(): array
{
    return [
        'DOI' => '10.1234/EXAMPLE', 'type' => 'journal-article',
        'ISSN' => ['0000-0019', '0000-0027', '0000-0035', '00000019'],
        'issn-type' => [
            ['value' => '00000027', 'type' => 'electronic'],
            ['type' => 'print', 'value' => '0000-0019'],
            ['value' => '0000-0035', 'type' => null],
        ],
        'abstract' => 'OMIT',
    ];
}

it('looks up only the requested DOI agency and encodes the opaque suffix once', function (): void {
    $agency = ['DOI' => '10.1234/A/?#%2F', 'agency' => ['id' => 'datacite']];
    $http = new FakeHttp(
        crossrefMessage('work-agency', $agency),
        crossrefMessage('work-agency', ['DOI' => '10.1234/other'] + $agency),
        crossrefMessage('work-agency', ['DOI' => '10.1234/a/?#%2f']),
        crossrefMessage('work', $agency),
        ['status' => 'failed'] + crossrefMessage('work-agency', $agency),
    );
    $client = new CrossrefClient($http->transport());
    $doi = new Doi('10.1234/a/?#%2f');
    expect($http->requests)->toBe([]);
    $result = $client->agency($doi);
    expect($result->value->id)->toBe('datacite')
        ->and($result->value->doi->value)->toBe($doi->value)
        ->and($http->requests)->toHaveCount(1)
        ->and((string) $http->requests[0]->getUri())->toBe('https://api.crossref.org/v1/works/10.1234/a%2F%3F%23%252f/agency')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($http->requests[0]->getHeaderLine('User-Agent'))->toBe('php-stdnum')
        ->and($client->agency($doi)->outcome)->toBe(Outcome::Malformed)
        ->and($client->agency($doi)->outcome)->toBe(Outcome::Malformed)
        ->and($client->agency($doi)->outcome)->toBe(Outcome::Malformed)
        ->and($client->agency($doi)->outcome)->toBe(Outcome::ServiceError);
});

it('matches a Crossref work by its own DOI and joins media by ISSN without assuming array order', function (): void {
    $http = new FakeHttp(
        crossrefList([crossrefWork()]),
        crossrefList([['DOI' => '10.1234/example']]),
        crossrefList([['ISSN' => [] ,'issn-type' => []] + crossrefWork()]),
        crossrefList([['DOI' => '10.1234/a&#?=']]),
    );
    $client = new CrossrefClient($http->transport());
    $doi = new Doi('10.1234/example');
    $result = $client->work($doi);
    $work = $result->value;
    ServiceAssertions::assertRedacted($result->value, '10.1234/example', 'journal-article');
    expect((string) $http->requests[0]->getUri())->toBe('https://api.crossref.org/v1/works?filter=doi:10.1234%2Fexample&rows=1&select=DOI,ISSN,issn-type,type,ISBN')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($http->requests[0]->getHeader('User-Agent'))->toBe(['php-stdnum'])
        ->and($result->source)->toContain('Crossref')
        ->and($work->doi->value)->toBe($doi->value)
        ->and($work->type)->toBe('journal-article')
        ->and($work->serials)->toHaveCount(3)
        ->and($work->serials[0]->issn->value)->toBe('00000019')
        ->and($work->serials[0]->medium)->toBe('print')
        ->and($work->serials[1]->medium)->toBe('electronic')
        ->and($work->serials[2]->medium)->toBeNull()
        ->and($work->partial)->toBeFalse()
        ->and(serialize($result))->not->toContain('OMIT')
        ->and($client->work($doi)->value->serials)->toBeNull()
        ->and($client->work($doi)->value->serials)->toBe([])
        ->and($client->work(new Doi('10.1234/a&#?='))->value->doi->value)->toBe('10.1234/a&#?=')
        ->and((string) $http->requests[3]->getUri())->toContain('filter=doi:10.1234%2Fa%26%23%3F%3D&rows=1');
});

it('separates provider misses from wrong DOI keys, contradictions, ambiguity and unavailability', function (): void {
    $http = new FakeHttp(
        crossrefList([]),
        new Response(404, [], 'Resource not found.'),
        crossrefList([crossrefWork()], 2),
        crossrefList([['DOI' => '10.1234/other'] + crossrefWork()]),
        crossrefList([], 1),
        crossrefList([crossrefWork()], 0),
        new Response(503),
    );
    $client = new CrossrefClient($http->transport());
    $doi = new Doi('10.1234/example');
    foreach ([Outcome::NotFound, Outcome::Unavailable, Outcome::Ambiguous, Outcome::Malformed, Outcome::Malformed, Outcome::Malformed, Outcome::Unavailable] as $expected) {
        expect($client->work($doi)->outcome)->toBe($expected);
    }
    expect($http->requests)->toHaveCount(7);
});

it('retains a journal only for an exact valid ISSN, with incomplete media marked separately', function (): void {
    $data = crossrefWork();
    $data['ISSN'][] = '0000-0001';
    $data['issn-type'][] = ['value' => '0000-0019', 'type' => 'electronic'];
    $data['issn-type'][] = ['value' => '0000-0043', 'type' => 'print'];
    $http = new FakeHttp(
        crossrefMessage('journal', $data),
        crossrefMessage('journal', $data),
        crossrefMessage('journal', ['ISSN' => ['00000019']]),
    );
    $client = new CrossrefClient($http->transport());
    $journal = $client->journal(new Issn('00000027'))->value;
    expect((string) $http->requests[0]->getUri())->toBe('https://api.crossref.org/v1/journals/0000-0027')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($http->requests[0]->getHeader('User-Agent'))->toBe(['php-stdnum'])
        ->and($journal->issn->value)->toBe('00000027')
        ->and($journal->partial)->toBeTrue()
        ->and($journal->serials)->toHaveCount(3)
        ->and($journal->serials[0]->medium)->toBeNull()
        ->and($journal->serials[1]->medium)->toBe('electronic')
        ->and($client->journal(new Issn('00000043'))->outcome)->toBe(Outcome::Malformed)
        ->and($client->journal(new Issn('00000019'))->value->serials[0]->medium)->toBeNull();
});

it('paginates raw journal candidates once per call and checks every work against the original ISSN', function (): void {
    $items = array_map(fn (int $n) => ['DOI' => '10.1234/'.$n] + crossrefWork(), range(1, 20));
    $items[1]['DOI'] = 'bad';
    $items[2]['ISSN'] = ['0000-0035'];
    $items[3] = $items[4];
    $http = new FakeHttp(
        crossrefList($items, 21, 'A+/='),
        crossrefList([crossrefWork()], 21, 'ignored'),
        crossrefList([]),
        crossrefList($items, 21, 'https://other.invalid/private'),
    );
    $client = new CrossrefClient($http->transport());
    $issn = new Issn('0000-0027');
    $page = $client->works($issn)->value;
    $endpoint = 'https://api.crossref.org/v1/journals/0000-0027/works?rows=20&select=DOI,ISSN,issn-type,type,ISBN&cursor=';
    expect($http->requests)->toHaveCount(1)
        ->and((string) $http->requests[0]->getUri())->toBe($endpoint.'*')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($http->requests[0]->getHeader('User-Agent'))->toBe(['php-stdnum'])
        ->and($page->issn)->toBe($issn)
        ->and($page->works)->toHaveCount(17)
        ->and($page->works[0]->doi->value)->toBe('10.1234/1')
        ->and($page->works[1]->doi->value)->toBe('10.1234/5')
        ->and($page->totalCandidates)->toBe(21)
        ->and($page->partial)->toBeTrue()
        ->and($page->nextCursor)->toBe('A+/=');
    $last = $client->works($issn, $page->nextCursor)->value;
    expect((string) $http->requests[1]->getUri())->toBe($endpoint.'A%2B%2F%3D')
        ->and($last->nextCursor)->toBeNull()
        ->and($last->partial)->toBeFalse()
        ->and($last->works)->toHaveCount(1)
        ->and($client->works($issn)->value->works)->toBe([])
        ->and($client->works($issn)->value->nextCursor)->toBeNull();
});

it('rejects unsafe path segments, filter separators and unbounded Crossref cursors locally', function (): void {
    $http = new FakeHttp();
    $client = new CrossrefClient($http->transport());
    $issn = new Issn('00000027');
    expect($client->agency(new Doi('10.1234/..'))->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->work(new Doi('10.1234/a,b'))->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->works($issn, 'https://other.invalid/')->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->works($issn, str_repeat('a', 8193))->outcome)->toBe(Outcome::OutOfScope)
        ->and($http->requests)->toBe([]);
});

it('projects only agency codes and publication type tokens, even if a field holds text', function (): void {
    $http = new FakeHttp(
        crossrefMessage('work-agency', ['DOI' => '10.1234/example', 'agency' => ['id' => 'OMIT text']]),
        crossrefList([['type' => 'OMIT text'] + crossrefWork()]),
    );
    $client = new CrossrefClient($http->transport());
    $doi = new Doi('10.1234/example');
    $agency = $client->agency($doi);
    $work = $client->work($doi);
    expect($agency->outcome)->toBe(Outcome::Malformed)
        ->and($work->value->type)->toBeNull()
        ->and($work->value->partial)->toBeTrue()
        ->and(serialize([$agency,$work]))->not->toContain('OMIT');
});

// https://www.crossref.org/documentation/schema-library/markup-guide-record-types/books-and-chapters/
// ISBNs can be inherited by chapters. Synthetic body 000000006 gives MOD11 X
// and 978000000006 gives GS1 check 4. Never infer one spelling from the other.
it('keeps distinct reported ISBNs on the exact work without inferring an edition', function (): void {
    $book = ['DOI' => '10.1234/BOOK', 'type' => 'book-chapter', 'title' => 'OMIT'];
    $http = new FakeHttp(
        crossrefList([['ISBN' => ['0-000-00006-X', '9780000000064', '000000006x']] + $book]),
        crossrefList([['ISBN' => ['0000000060', 9780000000064, '978-0-000-00006-4']] + $book]),
        crossrefList([['ISBN' => '000000006X'] + $book]),
        crossrefList([$book]),
        crossrefList([['ISBN' => []] + $book]),
    );
    $client = new CrossrefClient($http->transport());
    $doi = new Doi('10.1234/book');
    $both = $client->work($doi)->value;
    $valid = $client->work($doi)->value;
    $bad = $client->work($doi)->value;
    $missing = $client->work($doi)->value;
    expect($both->isbns)->toHaveCount(2)
        ->and($both->isbns[0])->toBeInstanceOf(Isbn10::class)
        ->and($both->isbns[0]->value)->toBe('000000006X')
        ->and($both->isbns[1])->toBeInstanceOf(Isbn13::class)
        ->and($both->isbns[1]->value)->toBe('9780000000064')
        ->and($both->type)->toBe('book-chapter')
        ->and($both->partial)->toBeFalse()
        ->and($valid->isbns)->toHaveCount(1)
        ->and($valid->isbns[0]->value)->toBe('9780000000064')
        ->and($valid->partial)->toBeTrue()
        ->and($bad->isbns)->toBeNull()
        ->and($bad->partial)->toBeTrue()
        ->and($missing->isbns)->toBeNull()
        ->and($missing->partial)->toBeFalse()
        ->and($client->work($doi)->value->isbns)->toBe([])
        ->and(serialize($both))->not->toContain('OMIT');
});

// https://www.crossref.org/documentation/retrieve-metadata/rest-api/rest-api-filters/ (isbn)
it('checks the exact ISBN in each candidate and retains only unambiguous works', function (): void {
    $chapter = ['DOI' => '10.1234/chapter', 'ISBN' => ['0-000-00006-X'], 'type' => 'book-chapter'];
    $book = ['DOI' => '10.1234/book', 'ISBN' => ['9780000000064'], 'type' => 'book'];
    $http = new FakeHttp(
        crossrefList([$chapter, $chapter, $book, ['DOI' => '10.1234/no-isbn']]),
        crossrefList([$book, ['ISBN' => ['9780000000064', '000000006X']] + $chapter]),
        crossrefList([$chapter, ['type' => 'book'] + $chapter, $chapter]),
        crossrefList([]),
        crossrefList([$book], 0),
    );
    $client = new CrossrefClient($http->transport());
    $ten = new Isbn10('000000006X');
    $thirteen = new Isbn13('9780000000064');
    $legacy = $client->worksByIsbn(isbn: $ten)->value;
    $current = $client->worksByIsbn($thirteen)->value;
    $conflict = $client->worksByIsbn($ten)->value;
    expect((string) $http->requests[0]->getUri())->toBe('https://api.crossref.org/v1/works?filter=isbn:000000006X&rows=20&select=DOI,ISSN,issn-type,type,ISBN&cursor=*')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($http->requests[0]->getHeader('User-Agent'))->toBe(['php-stdnum'])
        ->and((string) $http->requests[1]->getUri())->toContain('filter=isbn:9780000000064&')
        ->and($legacy->isbn)->toBe($ten)
        ->and($legacy->totalCandidates)->toBe(4)
        ->and($legacy->works)->toHaveCount(1)
        ->and($legacy->works[0]->doi->value)->toBe('10.1234/chapter')
        ->and($legacy->partial)->toBeTrue()
        ->and($current->isbn)->toBe($thirteen)
        ->and($current->works)->toHaveCount(2)
        ->and($current->works[0]->doi->value)->toBe('10.1234/book')
        ->and($current->works[0]->isbns[0]->value)->toBe('9780000000064')
        ->and($current->works[1]->doi->value)->toBe('10.1234/chapter')
        ->and($current->works[0]->type)->toBe('book')
        ->and($current->works[1]->type)->toBe('book-chapter')
        ->and($current->partial)->toBeFalse()
        ->and($conflict->partial)->toBeTrue()
        ->and($conflict->works)->toBe([])
        ->and($client->worksByIsbn($ten)->value->works)->toBe([])
        ->and($client->worksByIsbn($thirteen)->outcome)->toBe(Outcome::Malformed);
});

it('bounds ISBN pages and requires the caller to supply a safe continuation', function (): void {
    $items = array_map(fn (int $i) => ['DOI' => '10.1234/'.$i, 'ISBN' => ['000000006X'], 'type' => 'book'], range(1, 20));
    $page = crossrefList($items, 40, 'A+/=');
    $http = new FakeHttp($page, $page, crossrefList([...$items, $items[0]]));
    $client = new CrossrefClient($http->transport());
    $isbn = new Isbn10('000000006X');
    expect($client->worksByIsbn($isbn, 'bad&query=1')->outcome)->toBe(Outcome::OutOfScope)
        ->and($http->requests)->toBe([]);
    $first = $client->worksByIsbn($isbn)->value;
    expect($first->nextCursor)->toBe('A+/=')
        ->and($first->partial)->toBeFalse()
        ->and($http->requests)->toHaveCount(1);
    $second = $client->worksByIsbn($isbn, cursor: $first->nextCursor)->value;
    expect((string) $http->requests[1]->getUri())->toEndWith('&cursor=A%2B%2F%3D')
        ->and($second->nextCursor)->toBeNull()
        ->and($second->partial)->toBeTrue()
        ->and($client->worksByIsbn($isbn)->outcome)->toBe(Outcome::Malformed);
});

it('reports serials and ISBNs of a work in the same way for every query', function (): void {
    $complete = ['DOI' => '10.1234/a', 'type' => 'book-chapter', 'ISBN' => ['000000006X'],
        'ISSN' => ['0000-0027'], 'issn-type' => [['value' => '0000-0027', 'type' => 'print']]];
    $plain = ['DOI' => '10.1234/b', 'type' => 'book-chapter', 'ISBN' => ['000000006X']];
    $serial = ['DOI' => '10.1234/c', 'type' => 'journal-article', 'ISSN' => ['0000-0027']];
    $http = new FakeHttp(crossrefList([$complete, $serial]), crossrefList([$complete, $plain]), crossrefList([$complete]));
    $client = new CrossrefClient($http->transport());
    $bySerial = $client->works(new Issn('0000-0027'))->value->works;
    $byBook = $client->worksByIsbn(new Isbn10('000000006X'))->value->works;
    foreach ([$bySerial[0], $byBook[0], $client->work(new Doi('10.1234/a'))->value] as $work) {
        expect($work->isbns[0]->value)->toBe('000000006X')
            ->and($work->serials[0]->issn->value)->toBe('00000027')
            ->and($work->serials[0]->medium)->toBe('print')
            ->and($work->partial)->toBeFalse();
    }
    // Null now always means that the work itself reports no such list.
    expect($bySerial[1]->isbns)->toBeNull()->and($byBook[1]->serials)->toBeNull()
        ->and($bySerial[1]->partial)->toBeFalse()->and($byBook[1]->partial)->toBeFalse();
});

// Crossref returns no cursor after the last page, which can itself be full.
it('accepts a full final page and flags a first page that cannot be continued', function (): void {
    $items = array_map(fn (int $i) => ['DOI' => '10.1234/'.$i, 'ISBN' => ['000000006X'], 'type' => 'book'], range(1, 20));
    $http = new FakeHttp(
        crossrefList($items, 40),
        crossrefList($items, 40),
        crossrefList($items, 40, 'bad cursor'),
        crossrefList(array_slice($items, 0, 7), 40, 'B'),
    );
    $client = new CrossrefClient($http->transport());
    $isbn = new Isbn10('000000006X');
    $final = $client->worksByIsbn($isbn, 'A')->value;
    expect($final->works)->toHaveCount(20)->and($final->nextCursor)->toBeNull()->and($final->partial)->toBeFalse()
        ->and($client->worksByIsbn($isbn)->value->partial)->toBeTrue()
        ->and($client->worksByIsbn($isbn, 'A')->value->partial)->toBeTrue()
        ->and($client->worksByIsbn($isbn)->value->partial)->toBeTrue();
});

// Crossref OpenAPI 4.11.3 gives the 404 for journals and agencies. Its public source shows the plain
// text, and that the agency route also answers 404 when its own query to doi.org fails.
it('reads Crossref misses in the documented form of each route', function (string $body, Outcome $journal, Outcome $agency, Outcome $page) {
    $http = new FakeHttp(...array_map(fn () => new Response(404, [], $body), range(1, 4)));
    $client = new CrossrefClient($http->transport());
    expect($client->journal(new Issn('0000-0027'))->outcome)->toBe($journal)
        ->and($client->agency(new Doi('10.1234/example'))->outcome)->toBe($agency)
        ->and($client->works(new Issn('0000-0027'), 'A')->outcome)->toBe($page)
        ->and($client->worksByIsbn(new Isbn10('000000006X'), 'A')->outcome)->toBe($page);
})->with([
    ['Resource not found.', Outcome::NotFound, Outcome::Unknown, Outcome::Unavailable],
    ['Resource not found. The gateway could not reach its upstream.', Outcome::Unavailable, Outcome::Unavailable, Outcome::Unavailable],
    ['{"status":"error","message-type":"route-not-found","message-version":"1.0.0","message":"Route not found"}', Outcome::Unavailable, Outcome::Unavailable, Outcome::Unavailable],
    ['{"status":"failed","message-type":"resource-failure","message":[{"type":"cursor-expired"}]}', Outcome::Unavailable, Outcome::Unavailable, Outcome::ServiceError],
    ['{"status":"failed","message-type":"resource-failure","message":[{"type":"cursor-invalid"}]}', Outcome::Unavailable, Outcome::Unavailable, Outcome::ServiceError],
    ['<html>Resource not found.</html>', Outcome::Unavailable, Outcome::Unavailable, Outcome::Unavailable],
    ['', Outcome::Unavailable, Outcome::Unavailable, Outcome::Unavailable],
]);

it('reads a Crossref miss only with status 404', function (int $status, Outcome $expected) {
    $http = new FakeHttp(new Response($status, [], 'Resource not found.'), new Response($status, [], 'Resource not found.'));
    $client = new CrossrefClient($http->transport());
    expect($client->journal(new Issn('0000-0027'))->outcome)->toBe($expected)
        ->and($client->agency(new Doi('10.1234/example'))->outcome)->toBe($expected);
})->with([[400, Outcome::ServiceError], [410, Outcome::ServiceError], [503, Outcome::Unavailable]]);

it('keeps suffix slashes inside a single Crossref DOI argument in the path and the filter', function () {
    $name = '10.1234/a/b/c';
    $http = new FakeHttp(
        crossrefMessage('work-agency', ['DOI' => $name, 'agency' => ['id' => 'crossref']]),
        crossrefList([['DOI' => $name]]),
    );
    $client = new CrossrefClient($http->transport());
    $doi = new Doi('https://doi.org/10.1234/A%2Fb%2Fc');
    expect($client->agency(new Doi('https://doi.org/10.1234/a%2F..%2Fb'))->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->agency($doi)->value->id)->toBe('crossref')
        ->and($client->work($doi)->value->doi->value)->toBe($name)
        ->and($http->requests)->toHaveCount(2)
        ->and((string) $http->requests[0]->getUri())->toBe('https://api.crossref.org/v1/works/10.1234/a%2Fb%2Fc/agency')
        ->and((string) $http->requests[1]->getUri())->toBe('https://api.crossref.org/v1/works?filter=doi:10.1234%2Fa%2Fb%2Fc&rows=1&select=DOI,ISSN,issn-type,type,ISBN');
});

it('reports a Crossref transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new CrossrefClient($http->transport()))->work(new Doi('10.1234/example'));
    ServiceAssertions::assertTransportFailure($result, $http);
});

it('requires both the Crossref total and the result list', function (array $fields) {
    $http = new FakeHttp(crossrefMessage('work-list', $fields));
    $result = (new CrossrefClient($http->transport()))->work(new Doi('10.1234/example'));
    expect($result->outcome)->toBe(Outcome::Malformed)->and($result->value)->toBeNull();
})->with([
    'missing total' => [['items' => []]],
    'missing list' => [['total-results' => 0]],
    'null total' => [['total-results' => null, 'items' => []]],
    'null list' => [['total-results' => 0, 'items' => null]],
]);

function projectCrossrefWork(array $fields): Work
{
    $work = array_filter($fields + ['DOI' => '10.1234/a', 'type' => 'journal-article', 'ISSN' => ['0000-0027']], static fn ($value) => $value !== 'OMITTED');
    $http = new FakeHttp(crossrefList([$work]));

    return (new CrossrefClient($http->transport()))->work(new Doi('10.1234/a'))->value;
}

// Media without the list they describe are a gap in the record.
it('marks a work partial when its media come without an ISSN list', function () {
    $work = projectCrossrefWork(['ISSN' => 'OMITTED', 'issn-type' => [['value' => '0000-0027', 'type' => 'print']]]);
    expect($work->serials)->toBeNull()->and($work->partial)->toBeTrue();
});

// A media field in another shape is a gap, not an absent field.
it('marks a work partial when its media are not a list', function () {
    $work = projectCrossrefWork(['issn-type' => 'print']);
    expect($work->serials[0]->medium)->toBeNull()->and($work->partial)->toBeTrue();
});

// Every Crossref work has a type.
it('marks a work without a type partial', function () {
    $work = projectCrossrefWork(['type' => 'OMITTED']);
    expect($work->type)->toBeNull()->and($work->partial)->toBeTrue();
});

// The schema also names the media pissn, eissn and lissn.
it('keeps each documented medium of an ISSN', function (string $medium) {
    $work = projectCrossrefWork(['issn-type' => [['value' => '0000-0027', 'type' => $medium]]]);
    expect($work->serials[0]->medium)->toBe($medium)->and($work->partial)->toBeFalse();
})->with(['print', 'electronic', 'linking', 'pissn', 'eissn', 'lissn']);

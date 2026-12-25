<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Stdnum\Online\Anaf\AnafClient;
use Stdnum\Online\Anaf\Batch;
use Stdnum\Online\Anaf\Entry;
use Stdnum\Online\Anaf\FileGate;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;
use Stdnum\RO\Vat;
use Stdnum\Tests\Online\FakeHttp;

// Synthetic D300 vectors from tests/RO/Vat and an independently formed ONRC number.
// Shapes and meanings follow doc_WS_V9.txt, not the separate e-invoice endpoint.
function anafRow(int|string $cui = 19, string $date = '2024-02-29'): array
{
    return [
        'date_generale' => ['cui' => $cui, 'data' => $date, 'statusRO_e_Factura' => true, 'nrRegCom' => 'J2025511587000', 'cod_CAEN' => '0123','adresa' => 'PRIVATE'],
        'inregistrare_scop_Tva' => ['scpTVA' => false],
        'inregistrare_RTVAI' => ['statusTvaIncasare' => true],
        'stare_inactiv' => ['statusInactivi' => false],
    ];
}

function anafReply(array $found = [], array $notFound = []): array
{
    return ['cod' => 200, 'message' => 'SUCCESS', 'found' => $found, 'notFound' => $notFound];
}

beforeEach(function () {
    $this->path = realpath(sys_get_temp_dir()).'/anaf-'.bin2hex(random_bytes(12)).'/budget';
    mkdir(dirname($this->path), 0700);
    $this->tick = 1_990_000_000;
    $this->gate = new FileGate($this->path, fn () => $this->tick);
    expect(FileGate::initialize($this->path))->toBeTrue();
});

afterEach(function () {
    if (is_file($this->path)) {
        unlink($this->path);
    }
    rmdir(dirname($this->path));
});

it('posts a single dated institution, using the explicit fiscal booleans only', function () {
    $http = new FakeHttp(anafReply([anafRow('19')]));
    $client = new AnafClient($http->transport(), $this->gate);
    $r = $client->lookup(new Vat('RO19'), '2024-02-29', institutional:true);
    expect($http->requests)->toHaveCount(1);
    $req = $http->requests[0];
    expect((string) $req->getUri())->toBe('https://webservicesp.anaf.ro/api/PlatitorTvaRest/v9/tva')
        ->and($req->getMethod())->toBe('POST')
        ->and($req->getHeader('Accept'))->toBe(['application/json'])
        ->and($req->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($req->getHeaderLine('Content-Type'))->toBe('application/json')
        ->and((string) $req->getBody())->toBe('[{"cui":19,"data":"2024-02-29"}]')
        ->and($r->source)->toBe('ANAF v9')->and($r->outcome)->toBe(Outcome::Found)
        ->and($r->value->cui->compact())->toBe('19')->and($r->value->date)->toBe('2024-02-29')
        ->and($r->value->vat)->toBeFalse()->and($r->value->cashAccounting)->toBeTrue()
        ->and($r->value->inactive)->toBeFalse()->and($r->value->eInvoice)->toBeTrue()
        ->and($r->value->tradeRegister->compact())->toBe('J2025511587000')
        ->and($r->value->reportedCaen)->toBe('0123')->and($r->value->issues)->toBe([])
        ->and(json_encode($r->value))->not->toContain('PRIVATE');
});

it('keeps correlations through missing, extra, repeated, malformed and reversed answers', function () {
    $bad = anafRow(4916);
    unset($bad['date_generale']['data'], $bad['stare_inactiv']);
    $bad['date_generale']['nrRegCom'] = 'J-bad';
    $bad['inregistrare_RTVAI']['statusTvaIncasare'] = 'false';
    $http = new FakeHttp(anafReply([anafRow(2999999980),anafRow(888880, '2024-02-27'),$bad,anafRow(777),anafRow(19)], [19,'11111110']));
    $client = new AnafClient($http->transport(), $this->gate);
    $inputs = array_map(fn ($x) => new Vat($x), ['19','4916','888880','11111110','135481468','2999999980']);
    $b = $client->batch($inputs, '2024-02-29', true)->value;
    expect($b->partial)->toBeTrue()->and(array_column($b->items, 'outcome'))->toBe([
        Outcome::Ambiguous,Outcome::Found,Outcome::Malformed,Outcome::NotFound,Outcome::Unknown,Outcome::Found,
    ])->and($b->items[5]->cui->compact())->toBe('2999999980');
    $r = $b->items[1]->record;
    expect($r->vat)->toBeFalse()->and($r->inactive)->toBeNull()->and($r->cashAccounting)->toBeNull()
        ->and($r->tradeRegister)->toBeNull()->and($r->issues)->toContain('nrRegCom', 'statusTvaIncasare', 'data', 'statusInactivi');
});

it('rejects invalid batches before taking a slot and dispatches each valid size once', function () {
    $http = new FakeHttp(anafReply(), anafReply(), anafReply());
    $client = new AnafClient($http->transport(), $this->gate);
    $ids = [];
    // Independent check digits for a synthetic consecutive pool.
    for ($i = 100;$i <= 200;$i++) {
        $digit = (10 * (5 * intdiv($i, 100) + 3 * (intdiv($i, 10) % 10) + 2 * ($i % 10)) % 11) % 10;
        $ids[] = new Vat((string) ($i * 10 + $digit));
    }
    foreach ([[],[null],['19'],[new Vat('19'),new Vat('RO19')],$ids] as $bad) {
        expect($client->batch($bad, '2024-02-29', true)->outcome)->toBe(Outcome::OutOfScope);
    }
    foreach (['2023-02-29','2024-02-29Z','2024-2-29','0000-01-01'] as $date) {
        expect($client->lookup($ids[0], $date, true)->outcome)->toBe(Outcome::OutOfScope);
    }
    expect($client->lookup($ids[0], '2024-02-29', false)->outcome)->toBe(Outcome::OutOfScope)
        ->and($http->requests)->toBe([]);
    foreach ([1, 99, 100] as $index => $size) {
        $result = $client->batch(array_slice($ids, 0, $size), '2024-02-29', true);
        expect($result->value->items)->toHaveCount($size)
            ->and($http->requests)->toHaveCount($index + 1)
            ->and($http->requests[$index]->getMethod())->toBe('POST')
            ->and($http->requests[$index]->getHeader('Accept'))->toBe(['application/json'])
            ->and($http->requests[$index]->getHeader('Content-Type'))->toBe(['application/json'])
            ->and($http->requests[$index]->getHeader('Accept-Encoding'))->toBe(['identity'])
            ->and(json_decode((string) $http->requests[$index]->getBody()))->toHaveCount($size);
        $this->tick += 1_000_000_000;
    }
});

it('separates provider absence, ambiguity, omission, service errors and failed HTTP', function ($reply, $outcome) {
    $http = new FakeHttp($reply);
    $r = (new AnafClient($http->transport(), $this->gate))->lookup(new Vat('19'), '2024-02-29', true);
    expect($r->outcome->name)->toBe($outcome)->and($r->value)->toBeNull();
})->with([
    [anafReply([], [19]),'NotFound'], [anafReply([anafRow(),anafRow()]),'Ambiguous'],
    [anafReply([anafRow('019')]),'Unknown'], [anafReply(),'Unknown'],
    [['cod' => 400,'message' => 'ERROR'],'ServiceError'], [['cod' => 200,'message' => 'SUCCESS','found' => false],'Malformed'],
    [new Response(404),'Unavailable'],[new Response(503),'Unavailable'],
    // The service was observed to send its ordinary reply with this status when it finds nothing.
    [new Response(404, [], json_encode(anafReply([], [19]))),'NotFound'],
]);

it('counts failures and shares the cooldown through fresh workers and batch calls', function ($reply, $seconds, $expected) {
    $http = new FakeHttp($reply, anafReply([anafRow()]));
    $first = (new AnafClient($http->transport(), $this->gate))->lookup(new Vat('19'), '2024-02-29', true);
    expect($first->outcome->name)->toBe($expected);
    $second = new AnafClient($http->transport(), new FileGate($this->path, fn () => $this->tick));
    expect(FileGate::initialize($this->path))->toBeFalse();
    $call = fn () => $second->batch([new Vat('19')], '2024-02-29', true);
    expect($call()->retryAfterSeconds)->toBe($seconds);
    $this->tick += $seconds * 1_000_000_000 - 1;
    expect($call()->outcome)->toBe(Outcome::LocalThrottle)->and($http->requests)->toHaveCount(1);
    $this->tick++;
    expect($call()->outcome)->toBe(Outcome::Found)->and($http->requests)->toHaveCount(2);
})->with([
    [new RuntimeException('lost'),1,'TransportError'],
    [new Response(429, ['Retry-After' => '45']),45,'Throttled'],
    [new Response(503, ['Retry-After' => 'Mon, 15 Jun 2026 12:00:12 GMT']),12,'Unavailable'],
    [new Response(429, ['Retry-After' => '0']),1,'Throttled'],
    [new Response(200, ['Retry-After' => '9'], '{"'.implode('":0,"', range(1, 1_001)).'":0}'),9,'TooLarge'],
]);

it('fails closed on a busy lock, torn state or missing file', function () {
    $http = new FakeHttp();
    $client = new AnafClient($http->transport(), $this->gate);
    $call = fn () => $client->lookup(new Vat('19'), '2024-02-29', true);
    $fp = fopen($this->path, 'r+');
    flock($fp, LOCK_EX);
    expect($call()->outcome)->toBe(Outcome::LocalThrottle);
    fclose($fp);
    $signed = static fn (string $state): string => $state.':'.hash('crc32b', $state);
    foreach ([
        '', 'invalid', 'pending', 'ready ', '5:1', '5:1:00000000', '5:2:'.hash('crc32b', '5:1'),
        $signed('05:1'), $signed('5:0'), $signed('5:-1'), $signed('-5:1'), $signed('5:01'), $signed('5'),
        $signed('9223372036854775808:1'), $signed('5:9223372036854775808'), strtoupper($signed('5:1')).'x',
    ] as $bytes) {
        file_put_contents($this->path, $bytes);
        expect($call()->outcome)->toBe(Outcome::GateFailure)
            ->and(file_get_contents($this->path))->toBe($bytes);
    }
    unlink($this->path);
    expect($call()->outcome)->toBe(Outcome::GateFailure)->and($http->requests)->toBe([]);
});

it('denies access on a failed coordinator, a clock rollback mid-send or an interrupted lease', function () {
    $http = new FakeHttp(anafReply([anafRow()]));
    $ticks = [1234,1000];
    $gate = new FileGate($this->path, static function () use (&$ticks) {
        return array_shift($ticks);
    });
    foreach ([$gate,$this->gate] as $attempt) {
        expect((new AnafClient($http->transport(), $attempt))->lookup(new Vat('19'), '2024-02-29', true)->outcome)->toBe(Outcome::GateFailure);
    }
    expect($http->requests)->toHaveCount(1);
});

it('preserves a partial-response warning when a single exact entry arrives alongside unrelated data', function () {
    $http = new FakeHttp(anafReply([anafRow(), anafRow(4916)], [888880]));
    $result = (new AnafClient($http->transport(), $this->gate))->lookup(new Vat('19'), '2024-02-29', true);
    expect($result->value->vat)->toBeFalse()
        ->and($result->value->issues)->toContain('unexpectedEntries')
        ->and(json_encode($result->value))->not->toContain('4916');
});

it('refuses non-private, linked and oversized coordination state before I/O', function () {
    $http = new FakeHttp();
    $call = fn ($path) => (new AnafClient($http->transport(), new FileGate($path)))->lookup(new Vat('19'), '2024-02-29', true);
    chmod($this->path, 0640);
    expect($call($this->path)->outcome)->toBe(Outcome::GateFailure);
    chmod($this->path, 0600);
    $link = $this->path.'.link';
    symlink($this->path, $link);
    try {
        expect($call($link)->outcome)->toBe(Outcome::GateFailure);
    } finally {
        unlink($link);
    }
    link($this->path, $link);
    try {
        expect($call($this->path)->outcome)->toBe(Outcome::GateFailure);
    } finally {
        unlink($link);
    }
    file_put_contents($this->path, str_repeat('0', 65));
    expect($call($this->path)->outcome)->toBe(Outcome::GateFailure)
        ->and($http->requests)->toBe([]);
});

// The public v9 service also returns the two collections without cod and message.
// Only a correlated record with an exact day can establish a dated fact in that shape.
it('recognizes the compact v9 reply only with both collections and no conflicting envelope', function (array $reply, Outcome $expected) {
    $http = new FakeHttp($reply);
    $answer = (new AnafClient($http->transport(), $this->gate))->lookup(new Vat('19'), '2024-02-29', true);
    expect($answer->outcome)->toBe($expected)
        ->and($answer->value?->vat)->toBe($expected === Outcome::Found ? false : null)
        ->and($http->requests)->toHaveCount(1);
})->with(function () {
    $ok = ['found' => [anafRow()], 'notFound' => []];
    $undated = $ok;
    unset($undated['found'][0]['date_generale']['data']);
    yield [$ok, Outcome::Found];
    yield [$undated, Outcome::Malformed];
    yield [['found' => [anafRow(19, '2024-02-28')]] + $ok, Outcome::Malformed];
    yield [['found' => [anafRow(4916)]] + $ok, Outcome::Unknown];
    yield [['found' => [], 'notFound' => [19]], Outcome::NotFound];
    yield [['notFound' => [19]] + $ok, Outcome::Ambiguous];
    yield [['cod' => 200] + $ok, Outcome::Malformed];
    yield [['message' => 'SUCCESS'] + $ok, Outcome::Malformed];
    yield [['message' => null, 'cod' => null] + $ok, Outcome::Malformed];
    yield [['error' => 'failure'] + $ok, Outcome::Malformed];
    yield [['found' => [anafRow()]], Outcome::Malformed];
});

// The cooldown is a duration after completion. A restarted host has a new
// monotonic origin, so an earlier reading can lie far ahead of the clock.
it('bounds the wait after a host restart by the recorded cooldown and measures it again once', function (int $uptime, ?string $header, int $seconds) {
    $http = new FakeHttp(new Response(503, $header === null ? [] : ['Retry-After' => $header]), anafReply([], [19]));
    $client = new AnafClient($http->transport(), $this->gate);
    $call = fn () => $client->lookup(new Vat('19'), '2024-02-29', true);
    $this->tick = $uptime;
    expect($call()->outcome)->toBe(Outcome::Unavailable);

    $this->tick = 60_000_000_000;
    $denied = $call();
    expect($denied->outcome)->toBe(Outcome::LocalThrottle)->and($denied->retryAfterSeconds)->toBe($seconds);
    // A second look continues the same wait instead of starting another one.
    $this->tick += $seconds * 1_000_000_000 - 1;
    expect($call()->retryAfterSeconds)->toBe(1)->and($http->requests)->toHaveCount(1);
    $this->tick++;
    expect($call()->outcome)->toBe(Outcome::NotFound)->and($http->requests)->toHaveCount(2);
})->with([
    'hundred days of uptime' => [8_640_000_000_000_000, null, 1],
    'longer provider delay' => [8_640_000_000_000_000, '45', 45],
    'clock just behind the completion' => [60_000_000_001, null, 1],
]);

it('admits a send after a restart that outlasted the recorded clock', function () {
    $http = new FakeHttp(anafReply([], [19]), anafReply([], [19]));
    $client = new AnafClient($http->transport(), $this->gate);
    $this->tick = 5_000_000_000;
    $client->lookup(new Vat('19'), '2024-02-29', true);
    $this->tick = 6_000_000_000;
    expect($client->lookup(new Vat('19'), '2024-02-29', true)->outcome)->toBe(Outcome::NotFound);
});

it('never reopens an interrupted send after a restart until an operator provisions a new budget', function () {
    file_put_contents($this->path, 'pending');
    $http = new FakeHttp(anafReply([], [19]));
    $client = new AnafClient($http->transport(), $this->gate);
    $call = fn () => $client->lookup(new Vat('19'), '2024-02-29', true)->outcome;
    foreach ([1, 60_000_000_000, 8_640_000_000_000_000] as $this->tick) {
        expect($call())->toBe(Outcome::GateFailure);
    }
    expect(FileGate::initialize($this->path))->toBeFalse()
        ->and(file_get_contents($this->path))->toBe('pending')
        ->and($http->requests)->toBe([]);

    // The documented recovery, after draining the workers and waiting.
    unlink($this->path);
    expect(FileGate::initialize($this->path))->toBeTrue()->and($call())->toBe(Outcome::NotFound);
});

it('starts the pause when the request ends, even if the request itself was long', function () {
    $start = $this->tick;
    $http = new FakeHttp(anafReply([], [19]), anafReply([], [19]));
    $ticks = [$start, $start + 5_000_000_000, $start + 5_999_999_999, $start + 6_000_000_000, $start + 6_000_000_000];
    $gate = new FileGate($this->path, static function () use (&$ticks) {
        return array_shift($ticks);
    });
    $client = new AnafClient($http->transport(), $gate);
    $outcomes = [];
    for ($i = 0; $i < 3; ++$i) {
        $outcomes[] = $client->lookup(new Vat('19'), '2024-02-29', true)->outcome;
    }
    expect($outcomes)->toBe([Outcome::NotFound, Outcome::LocalThrottle, Outcome::NotFound])
        ->and($http->requests)->toHaveCount(2);
});

it('rounds a known wait up to whole seconds', function () {
    $http = new FakeHttp(new Response(429, ['Retry-After' => '3']));
    $client = new AnafClient($http->transport(), $this->gate);
    $call = fn () => $client->lookup(new Vat('19'), '2024-02-29', true)->retryAfterSeconds;
    $call();
    $waits = [];
    foreach ([1, 999_999_999, 1, 999_999_999, 999_999_999] as $elapsed) {
        $this->tick += $elapsed;
        $waits[] = $call();
    }
    expect($waits)->toBe([3, 2, 2, 1, 1]);
});

it('returns the reply and keeps the budget closed for an extreme provider delay', function () {
    $http = new FakeHttp(new Response(200, ['Retry-After' => '99999999999999999999'], json_encode(anafReply([], [19]))));
    $client = new AnafClient($http->transport(), $this->gate);
    $call = fn () => $client->lookup(new Vat('19'), '2024-02-29', true);
    expect($call()->outcome)->toBe(Outcome::NotFound);
    foreach ([$this->tick, PHP_INT_MAX, 1] as $this->tick) {
        $next = $call();
        expect($next->outcome)->toBe(Outcome::LocalThrottle)->and($next->retryAfterSeconds)->toBeGreaterThan(9_000_000_000);
    }
    expect($http->requests)->toHaveCount(1);
});

it('requires a private directory reached without symbolic links', function () {
    $http = new FakeHttp();
    $outcome = fn (string $path) => (new AnafClient($http->transport(), new FileGate($path)))->lookup(new Vat('19'), '2024-02-29', true)->outcome;
    $directory = dirname($this->path);
    foreach ([0750, 0705, 0710, 0701] as $mode) {
        chmod($directory, $mode);
        expect($outcome($this->path))->toBe(Outcome::GateFailure)
            ->and(FileGate::initialize($directory.'/other'))->toBeFalse();
    }
    chmod($directory, 0700);
    symlink($directory, $directory.'.link');
    try {
        expect($outcome($directory.'.link/budget'))->toBe(Outcome::GateFailure)
            ->and(FileGate::initialize($directory.'.link/other'))->toBeFalse()
            ->and(FileGate::initialize('budget'))->toBeFalse()
            ->and(FileGate::initialize("$directory/a\0b"))->toBeFalse();
    } finally {
        unlink($directory.'.link');
    }
    expect($http->requests)->toBe([]);
});

// F marks natural persons, sole traders and family undertakings in the trade register.
// These examples exercise the prefix filter, which cannot verify institutional status.
// The current number is synthetic: ord(F) plus its digits gives the control 0.
it('withholds every fiscal field for an entry that the trade register does not file as an organization', function (string $number) {
    $row = anafRow();
    $row['date_generale']['nrRegCom'] = $number;
    $http = new FakeHttp(anafReply([$row]), anafReply([$row, anafRow(4916)]));
    $client = new AnafClient($http->transport(), $this->gate);
    $single = $client->lookup(new Vat('19'), '2024-02-29', true);
    expect($single->outcome)->toBe(Outcome::OutOfScope)
        ->and($single->value)->toBeNull()
        ->and(serialize($single))->not->toContain($number);
    $this->tick += 1_000_000_000;
    $batch = $client->batch([new Vat('19'), new Vat('4916')], '2024-02-29', true)->value;
    expect(array_column($batch->items, 'outcome'))->toBe([Outcome::OutOfScope, Outcome::Found])
        ->and($batch->items[0]->record)->toBeNull()
        ->and($batch->partial)->toBeFalse();
})->with(['F40/1/2020', 'f40/1/2020', 'F 40/1/2020', 'F2025000001000', 'F40/1/01.02.2020', 'F-40/1/2020', 'F/40/1/2020', 'PFA', '40/1/2020', 'X40/1/2020', 'CABINET 1/2020']);

it('can retain ANAF flags even without a parseable trade number in either method', function (array $fields, ?string $expected, array $issues) {
    $row = anafRow();
    unset($row['date_generale']['nrRegCom']);
    $row['date_generale'] += $fields + ['forma_juridica' => 'OMIT-LEGAL', 'forma_organizare' => 'OMIT-ORG'];
    $http = new FakeHttp(anafReply([$row]), anafReply([$row]));
    $client = new AnafClient($http->transport(), $this->gate);
    $key = new Vat('19');
    $date = '2024-02-29';
    expect($client->lookup($key, $date, false)->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->batch([$key], $date, false)->outcome)->toBe(Outcome::OutOfScope)
        ->and($http->requests)->toBeEmpty();

    $single = $client->lookup($key, $date, true);
    $this->tick += 1_000_000_000;
    $batch = $client->batch([$key], $date, true);
    expect($single->outcome)->toBe(Outcome::Found)
        ->and($batch->outcome)->toBe(Outcome::Found)
        ->and($batch->value->items[0]->outcome)->toBe(Outcome::Found)
        ->and($batch->value->partial)->toBe($issues !== [])
        ->and($http->requests)->toHaveCount(2);
    foreach ([$single->value, $batch->value->items[0]->record] as $record) {
        expect($record->tradeRegister?->compact())->toBe($expected)
            ->and([$record->vat, $record->cashAccounting, $record->inactive, $record->eInvoice])->toBe([false, true, false, true])
            ->and($record->issues)->toBe($issues)
            ->and(serialize($record))->not->toContain('OMIT-LEGAL')
            ->and(serialize($record))->not->toContain('OMIT-ORG');
    }
})->with([
    'absent' => [[], null, []],
    'null' => [['nrRegCom' => null], null, []],
    'empty' => [['nrRegCom' => ''], null, []],
    'blank' => [['nrRegCom' => ' '], null, []],
    'punctuation' => [['nrRegCom' => '-'], null, []],
    'non-ASCII' => [['nrRegCom' => 'Ș'], null, []],
    'cooperative' => [['nrRegCom' => 'C40/1/2020'], 'C40/1/2020', []],
    'company' => [['nrRegCom' => 'J40/1/2020'], 'J40/1/2020', []],
    'malformed C' => [['nrRegCom' => 'C. individual'], null, ['nrRegCom']],
    'malformed J' => [['nrRegCom' => 'J-bad'], null, ['nrRegCom']],
]);

it('draws no negative conclusion for one CUI from a reply that also covers other keys', function (array $found, array $notFound, Outcome $expected) {
    $http = new FakeHttp(anafReply($found, $notFound), ['found' => $found, 'notFound' => $notFound]);
    $client = new AnafClient($http->transport(), $this->gate);
    foreach (range(1, 2) as $_) {
        $result = $client->lookup(new Vat('19'), '2024-02-29', true);
        expect($result->outcome)->toBe($expected)->and($result->value)->toBeNull();
        $this->tick += 1_000_000_000;
    }
})->with(fn () => [
    'other missing key' => [[], [19, 4916], Outcome::Malformed],
    'other record' => [[anafRow(4916)], [19], Outcome::Malformed],
    'unusable missing key' => [[], [19, null], Outcome::Malformed],
    'unusable record' => [[[]], [19], Outcome::Malformed],
    'repeated own key' => [[], [19, 19], Outcome::Ambiguous],
    'only other keys' => [[anafRow(4916)], [888880], Outcome::Unknown],
    'clean miss' => [[], [19], Outcome::NotFound],
]);

it('neither sends a personal numeric code nor discloses one from a reply', function (array $found, array $notFound) {
    // Thirteen digits with an impossible month and day, so no person can hold it.
    expect(Vat::tryParse('1991399000000'))->toBeNull();

    $http = new FakeHttp(anafReply($found, $notFound), anafReply([anafRow(), ...$found], $notFound));
    $client = new AnafClient($http->transport(), $this->gate);
    $alone = $client->lookup(new Vat('19'), '2024-02-29', true);
    $this->tick += 1_000_000_000;
    $batch = $client->batch([new Vat('19'), new Vat('4916')], '2024-02-29', true);

    expect($alone->outcome)->toBe(Outcome::Unknown)
        ->and(array_column($batch->value->items, 'outcome'))->toBe([Outcome::Found, Outcome::Unknown])
        ->and($batch->value->partial)->toBeTrue()
        ->and(serialize($batch).json_encode($batch->value))->not->toContain('1991399000000');
})->with([
    'as a record' => [[anafRow(1991399000000)], []],
    'as text' => [[anafRow('1991399000000')], []],
    'as a miss' => [[], [1991399000000]],
]);

it('marks a batch partial for a foreign missing key and keeps the explicit misses', function () {
    $http = new FakeHttp(anafReply([], [19, 4916, 888880]));
    $batch = (new AnafClient($http->transport(), $this->gate))->batch([new Vat('19'), new Vat('4916')], '2024-02-29', true)->value;
    expect(array_column($batch->items, 'outcome'))->toBe([Outcome::NotFound, Outcome::NotFound])
        ->and($batch->partial)->toBeTrue();
});

it('reports an unusable e-invoice flag as unknown', function (mixed $flag) {
    $row = anafRow();
    $row['date_generale']['statusRO_e_Factura'] = $flag;
    $record = (new AnafClient((new FakeHttp(anafReply([$row])))->transport(), $this->gate))->lookup(new Vat('19'), '2024-02-29', true)->value;
    expect($record->eInvoice)->toBeNull()->and($record->issues)->toBe(['statusRO_e_Factura']);
})->with([null, 'true', 1]);

it('keeps the reported activity digits only in a plausible length', function (mixed $code, ?string $expected, array $issues) {
    $row = anafRow();
    $row['date_generale']['cod_CAEN'] = $code;
    $record = (new AnafClient((new FakeHttp(anafReply([$row])))->transport(), $this->gate))->lookup(new Vat('19'), '2024-02-29', true)->value;
    expect($record->reportedCaen)->toBe($expected)->and($record->issues)->toBe($issues);
})->with([
    ['0111', '0111', []], [111, '111', []], [null, null, []], ['', null, []],
    ['01110', null, ['cod_CAEN']], ['01.11', null, ['cod_CAEN']], ["0111\n", null, ['cod_CAEN']],
]);

// The live service answered 404 together with the documented reply when it found none of the keys.
it('reads the documented reply that accompanies a 404 and nothing else', function (string $body, Outcome $expected) {
    $client = new AnafClient((new FakeHttp(new Response(404, [], $body)))->transport(), $this->gate);
    $result = $client->lookup(new Vat('19'), '2024-02-29', true);
    expect($result->outcome)->toBe($expected)->and($result->httpStatus)->toBe(404)->and($result->value)->toBeNull();
})->with([
    'compact miss' => ['{"found":[],"notFound":[19]}', Outcome::NotFound],
    'complete miss' => ['{"cod":200,"message":"SUCCESS","found":[],"notFound":[19]}', Outcome::NotFound],
    'other key' => ['{"found":[],"notFound":[4916]}', Outcome::Unknown],
    'added key' => ['{"found":[],"notFound":[19,4916]}', Outcome::Malformed],
    'no key' => ['{"found":[],"notFound":[]}', Outcome::Unavailable],
    'found entry' => ['{"found":[{}],"notFound":[19]}', Outcome::Unavailable],
    'error payload' => ['{"cod":404,"message":"Not Found"}', Outcome::Unavailable],
    'error with collections' => ['{"cod":404,"message":"Not Found","found":[],"notFound":[19]}', Outcome::ServiceError],
    'proxy page' => ['<html>404</html>', Outcome::Unavailable],
    'empty body' => ['', Outcome::Unavailable],
    'broken JSON' => ['{"found":[],"notFound":[19]', Outcome::Unavailable],
    'list' => ['[19]', Outcome::Unavailable],
]);

it('correlates a batch without any match and still charges the shared budget', function () {
    $http = new FakeHttp(new Response(404, ['Retry-After' => '9'], '{"found":[],"notFound":[4916,"19"]}'));
    $client = new AnafClient($http->transport(), $this->gate);
    $result = $client->batch([new Vat('19'), new Vat('4916')], '2024-02-29', true);
    expect($result->outcome)->toBe(Outcome::Found)->and($result->httpStatus)->toBe(404)
        ->and($result->value->partial)->toBeFalse()
        ->and(array_map(fn ($entry) => $entry->cui->compact(), $result->value->items))->toBe(['19', '4916'])
        ->and(array_column($result->value->items, 'outcome'))->toBe([Outcome::NotFound, Outcome::NotFound])
        ->and(array_column($result->value->items, 'record'))->toBe([null, null]);
    $next = $client->lookup(new Vat('19'), '2024-02-29', true);
    expect($next->outcome)->toBe(Outcome::LocalThrottle)->and($next->retryAfterSeconds)->toBe(9)
        ->and($http->requests)->toHaveCount(1);
});

it('leaves the budget closed when the clock of the application fails after a send', function () {
    $factory = new Psr17Factory();
    $http = new FakeHttp(anafReply([], [19]), anafReply([], [19]));
    $transport = new Transport($http, $factory, $factory, static function () use ($http) {
        return $http->requests === [] ? new DateTimeImmutable('2026-06-15T12:00:00Z') : throw new RuntimeException('PRIVATE');
    });
    $call = fn (Transport $with) => (new AnafClient($with, $this->gate))->lookup(new Vat('19'), '2024-02-29', true);
    $failure = null;
    try {
        $call($transport);
    } catch (RuntimeException $error) {
        $failure = $error;
    }
    expect($failure)->toBeInstanceOf(RuntimeException::class)
        ->and($failure->getMessage())->toBe('Online observation clock failed.')
        ->and($failure->getPrevious())->toBeNull();
    $this->tick += 3_600_000_000_000;
    expect(file_get_contents($this->path))->toBe('pending')
        ->and($call($http->transport())->outcome)->toBe(Outcome::GateFailure)
        ->and($http->requests)->toHaveCount(1);
});

it('refuses an envelope with only one of the two status fields', function (array $status) {
    $http = new FakeHttp($status + ['found' => [anafRow()], 'notFound' => []]);
    $result = (new AnafClient($http->transport(), $this->gate))->lookup(new Vat('19'), '2024-02-29', true);
    expect($result->outcome)->not->toBe(Outcome::Found)->and($result->value)->toBeNull();
})->with([[['cod' => 200]], [['message' => 'SUCCESS']], [['cod' => 200, 'message' => 'ERROR']], [['cod' => 500, 'message' => 'SUCCESS']]]);

it('encodes a batch only when the application selects it', function () {
    $batch = new Batch('2024-02-29', [new Entry(new Vat('19'), Outcome::NotFound)], false);
    $result = new Result('Example', new DateTimeImmutable(), Outcome::Found, $batch);
    expect(json_encode($result, JSON_THROW_ON_ERROR))->not->toMatch('/19"|2024-02-29/')
        ->and(json_encode($result->value, JSON_THROW_ON_ERROR))
        ->toBe('{"date":"2024-02-29","items":[{"cui":"19","outcome":"not_found","record":null}],"partial":false}');
});

it('rejects repeated JSON members before correlating fiscal keys', function (string $body, int $status) {
    $http = new FakeHttp(new Response($status, [], $body));
    $result = (new AnafClient($http->transport(), $this->gate))->lookup(new Vat('19'), '2024-02-29', true);
    expect($result->outcome)->toBe($status === 404 ? Outcome::Unavailable : Outcome::Malformed)
        ->and($result->httpStatus)->toBe($status)
        ->and($result->value)->toBeNull();
})->with([
    '{"found":[{"date_generale":{"cui":19,"data":"2024-02-29"}}],"found":[],"notFound":[19]}',
    '{"found":[],"found":[{"date_generale":{"cui":19,"data":"2024-02-29"}}],"notFound":[19]}',
    '{"found":[],"notFound":[],"not\u0046ound":[19]}',
    '{"found":[],"notFound":[19],"notFound":[]}',
])->with([200, 404]);

it('distinguishes a repeated list entry from a repeated member name', function (int $status) {
    $http = new FakeHttp(
        new Response($status, [], '{"found":[],"notFound":[19,19]}'),
        new Response($status, [], '{"found":[],"notFound":[19]}'),
    );
    $client = new AnafClient($http->transport(), $this->gate);
    $key = new Vat('19');
    expect($client->lookup($key, '2024-02-29', true)->outcome)->toBe(Outcome::Ambiguous);
    $this->tick += 1_000_000_000;
    expect($client->lookup($key, '2024-02-29', true)->outcome)->toBe(Outcome::NotFound);
})->with([200, 404]);

it('retains a saturated provider delay across ANAF clients', function () {
    $http = new FakeHttp(new Response(429, ['Retry-After' => ['3', '5, '.str_repeat('9', 309)]]));
    $client = new AnafClient($http->transport(), $this->gate);
    $first = $client->lookup(new Vat('19'), '2024-02-29', true);
    $this->tick += 10_000_000_000;
    $next = new AnafClient($http->transport(), new FileGate($this->path, fn () => $this->tick));
    $batch = $next->batch([new Vat('19')], '2024-02-29', true);

    expect($first->retryAfterSeconds)->toBe(PHP_INT_MAX)
        ->and($batch->outcome)->toBe(Outcome::LocalThrottle)
        ->and($batch->retryAfterSeconds)->toBe(PHP_INT_MAX - 10)
        ->and($http->requests)->toHaveCount(1);
});

it('refuses symbolic links when creating and opening the ANAF budget', function (string $linkType) {
    $directory = dirname($this->path);
    $link = $directory.'/link';
    $target = $directory.'/other';
    $leaf = $linkType === 'leaf';
    $path = $leaf ? $link : $link.'/other';
    symlink($leaf ? $target : ($linkType === 'directory' ? $directory : $directory.'/absent'), $link);
    try {
        $created = FileGate::initialize($path);
        $http = new FakeHttp();
        $client = new AnafClient($http->transport(), new FileGate($path));
        $result = $client->lookup(new Vat('19'), '2024-02-29', true);
        expect($created)->toBeFalse()
            ->and(file_exists($target))->toBeFalse()
            ->and(is_link($link))->toBeTrue()
            ->and($result->outcome)->toBe(Outcome::GateFailure)
            ->and($http->requests)->toBe([]);
    } finally {
        unlink($link);
        if (is_file($target)) {
            unlink($target);
        }
    }
})->with(['leaf', 'directory', 'dangling directory']);

it('reads the documented reply of a miss from no other rejection', function (int $status) {
    $http = new FakeHttp(new Response($status, [], '{"found":[],"notFound":[19]}'));
    $result = (new AnafClient($http->transport(), new FileGate($this->path, static fn () => 1)))->lookup(new Vat('19'), '2024-02-29', true);
    expect($result->outcome)->toBe(Outcome::ServiceError)->and($result->httpStatus)->toBe($status);
})->with([400, 410]);

it('sends nothing when the clock of the budget reads below zero', function () {
    $http = new FakeHttp(['found' => [], 'notFound' => [19]]);
    $result = (new AnafClient($http->transport(), new FileGate($this->path, static fn () => -1)))->lookup(new Vat('19'), '2024-02-29', true);
    expect($result->outcome)->toBe(Outcome::GateFailure)
        ->and($http->requests)->toBe([])
        ->and(file_get_contents($this->path))->toBe('ready');
});

it('creates a private budget whatever the umask', function () {
    unlink($this->path);
    $previous = umask(0777);
    try {
        expect(FileGate::initialize($this->path))->toBeTrue()->and(fileperms($this->path) & 0777)->toBe(0600);
    } finally {
        umask($previous);
    }
});

it('refuses a record whose date is null in the complete reply', function () {
    $row = ['date_generale' => ['cui' => 19, 'data' => null, 'statusRO_e_Factura' => true], 'inregistrare_scop_Tva' => ['scpTVA' => true]];
    $http = new FakeHttp(['cod' => 200, 'message' => 'SUCCESS', 'found' => [$row], 'notFound' => []]);
    $result = (new AnafClient($http->transport(), new FileGate($this->path, static fn () => 1)))->lookup(new Vat('19'), '2024-02-29', true);
    expect($result->outcome)->toBe(Outcome::Malformed)->and($result->value)->toBeNull();
});

it('keeps individual records and batches out of native dumps', function () {
    $http = new FakeHttp(anafReply([anafRow('11111110')]));
    $batch = (new AnafClient($http->transport(), $this->gate))->batch([new Vat('11111110')], '2024-02-29', true)->value;
    foreach ([$batch, $batch->items[0]->record] as $value) {
        ob_start();
        try {
            var_dump($value);
            $dump = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        foreach (['2024-02-29', '11111110', 'J2025511587000'] as $witness) {
            expect(serialize($value))->toContain($witness)
                ->and(print_r($value, true))->not->toContain($witness)
                ->and($dump)->not->toContain($witness);
        }
    }
});

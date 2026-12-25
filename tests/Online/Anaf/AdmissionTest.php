<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Stdnum\Online\Anaf\AnafClient;
use Stdnum\Online\Anaf\Gate;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\RO\Vat;
use Stdnum\Tests\Online\FakeHttp;

it('validates locally before consulting a shared coordinator and propagates denials across clients', function () {
    $gate = new class () implements Gate {
        public int $calls = 0;

        public function dispatch(#[SensitiveParameter] Closure $send): Result|int|null
        {
            return match (++$this->calls) {
                1 => 37,
                2 => null,
                default => throw new RuntimeException('PRIVATE'),
            };
        }
    };
    $http = new FakeHttp();
    $one = new AnafClient($http->transport(), $gate);
    $two = new AnafClient($http->transport(), $gate);
    $day = '2024-02-29';
    $cui = new Vat('19');

    foreach ([[], [1 => $cui], [$cui, null], [$cui, new Vat('RO19')], array_fill(0, 101, $cui)] as $batch) {
        expect($one->batch($batch, $day, true)->outcome)->toBe(Outcome::OutOfScope);
    }
    expect($two->lookup($cui, '2023-02-29', true)->outcome)->toBe(Outcome::OutOfScope)
        ->and($one->lookup($cui, $day, false)->outcome)->toBe(Outcome::OutOfScope)
        ->and($gate->calls)->toBe(0);
    $denied = $one->lookup($cui, $day, true);
    expect($denied->outcome)->toBe(Outcome::LocalThrottle)
        ->and($denied->retryAfterSeconds)->toBe(37)
        ->and($denied->httpStatus)->toBeNull()
        ->and($two->batch([$cui], $day, true)->outcome)->toBe(Outcome::GateFailure);
    $failed = $one->lookup($cui, $day, true);
    expect($failed->outcome)->toBe(Outcome::GateFailure)
        ->and(serialize($failed))->not->toContain('PRIVATE')
        ->and($gate->calls)->toBe(3)
        ->and($http->requests)->toBe([]);
});

it('returns a single correlated batch through the coordinator without coalescing conflicting replies', function () {
    // One predetermined grant, for a synthetic transport only.
    $gate = new class () implements Gate {
        public ?Result $response = null;

        public function dispatch(#[SensitiveParameter] Closure $send): Result|int|null
        {
            if ($this->response !== null) {
                return 1;
            }
            return $this->response = $send();
        }
    };
    $day = '2024-02-29';
    $row = static fn ($number) => ['date_generale' => ['cui' => $number, 'data' => $day]];
    $first = $row('19');
    $first['date_generale']['cod_CAEN'] = ['unusable'];
    $first['date_generale']['statusRO_e_Factura'] = false;
    $first['inregistrare_scop_Tva'] = ['scpTVA' => true];
    $http = new FakeHttp([
        'cod' => 200, 'message' => 'SUCCESS',
        'found' => [null, $row(4916), $row('4916'), $row('019'), $first],
        'notFound' => ['888880', 888880, [], 'not-a-key'],
    ]);
    $client = new AnafClient($http->transport(), $gate);
    $ids = [new Vat('19'), new Vat('4916'), new Vat('888880'), new Vat('11111110')];
    $result = $client->batch($ids, $day, true);
    expect($gate->response)->toBe($result)
        ->and($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->date)->toBe($day)
        ->and($result->value->partial)->toBeTrue();
    $items = $result->value->items;
    expect(array_column($items, 'cui'))->toBe($ids)
        ->and(array_column($items, 'outcome'))->toBe([Outcome::Found, Outcome::Ambiguous, Outcome::Ambiguous, Outcome::Unknown])
        ->and($items[0]->record->reportedCaen)->toBeNull()
        ->and($items[0]->record->issues)->toContain('cod_CAEN', 'statusTvaIncasare', 'statusInactivi')
        ->and($items[0]->record->vat)->toBeTrue()
        ->and($items[0]->record->eInvoice)->toBeFalse()
        ->and($items[0]->record->inactive)->toBeNull()
        ->and($items[0]->record->cashAccounting)->toBeNull()
        ->and($client->lookup($ids[0], $day, true)->outcome)->toBe(Outcome::LocalThrottle)
        ->and($http->requests)->toHaveCount(1);
});

// A coordinator can keep the callback for its own records. The queried numbers must not stay reachable through it.
it('releases the queried numbers from a callback that the coordinator keeps', function () {
    $gate = new class () implements Gate {
        public ?Closure $kept = null;

        public function dispatch(#[SensitiveParameter] Closure $send): Result|int|null
        {
            $this->kept = $send;

            return $send();
        }
    };
    $number = new Vat('19');
    $reference = WeakReference::create($number);
    // The entries of a complete batch hold the numbers as well.
    $client = new AnafClient((new FakeHttp(['found' => [], 'notFound' => [19]]))->transport(), $gate);
    expect($client->batch([$number], '2024-02-29', true)->outcome)->toBe(Outcome::Found);
    unset($number);
    expect($reference->get())->toBeNull()->and(($gate->kept)()->outcome)->toBe(Outcome::GateFailure);
});

it('prevents a faulty coordinator from dispatching twice or replaying a retained callback', function () {
    $gate = new class () implements Gate {
        public Closure $stored;

        public function dispatch(#[SensitiveParameter] Closure $send): Result|int|null
        {
            $this->stored = $send;
            $send();
            return $send();
        }
    };
    $http = new FakeHttp(['cod' => 200, 'message' => 'SUCCESS', 'found' => [], 'notFound' => [19]]);
    $client = new AnafClient($http->transport(), $gate);
    $answer = $client->lookup(new Vat('19'), '2024-02-29', true);
    expect($http->requests)->toHaveCount(1)
        ->and($answer->outcome)->toBe(Outcome::GateFailure)
        ->and(($gate->stored)()->outcome)->toBe(Outcome::GateFailure)
        ->and($http->requests)->toHaveCount(1);
});

it('rejects a stale gate result and closes an unused permission when dispatch returns', function () {
    $gate = new class () implements Gate {
        public Closure $stored;

        public function dispatch(#[SensitiveParameter] Closure $send): Result|int|null
        {
            $this->stored = $send;
            return new Result('stale', new DateTimeImmutable('2024-01-01'), Outcome::NotFound);
        }
    };
    $http = new FakeHttp();
    $client = new AnafClient($http->transport(), $gate);
    expect($client->lookup(new Vat('19'), '2024-02-29', true)->outcome)->toBe(Outcome::GateFailure)
        ->and(($gate->stored)()->outcome)->toBe(Outcome::GateFailure)
        ->and($http->requests)->toBe([]);
});

it('treats a delay reported after the send as a failed coordination', function () {
    $gate = new class () implements Gate {
        public function dispatch(#[SensitiveParameter] Closure $send): Result|int|null
        {
            $send();

            return 5;
        }
    };
    $http = new FakeHttp(['cod' => 200, 'message' => 'SUCCESS', 'found' => [], 'notFound' => [19]]);
    $answer = (new AnafClient($http->transport(), $gate))->lookup(new Vat('19'), '2024-02-29', true);
    expect($answer->outcome)->toBe(Outcome::GateFailure)
        ->and($answer->retryAfterSeconds)->toBeNull()
        ->and($http->requests)->toHaveCount(1);
});

it('treats a denial without a positive delay as a failed coordination', function (int $seconds) {
    $gate = new class ($seconds) implements Gate {
        public function __construct(private int $seconds)
        {
        }

        public function dispatch(#[SensitiveParameter] Closure $send): Result|int|null
        {
            return $this->seconds;
        }
    };
    $denied = (new AnafClient((new FakeHttp())->transport(), $gate))->lookup(new Vat('19'), '2024-02-29', true);
    expect($denied->outcome)->toBe(Outcome::GateFailure)->and($denied->retryAfterSeconds)->toBeNull();
})->with([0, -5]);

<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Stdnum\EU\Vat;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\CacheOperation;
use Stdnum\Online\Vies\ViesClient;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Vies\Support\InMemoryCache;
use Stdnum\Tests\Vies\Support\RawFailingCache;
use Stdnum\Tests\Vies\Support\RefusingCache;
use Stdnum\Tests\Vies\Support\ThrowingCache;

function cacheReply(string $id, bool $valid = true): array
{
    return ['countryCode' => substr($id, 0, 2), 'vatNumber' => substr($id, 2), 'valid' => $valid];
}

it('separates trader exposure from cache retention', function (bool $cache, bool $show, bool $persist, int $calls, int $writes) {
    $reply = new Response(200, ['Retry-After' => '2'], '{"countryCode":"IT","vatNumber":"70000000011","valid":true,"name":"PRIVATE","address":"STREET"}');
    $http = new FakeHttp($reply, $reply);
    $backend = new InMemoryCache();
    $client = new ViesClient(
        $http->transport(),
        $cache ? $backend : null,
        $cache ? 'example-secret' : null,
        includeTraderInfo: $show,
        cacheTraderInfo: $persist,
    );
    $number = new Vat('IT70000000011');
    foreach ([$number, $number->toNational()] as $i => $subject) {
        $result = $client->verify($subject);
        expect($result->verdict)->toBe(VerificationVerdict::Positive)
            ->and($result->fromCache)->toBe($i === 1 && $calls === 1)
            ->and($result->trader?->name)->toBe($show ? 'PRIVATE' : null)
            ->and($result->trader?->address)->toBe($show ? 'STREET' : null)
            ->and($result->retryAfterSeconds)->toBe(2)->and($result->httpStatus)->toBe(200)
            ->and($result->reason)->toBeNull()->and($result->source)->toContain('VIES')
            ->and(json_encode($result->trader, JSON_THROW_ON_ERROR))
            ->toBe($show ? '{"name":"PRIVATE","address":"STREET"}' : 'null');
        foreach (['PRIVATE', 'STREET', '70000000011', 'example-secret'] as $fragment) {
            expect(json_encode($result, JSON_THROW_ON_ERROR))->not->toContain($fragment)
                ->and(print_r([$client, $result, $result->trader], true))->not->toContain($fragment);
        }
    }
    expect($http->requests)->toHaveCount($calls)->and($backend->ttls)->toHaveCount($writes)
        ->and($client->cacheFailures())->toBe(0);
    if ($writes) {
        $key = array_key_first($backend->ttls);
        expect($key)->toMatch('/^online\.vies\.v2\.[0-9a-f]{48}$/D')->not->toStartWith('stdnum.vies.')
            ->not->toContain('70000000011')->and($backend->ttls[$key])->toBe(86400)
            ->and($backend->get($key))->toBeString()
            ->and(str_contains($backend->get($key), 'PRIVATE'))->toBe($persist)
            ->and(str_contains($backend->get($key), 'STREET'))->toBe($persist);
    }
})->with([
    [false,false,false,2,0],[false,true,false,2,0],[true,false,false,1,1],
    [true,true,false,2,0],[true,true,true,1,1],
]);

it('requires explicit consistent cache configuration', function (array $options) {
    expect(fn () => new ViesClient((new FakeHttp())->transport(), ...$options))->toThrow(InvalidArgumentException::class);
})->with([
    [['cache' => new InMemoryCache()]],
    [['cache' => new InMemoryCache(), 'cacheKeySecret' => '']],
    [['cacheKeySecret' => 'unused']],
    [['ttl' => -1]],
    [['negativeTtl' => -1]],
    [['includeTraderInfo' => true,'cacheTraderInfo' => true]],
    [['cache' => new InMemoryCache(),'cacheKeySecret' => 'example','cacheTraderInfo' => true]],
    [['cache' => new InMemoryCache(),'cacheKeySecret' => 'example','includeTraderInfo' => true,'cacheTraderInfo' => true,'ttl' => 0]],
]);

it('isolates positive and negative policies, secrets and trader details', function () {
    $http = new FakeHttp(...array_fill(0, 6, cacheReply('IE0+12345S') + ['name' => 'PRIVATE']));
    $cache = new InMemoryCache();
    $vat = new Vat('IE0+12345S');
    foreach ([['a',10,0,true],['a',10,0,false],['a',1,0,false],['b',10,0,false],['a',10,1,false]] as [$key,$ttl,$negative,$show]) {
        $client = new ViesClient($http->transport(), $cache, $key, $ttl, includeTraderInfo: $show, negativeTtl: $negative, cacheTraderInfo: $show);
        $r = $client->verify($vat);
        expect($r->fromCache)->toBeFalse()->and($r->trader?->name)->toBe($show ? 'PRIVATE' : null)
            ->and($client->verify($vat)->fromCache)->toBeTrue();
    }
    expect($cache->ttls)->toHaveCount(5)->and($http->requests)->toHaveCount(5);
    foreach (array_keys($cache->ttls) as $key) {
        expect($key)->toMatch('/^[A-Za-z0-9_.]{1,64}$/')->not->toContain('12345');
    }
});

it('preserves the original observation until expiry even if the backend ignores TTL', function () {
    $time = new DateTimeImmutable('2026-01-01T00:00:00.123456Z');
    $http = new FakeHttp(cacheReply('IT70000000011'), cacheReply('IT70000000011', false), cacheReply('IT70000000011'));
    $cache = new InMemoryCache();
    $transport = new Transport($http, new Psr17Factory(), new Psr17Factory(), clock: static function () use (&$time) {
        return $time;
    });
    $client = new ViesClient($transport, $cache, 'key', 5, negativeTtl: 2);
    $vat = new Vat('IT70000000011');
    $first = $client->verify($vat);
    $time = $time->modify('+4 seconds');
    $hit = $client->verify($vat);
    expect($hit->observedAt)->toEqual($first->observedAt)->and($hit->fromCache)->toBeTrue();
    $time = $time->modify('+1 second');
    expect($client->verify($vat)->verdict)->toBe(VerificationVerdict::Negative)
        ->and($client->verify($vat)->fromCache)->toBeTrue()
        ->and(array_values($cache->ttls))->toBe([2]);
    $time = $time->modify('+2 seconds');
    expect($client->verify($vat)->verdict)->toBe(VerificationVerdict::Positive)->and($http->requests)->toHaveCount(3);
});

it('never stores uncertain answers or a verdict with zero retention', function () {
    $http = new FakeHttp(['valid' => false], cacheReply('DE135792460', false), cacheReply('DE135792460'));
    $cache = new InMemoryCache();
    $client = new ViesClient($http->transport(), $cache, 'key', ttl:0);
    $vat = new Vat('DE135792460');
    foreach ([VerificationVerdict::Undetermined, VerificationVerdict::Negative, VerificationVerdict::Positive] as $answer) {
        expect($client->verify($vat)->verdict)->toBe($answer)->and($cache->ttls)->toBe([]);
    }
    $http = new FakeHttp(['valid' => false], cacheReply('DE135792460', false), cacheReply('DE135792460'));
    $client = new ViesClient($http->transport(), $cache, 'key');
    $client->verify($vat);
    $client->verify($vat);
    expect($cache->ttls)->toBe([])->and($client->verify($vat)->verdict)->toBe(VerificationVerdict::Positive);
});

it('ignores legacy, altered and misplaced cache data', function () {
    $http = new FakeHttp(cacheReply('IT70000000011'), ...array_fill(0, 7, cacheReply('DE135792460')));
    $cache = new InMemoryCache();
    $client = new ViesClient($http->transport(), $cache, 'key');
    $client->verify(new Vat('IT70000000011'));
    $first = $cache->get(array_key_first($cache->ttls));
    $vat = new Vat('DE135792460');
    $client->verify($vat);
    $key = array_key_last($cache->ttls);
    $original = $cache->get($key);
    $changed = str_replace('positive', 'negative', $original);
    expect($changed)->not->toBe($original);
    foreach ([$first, $changed, new stdClass(), ['version' => 1], '{}', str_repeat('a', 500000)] as $corrupt) {
        $cache->set($key, $corrupt);
        $result = $client->verify($vat);
        expect($result->fromCache)->toBeFalse()->and($result->verdict)->toBe(VerificationVerdict::Positive);
    }
    expect($http->requests)->toHaveCount(8);
});

it('preserves answers and counts cache failures even with a broken observer', function (string $implementation, bool $read, bool $write) {
    $http = new FakeHttp(cacheReply('IT70000000011'), cacheReply('DE135792460'));
    $seen = [];
    $backend = $implementation === RefusingCache::class ? new RefusingCache() : new $implementation($read, $write);
    $client = new ViesClient($http->transport(), $backend, 'key', onCacheFailure: static function (CacheOperation $operation) use (&$seen) {
        $seen[] = func_get_args();
        throw new RuntimeException('PRIVATE');
    });
    foreach (['IT70000000011','DE135792460'] as $input) {
        expect($client->verify(new Vat($input))->verdict)->toBe(VerificationVerdict::Positive);
    }
    $events = [...($read ? [[CacheOperation::Read]] : []), ...($write ? [[CacheOperation::Write]] : [])];
    expect($seen)->toBe([...$events,...$events])
        ->and($client->cacheReadFailures())->toBe($read ? 2 : 0)
        ->and($client->cacheWriteFailures())->toBe($write ? 2 : 0)
        ->and($client->cacheFailures())->toBe(count($seen));
})->with([
    [ThrowingCache::class,true,true],[ThrowingCache::class,false,true],[ThrowingCache::class,true,false],
    [RawFailingCache::class,true,false],[RawFailingCache::class,false,true],[RefusingCache::class,false,true],
]);

it('accepts observations for their entire lifetime including fractions of a second', function () {
    $time = new DateTimeImmutable('@1770000000.999999');
    $http = new FakeHttp(cacheReply('IT70000000011'), cacheReply('IT70000000011', false));
    $client = new ViesClient(new Transport($http, new Psr17Factory(), new Psr17Factory(), clock: static function () use (&$time) {
        return $time;
    }), new InMemoryCache(), 'secret', ttl: 1);
    $vat = new Vat('IT70000000011');
    $client->verify($vat);
    $time = $time->modify('+1 microsecond');
    expect($client->verify($vat)->fromCache)->toBeTrue();
    $time = $time->modify('+999999 microseconds');
    expect($client->verify($vat)->verdict)->toBe(VerificationVerdict::Negative);
});

it('treats authenticated but incompatible records as misses', function (int $field, mixed $replacement) {
    $cache = new InMemoryCache();
    $http = new FakeHttp(cacheReply('IT70000000011'), cacheReply('IT70000000011'));
    $client = new ViesClient($http->transport(), $cache, 'secret');
    $vat = new Vat('IT70000000011');
    $r = $client->verify($vat);
    $key = array_key_first($cache->ttls);
    $values = [1,'positive',$r->observedAt->format('U.u'),200,null,null,null];
    if ($field < 0) {
        $values = (object) $values;
    } else {
        $values[$field] = $replacement;
    }
    $json = json_encode($values, JSON_THROW_ON_ERROR);
    $cache->set($key, hash_hmac('sha256', $key.'.'.$json, 'secret').'.'.$json);
    expect($client->verify($vat)->fromCache)->toBeFalse()->and($http->requests)->toHaveCount(2);
})->with([
    [-1,null], [0,2], [1,'unknown'], [1,'undetermined'], [1,'negative'], [2,"1\0.000000"],
    [2,'invalid'], [2,'3333333333.000000'], [3,503], [4,-1], [4,'12'], [5,'SECRET'], [6,[]],
]);

it('separates cached verdicts by country and national number', function (string $first, string $second) {
    $http = new FakeHttp(
        cacheReply($first) + ['name' => 'FIRST'],
        cacheReply($second, false),
    );
    $cache = new InMemoryCache();
    $client = new ViesClient(
        $http->transport(),
        $cache,
        'example-secret',
        includeTraderInfo: true,
        negativeTtl: 60,
        cacheTraderInfo: true,
    );
    foreach ([false, true] as $hit) {
        $positive = $client->verify(new Vat($first));
        $negative = $client->verify(new Vat($second));
        expect($positive->verdict)->toBe(VerificationVerdict::Positive)
            ->and($positive->trader?->name)->toBe('FIRST')
            ->and($positive->fromCache)->toBe($hit)
            ->and($negative->verdict)->toBe(VerificationVerdict::Negative)
            ->and($negative->trader)->toBeNull()
            ->and($negative->fromCache)->toBe($hit);
    }
    expect($http->requests)->toHaveCount(2)->and(array_values($cache->ttls))->toBe([86400, 60]);
})->with([
    'two numbers in one country' => ['DE135792460', 'DE246813573'],
    'the same digits in two countries' => ['DE704074410', 'EL704074410'],
]);

it('ignores a legacy cache key and leaves it available for rollback', function () {
    $cache = new InMemoryCache();
    $legacy = 'stdnum.vies.'.substr(hash_hmac('sha256', 'ttl=86400;neg=0;trader=0|DE.135792460', 'secret'), 0, 48);
    $old = new stdClass();
    $cache->set($legacy, $old);
    $http = new FakeHttp(cacheReply('DE135792460'));
    $client = new ViesClient($http->transport(), $cache, 'secret');
    $vat = new Vat('DE135792460');

    expect($client->verify($vat)->fromCache)->toBeFalse()
        ->and($client->verify($vat)->fromCache)->toBeTrue()
        ->and($cache->get($legacy))->toBe($old)
        ->and($cache->ttls)->toHaveCount(2)
        ->and($http->requests)->toHaveCount(1);
});

it('preserves positional disclosure and lifetime choices when migrating from core', function (bool $named) {
    $http = new FakeHttp(cacheReply('DE135792460') + ['name' => 'PRIVATE'], cacheReply('DE246813573', false));
    $cache = new InMemoryCache();
    $client = $named
        ? new ViesClient($http->transport(), cache: $cache, cacheKeySecret: 'secret', negativeTtl: 600, ttl: 30, includeTraderInfo: false)
        : new ViesClient($http->transport(), $cache, 'secret', 30, false, 600);

    expect($client->verify(new Vat('DE135792460'))->trader)->toBeNull()
        ->and($client->verify(new Vat('DE246813573'))->verdict)->toBe(VerificationVerdict::Negative)
        ->and(array_values($cache->ttls))->toBe([30, 600]);
})->with([false, true]);

it('refuses a cache failure observer without a cache', function () {
    expect(fn () => new ViesClient((new FakeHttp())->transport(), onCacheFailure: static fn () => null))
        ->toThrow(InvalidArgumentException::class);
});

it('never stores uncertainty even when the negative lifetime is positive', function () {
    $cache = new InMemoryCache();
    $http = new FakeHttp(['valid' => false], cacheReply('IT70000000011'));
    $client = new ViesClient($http->transport(), $cache, 'secret', negativeTtl: 60);
    $vat = new Vat('IT70000000011');

    expect($client->verify($vat)->reason)->toBe(Outcome::Malformed)
        ->and($cache->ttls)->toBe([])
        ->and($client->verify($vat)->verdict)->toBe(VerificationVerdict::Positive)
        ->and($http->requests)->toHaveCount(2);
});

it('accepts only compatible authenticated trader records', function (array $fields, string $separator, int $padding, bool $hit) {
    $cache = new InMemoryCache();
    $http = new FakeHttp(cacheReply('IT70000000011'), cacheReply('IT70000000011') + ['name' => 'FRESH']);
    $client = new ViesClient($http->transport(), $cache, 'secret', includeTraderInfo: true, negativeTtl: 60, cacheTraderInfo: true);
    $vat = new Vat('IT70000000011');
    $first = $client->verify($vat);
    $key = array_key_first($cache->ttls);
    $record = array_replace([1, 'positive', $first->observedAt->format('U.u'), 200, null, 'STORED', null], $fields);
    $json = json_encode($record, JSON_THROW_ON_ERROR).str_repeat(' ', $padding);
    $cache->set($key, hash_hmac('sha256', $key.'.'.$json, 'secret').$separator.$json);

    try {
        $result = $client->verify($vat);
    } catch (TypeError|InvalidArgumentException $error) {
        test()->fail('An incompatible cache entry reached a result constructor. '.$error::class);
    }
    expect($result->fromCache)->toBe($hit)
        ->and($result->trader?->name)->toBe($hit ? 'STORED' : 'FRESH')
        ->and($http->requests)->toHaveCount($hit ? 1 : 2);
})->with([
    'supported record' => [[], '.', 0, true],
    'oversized entry' => [[], '.', 400000, false],
    'extra field' => [[7 => null], '.', 0, false],
    'negative with a trader' => [[1 => 'negative'], '.', 0, false],
    'non-text name' => [[5 => ['STORED']], '.', 0, false],
    'non-text address' => [[6 => 7], '.', 0, false],
    'non-canonical timestamp' => [[2 => '01781524800.000000'], '.', 0, false],
    'wrong separator' => [[], '!', 0, false],
]);

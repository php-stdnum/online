<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Stdnum\Global\Isni;
use Stdnum\Online\Krs\KrsClient;
use Stdnum\Online\Krs\Register;
use Stdnum\Online\Ror\RorClient;
use Stdnum\PL\Krs;
use Stdnum\Tests\Online\FakeHttp;

// A caller can pass a number in the place of any argument. The TypeError then carries it.
it('marks every argument of a client as sensitive', function () {
    $open = [];
    $files = glob(dirname(__DIR__, 2).'/src/*/*Client.php');
    foreach ($files as $file) {
        $client = new ReflectionClass('Stdnum\\Online\\'.basename(dirname($file)).'\\'.basename($file, '.php'));
        foreach ($client->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getParameters() as $parameter) {
                if ($parameter->getAttributes(SensitiveParameter::class) === []) {
                    $open[] = "{$client->getShortName()}::{$method->getName()}(\${$parameter->getName()})";
                }
            }
        }
    }
    expect($open)->toBe([])->and($files)->toHaveCount(17);
});

it('keeps a number passed as another argument out of the trace', function (Closure $call, string $number) {
    $http = new FakeHttp();
    $previous = ini_set('zend.exception_ignore_args', '0');
    try {
        expect(fn () => $call($http->transport()))->toThrow(function (TypeError $error) use ($number) {
            $arguments = $error->getTrace()[0]['args'];
            expect($arguments)->not->toBeEmpty()->each->toBeInstanceOf(SensitiveParameterValue::class)
                ->and(print_r($arguments, true).$error->getMessage())->not->toContain($number);
        });
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }
    expect($http->requests)->toBe([]);
})->with([
    'KRS number as the register' => [fn ($transport) => (new KrsClient($transport))->lookup(Register::Entrepreneurs, new Krs('0000001234')), '0000001234'],
    'KRS text as the register' => [fn ($transport) => (new KrsClient($transport))->lookup(new Krs('0000001234'), '0000001234'), '0000001234'],
    'ISNI as the page' => [fn ($transport) => (new RorClient($transport))->byIsni(new Isni('0000000000000028'), true, new Isni('0000000000000028')), '0000000000000028'],
    'ISNI text as the page' => [fn ($transport) => (new RorClient($transport))->byIsni(new Isni('0000000000000028'), true, '0000000000000028'), '0000000000000028'],
]);

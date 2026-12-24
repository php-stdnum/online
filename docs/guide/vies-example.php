<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Stdnum\EU\Vat;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\ViesClient;

require_once is_file(__DIR__.'/vendor/autoload.php')
    ? __DIR__.'/vendor/autoload.php' : dirname(__DIR__, 2).'/vendor/autoload.php';

$http = new class () implements ClientInterface {
    private array $replies = [
        [200, '{"isValid":true,"userError":"VALID"}'],
        [200, '{"isValid":false,"userError":"INVALID"}'],
        [503, ''],
    ];

    public function sendRequest(#[SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        [$status, $body] = array_shift($this->replies);
        return new Response($status, [], $body);
    }
};

$client = new ViesClient(new Transport($http, new Psr17Factory()));
// Use this synthetic key with the fake client only.
$vat = new Vat('DE135792460');
foreach (['Registered', 'Not registered for intra-EU trade', 'Check unavailable'] as $expected) {
    $result = $client->verify($vat);
    $label = match ($result->verdict) {
        VerificationVerdict::Positive => 'Registered',
        VerificationVerdict::Negative => 'Not registered for intra-EU trade',
        default => 'Check unavailable',
    };
    if ($label !== $expected) {
        throw new RuntimeException('Unexpected VIES answer.');
    }
    echo $label, PHP_EOL;
}

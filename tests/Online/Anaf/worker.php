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
use Stdnum\Online\Anaf\AnafClient;
use Stdnum\Online\Anaf\FileGate;
use Stdnum\Online\Transport;
use Stdnum\RO\Vat;

require dirname(__DIR__, 3).'/vendor/autoload.php';

// The parent releases every worker together and lets the admitted one finish
// only after the others have answered, so scheduling delays cannot change the result.
$expect = static function (string ...$signals): string {
    $signal = trim((string) fgets(STDIN));

    return in_array($signal, $signals, true) ? $signal : exit(2);
};
$http = new class ($expect) implements ClientInterface {
    /** @var array{int, int}|null */
    public ?array $interval = null;

    public function __construct(private Closure $expect)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $start = hrtime(true);
        echo "sending\n";
        if (($this->expect)('finish', 'break') === 'break') {
            throw new RuntimeException('The connection broke off.');
        }
        $this->interval = [$start, hrtime(true)];

        return new Response(200, [], '{"cod":200,"message":"SUCCESS","found":[],"notFound":[19]}');
    }
};
$factory = new Psr17Factory();
$gate = new FileGate($argv[1]);
if ($argv[3] !== '') {
    $gate = (require __DIR__.'/strict-gate.php')($gate);
}
$client = new AnafClient(new Transport($http, $factory, $factory), $gate);
echo "ready\n";
$expect('go');
$result = $argv[2] === 'single' ? $client->lookup(new Vat('19'), '2024-02-29', true) : $client->batch([new Vat('19')], '2024-02-29', true);
echo json_encode([$result->outcome, $http->interval], JSON_THROW_ON_ERROR), "\n";

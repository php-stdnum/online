# php-stdnum/online

Check validated identifiers against VIES and other public registers from PHP. You pass a validated [php-stdnum](https://github.com/php-stdnum/php-stdnum) object to the client for one service. Nothing is sent until you call a method, and your application supplies the HTTP client.

**Unreleased.** The installation commands below describe the packages after publication. For a local checkout, see [Contributing](https://github.com/php-stdnum/online/blob/main/CONTRIBUTING.md).

## Installation

Use PHP 8.3–8.6 on a 64-bit platform.

```sh
composer require "php-stdnum/online:^0.1"
```

Composer installs a compatible [php-stdnum/php-stdnum](https://github.com/php-stdnum/php-stdnum) with it. Online accepts core `^0.5.1` or `^0.6`. If your application still uses the VIES client of core 0.5.1, [migrate it](https://github.com/php-stdnum/online/blob/main/docs/guide/vies.md#migrate-from-core-v051) before you move to 0.6. If your code uses core classes directly, declare the compatible series in your application too. This keeps the upgrade under your control. For offline validation you only need the core package.

Requests go through your own PSR-18 client. If your application has none, install one of these pairs. Laravel already includes Guzzle. These examples use PHP’s cURL extension to control connection reuse. The library itself takes any conforming PSR-18 client.

```sh
composer require "ext-curl:*" "guzzlehttp/guzzle:^7.10 || ^8.0" "guzzlehttp/psr7:^2.8 || ^3.0"
```

```sh
composer require "ext-curl:*" "symfony/http-client:^7.4 || ^8.0" "nyholm/psr7:^1.8"
```

Then [set up the client](https://github.com/php-stdnum/online/blob/main/docs/guide/online-verification.md#configure-an-explicit-client) with short timeouts and redirects disabled. Even without retry middleware an HTTP client can repeat a request. See the [Laravel and Symfony examples](https://github.com/php-stdnum/online/blob/main/docs/guide/frameworks.md) for dedicated clients.

## Quick start

This example uses only Nyholm PSR-7 and a fake HTTP client. After release, install `composer require "php-stdnum/online:^0.1" "nyholm/psr7:^1.8"`. Save the example beside `vendor/` and run `php example.php`. It prints `Check unavailable`. The sample number is synthetic and must stay offline.

```php
<?php

require __DIR__.'/vendor/autoload.php';

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Stdnum\DE\Vat;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\ViesClient;

$http = new class implements ClientInterface {
    public function sendRequest(#[SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        return new Response(503);
    }
};
$factory = new Psr17Factory();
$client = new ViesClient(new Transport($http, $factory, $factory));
$result = $client->verify(new Vat('135792460'));

echo match ($result->verdict) {
    VerificationVerdict::Positive => 'Registered',
    VerificationVerdict::Negative => 'Not registered for intra-EU trade',
    default => 'Check unavailable',
}, PHP_EOL;
```

Read the verdict explicitly. A result object is always truthy in PHP. The number is well formed, but the service did not answer. `$result->reason` says why, and `$result->retryAfterSeconds` says how long to wait if the service named a delay. The library never retries on its own.

### Check a real partner

With Guzzle installed, save this as `check.php` and pass the VAT number of an authorized trading partner through protected standard input. Avoid shell history, command arguments and request logging. VIES is for checking your own partners, so read its [conditions](https://github.com/php-stdnum/online/blob/main/docs/guide/vies.md#check-a-registration) first.

```php
<?php

require __DIR__.'/vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Stdnum\EU\Vat;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\ViesClient;

$http = new Client([
    'connect_timeout' => 2.0,
    'timeout' => 5.0,
    'allow_redirects' => false,
    'http_errors' => false,
    'decode_content' => false,
    'curl' => [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true],
]);
$factory = new HttpFactory();
$transport = new Transport($http, $factory, $factory);
$vies = new ViesClient($transport);

$vat = Vat::tryParse(trim((string) fgets(STDIN)));
if ($vat === null) {
    exit('This is not a valid EU VAT number. Nothing was sent.'.PHP_EOL);
}

$result = $vies->verify($vat);
echo match ($result->verdict) {
    VerificationVerdict::Positive => 'Registered for intra-EU trade',
    VerificationVerdict::Negative => 'Not registered for intra-EU trade',
    default => 'No answer yet. Reason '.$result->reason?->value,
}, PHP_EOL;
```

See the [service directory](https://github.com/php-stdnum/online/blob/main/docs/guide/online-verification.md#service-directory) for examples and usage limits.

[API and compatibility](https://github.com/php-stdnum/online/blob/main/docs/guide/compatibility.md) · [Security](https://github.com/php-stdnum/online/blob/main/SECURITY.md) · [Provider attribution](https://github.com/php-stdnum/online/blob/main/NOTICE.md) · [Contributing](https://github.com/php-stdnum/online/blob/main/CONTRIBUTING.md) · [Changes](https://github.com/php-stdnum/online/blob/main/CHANGELOG.md) · [MIT license](https://github.com/php-stdnum/online/blob/main/LICENSE)

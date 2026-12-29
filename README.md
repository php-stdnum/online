# php-stdnum/online

Check EU VAT registration with VIES, look up a UK company’s status at Companies House or retrieve DOI metadata from Crossref or DataCite. This PHP package covers 17 public services. Pass a validated [php-stdnum](https://github.com/php-stdnum/php-stdnum) object to the client you choose. Your application supplies the PSR-18 HTTP client. Constructing a client sends nothing.

## Installation

Use PHP 8.3–8.6 on a 64-bit platform.

```sh
composer require "php-stdnum/online:^0.1"
```

Composer automatically installs a compatible [php-stdnum/php-stdnum](https://github.com/php-stdnum/php-stdnum) release (`^0.5.1` or `^0.6`) subject to your application’s constraints. If you use core classes such as `Vat` or `Iban` directly, declare both packages to control their upgrades independently.

```sh
composer require "php-stdnum/php-stdnum:^0.6" "php-stdnum/online:^0.1"
```

For offline validation alone, run `composer require "php-stdnum/php-stdnum:^0.6"`.

**Upgrading an existing application?** If your code uses none of the APIs removed in core 0.6, you can upgrade directly. If you use the old VIES client, [migrate on core 0.5.1](https://github.com/php-stdnum/online/blob/main/docs/guide/vies.md#migrate-from-core-v051) while both clients are available. Upgrade to core 0.6 once you have migrated your code and stored results. For the retired Laravel and Symfony CNP integrations, follow the separate [CNP migration guide](https://github.com/php-stdnum/php-stdnum/blob/v0.6.0/docs/guide/cnp-migration.md).

Supply a PSR-18 HTTP client, a PSR-17 request factory and, for POST, a PSR-17 stream factory. If you need them, install one of these pairs. Laravel already includes Guzzle. These examples use PHP’s cURL extension to control connection reuse. The library itself takes any conforming PSR-18 client.

```sh
composer require "ext-curl:*" "guzzlehttp/guzzle:^7.10 || ^8.0" "guzzlehttp/psr7:^2.8 || ^3.0"
```

```sh
composer require "ext-curl:*" "symfony/http-client:^7.4 || ^8.0" "nyholm/psr7:^1.8"
```

Then [set up the client](https://github.com/php-stdnum/online/blob/main/docs/guide/online-verification.md#configure-an-explicit-client) with short timeouts and redirects disabled. Even without retry middleware an HTTP client can repeat a request. See the [Laravel and Symfony examples](https://github.com/php-stdnum/online/blob/main/docs/guide/frameworks.md) for dedicated clients.

## Quick start

This example uses Nyholm PSR-7 and a fake HTTP client.

```sh
composer require "php-stdnum/php-stdnum:^0.6" "php-stdnum/online:^0.1" "nyholm/psr7:^1.8"
```

Save the example beside `vendor/` and run `php example.php`. It prints `Check unavailable`. The sample number is synthetic and must stay offline.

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
    public function sendRequest(#[\SensitiveParameter] RequestInterface $request): ResponseInterface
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

With Guzzle installed, save this as `check.php` and pass the VAT number of an authorized trading partner through protected standard input. Avoid shell history, command arguments and request logging. VIES is for checking your own partners, so read its [conditions](https://github.com/php-stdnum/online/blob/main/docs/guide/vies.md#check-a-registration) first. The client sends the VAT number in a JSON POST. We tested the protocol against the Commission’s integration test service. Production remains unverified. Start with a partner whose registration you already know.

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

You can share the same `$transport` with other clients, such as [Companies House](https://github.com/php-stdnum/online/blob/main/docs/guide/online-registers.md#companies-house-uri). Clients never switch providers automatically. ANAF also needs a [shared gate](https://github.com/php-stdnum/online/blob/main/docs/guide/online-anaf.md#share-one-budget).

## Choose a service

| You have | Services |
| --- | --- |
| An EU VAT number | [VIES](https://github.com/php-stdnum/online/blob/main/docs/guide/vies.md) |
| A Romanian organization’s CUI | [Check VAT status on a given date with ANAF](https://github.com/php-stdnum/online/blob/main/docs/guide/online-anaf.md#look-up-one-organization) |
| A company number in France, Norway, Finland or Poland | [Recherche d’entreprises, Brønnøysund, PRH, KRS](https://github.com/php-stdnum/online/blob/main/docs/guide/online-business.md) |
| A company number in the UK or Ireland, or a Swiss UID | [Companies House, CRO, Swiss UID](https://github.com/php-stdnum/online/blob/main/docs/guide/online-registers.md) |
| A Czech IČO, a Polish NIP, a US NPI or a French postal code | [ARES, KAS, NPPES, API Géo](https://github.com/php-stdnum/online/blob/main/docs/guide/online-additional.md) |
| A DOI | [Look up metadata with Crossref or DataCite](https://github.com/php-stdnum/online/blob/main/docs/guide/operations.md#doi-metadata) or [identify the registration agency](https://github.com/php-stdnum/online/blob/main/docs/guide/operations.md#doi-registration-agency) |
| A ROR ID, institutional ISNI, ISSN or ISBN | [ROR and Crossref](https://github.com/php-stdnum/online/blob/main/docs/guide/online-scholarly.md) |

[Compare all 17 services](https://github.com/php-stdnum/online/blob/main/docs/guide/online-verification.md#service-directory), [start from a question](https://github.com/php-stdnum/online/blob/main/docs/guide/operations.md) or run the [offline examples](https://github.com/php-stdnum/online/blob/main/docs/guide/online-examples.php). If you use the VIES client of core 0.5.1, follow the [migration guide](https://github.com/php-stdnum/online/blob/main/docs/guide/vies.md#migrate-from-core-v051).

Read the terms and limits of a service before you use it. Each guide links to them. Some methods take `institutional: true`, which states that you have checked that the subject is an organization and not a private person. Never send generated identifiers to a real service. A positive answer does not prove who your customer is and does not approve a transaction.

[API and compatibility](https://github.com/php-stdnum/online/blob/main/docs/guide/compatibility.md) · [Security](https://github.com/php-stdnum/online/blob/main/SECURITY.md) · [Provider attribution](https://github.com/php-stdnum/online/blob/main/NOTICE.md) · [Contributing](https://github.com/php-stdnum/online/blob/main/CONTRIBUTING.md) · [Changes](https://github.com/php-stdnum/online/blob/main/CHANGELOG.md) · [MIT license](https://github.com/php-stdnum/online/blob/main/LICENSE)

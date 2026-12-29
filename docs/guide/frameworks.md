# Laravel and Symfony setup

The clients are plain objects. Each one needs a `Stdnum\Online\Transport`, and `AnafClient` also needs a `Gate`. Bind them once and inject the client you need.

## Laravel

Laravel includes Guzzle. Enable cURL for the connection settings below.

```sh
composer require "php-stdnum/php-stdnum:^0.6" "php-stdnum/online:^0.1" "ext-curl:*"
```

Laravel does not bind the PSR-18 interfaces, so the container cannot build a `Transport` on its own. Bind `ViesClient` yourself too. Otherwise the container fills its optional cache argument with Laravel's cache but knows no secret, and the constructor throws `VIES caching requires a non-empty cache key secret.`

Save this as `app/Providers/RegistryServiceProvider.php` and add the class to `bootstrap/providers.php`.

```php
<?php

namespace App\Providers;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Stdnum\Online\Anaf\FileGate;
use Stdnum\Online\Anaf\Gate;
use Stdnum\Online\Transport;
use Stdnum\Online\Vies\ViesClient;

final class RegistryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Transport::class, function (): Transport {
            $factory = new HttpFactory();
            $http = new Client([
                'connect_timeout' => 2.0,
                'timeout' => 5.0,
                'allow_redirects' => false,
                'http_errors' => false,
                'decode_content' => false,
                'curl' => [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true],
            ]);

            return new Transport($http, $factory, $factory);
        });

        // Bind this client yourself. Autowiring passes Laravel's cache without the secret and throws.
        $this->app->singleton(ViesClient::class, fn (Application $app): ViesClient => new ViesClient(
            $app->make(Transport::class),
            cache: $app->make('cache.store'),
            cacheKeySecret: config('services.vies.cache_key'),
        ));

        // ANAF only. Create the file once at deployment with FileGate::initialize().
        $this->app->singleton(Gate::class, fn (): Gate => new FileGate(config('services.anaf.budget_file')));
    }
}
```

Add these settings to the array in `config/services.php`.

```php
'vies' => ['cache_key' => env('VIES_CACHE_KEY')],
'anaf' => ['budget_file' => env('ANAF_BUDGET_FILE')],
```

Initialize the ANAF file once with the application account, outside release directories. Follow the [shared budget and recovery instructions](online-anaf.md#share-one-budget). Use a long random value for `VIES_CACHE_KEY`. Without ANAF, leave out the gate and its setting. To run VIES without a cache, leave out `cache` and `cacheKeySecret`.

Inject `ViesClient` into an application service. [`ViesClient::verify()`](vies.md#check-a-registration) returns a `Stdnum\Online\VerificationResult`. Here `PartnerCheck` passes only its verdict to the caller. Handle `Undetermined` and any future case conservatively.

```php
use Stdnum\EU\Vat;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\ViesClient;

final class PartnerCheck
{
    public function __construct(private ViesClient $vies)
    {
    }

    public function __invoke(Vat $vat): VerificationVerdict
    {
        return $this->vies->verify($vat)->verdict;
    }
}
```

## Symfony

```sh
composer require "php-stdnum/php-stdnum:^0.6" "php-stdnum/online:^0.1" "ext-curl:*" "symfony/http-client:^7.4 || ^8.0" "nyholm/psr7:^1.8"
```

If the application already has `symfony/http-client`, leave it out of the command. Shared framework clients can follow redirects and expose URLs containing identifiers in the profiler or logs. Define a dedicated client in `config/services.yaml` instead.

```yaml
# config/services.yaml
services:
    Nyholm\Psr7\Factory\Psr17Factory: ~

    # A dedicated client: no redirects, a new connection for each call, and outside the profiler that records the URLs of framework.http_client.
    app.registry_client:
        class: Symfony\Contracts\HttpClient\HttpClientInterface
        factory: ['Symfony\Component\HttpClient\HttpClient', 'create']
        arguments: [{ timeout: 2.0, max_duration: 5.0, max_redirects: 0, extra: { curl: { !php/const CURLOPT_FRESH_CONNECT: true, !php/const CURLOPT_FORBID_REUSE: true } } }]

    app.registry_psr18_client:
        class: Symfony\Component\HttpClient\Psr18Client
        arguments: ['@app.registry_client', '@Nyholm\Psr7\Factory\Psr17Factory', '@Nyholm\Psr7\Factory\Psr17Factory']

    Stdnum\Online\Transport:
        arguments: ['@app.registry_psr18_client', '@Nyholm\Psr7\Factory\Psr17Factory', '@Nyholm\Psr7\Factory\Psr17Factory']

    # Optional verdict cache for VIES.
    app.vies_cache:
        class: Symfony\Component\Cache\Psr16Cache
        arguments: ['@cache.app']

    Stdnum\Online\Vies\ViesClient:
        arguments:
            $transport: '@Stdnum\Online\Transport'
            $cache: '@app.vies_cache'
            $cacheKeySecret: '%env(VIES_CACHE_KEY)%'

    # Required for ANAF only. Create the file once with FileGate::initialize().
    Stdnum\Online\Anaf\FileGate:
        arguments: ['%env(ANAF_BUDGET_FILE)%']

    Stdnum\Online\Anaf\AnafClient:
        arguments: ['@Stdnum\Online\Transport', '@Stdnum\Online\Anaf\FileGate']
```

Symfony’s cURL client can repeat a GET even with these settings. Review [retransmissions and provider limits](online-verification.md#configure-an-explicit-client). Keep URL logging, tracing and middleware retries disabled.

The VIES cache needs `composer require symfony/cache "psr/simple-cache:^3"`. Without it, leave out `app.vies_cache` and the two cache arguments. Inject the transport explicitly into any additional client.

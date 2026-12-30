# EU VAT numbers with VIES

## Check a registration

Use `Stdnum\Online\Vies\ViesClient::verify()` to ask whether a partner’s VAT number is valid for cross-border transactions within the EU. Check the [European Commission’s VIES conditions](https://ec.europa.eu/taxation_customs/vies/#/disclaimer) first. Use the service for its permitted purpose with a genuine trading partner. Do not enumerate numbers or send examples. See [Your Europe](https://europa.eu/youreurope/business/finance-and-tax/vat/check-vat-number-vies/index_en.htm) if your partner expects a different answer.

`ViesClient` declares `public function verify(#[SensitiveParameter] Vat|NationalVatNumber $subject): VerificationResult`. Pass a validated `Stdnum\EU\Vat` or a registered national implementation of `Stdnum\Contract\NationalVatNumber` for one of the 27 member states. Local validation checks the number’s structure. It cannot establish VAT registration.

The client uses the validated national value as supplied by the object. The Greek fiscal prefix is `EL`, even when the EU input starts with `GR`. Italian callers use `Stdnum\IT\PartitaIva\PartitaIva`. The client preserves leading zeros and historical forms. It does not revalidate Bulgarian, Czech or Latvian numbers against today’s date.

An unsupported implementation of `NationalVatNumber`, such as a class of your own, gives `Undetermined` with the reason `OutOfScope` before dispatch. An object outside the parameter’s union type raises `TypeError`. This client has no route for Northern Ireland, OSS or IOSS identifiers.

The method returns a `Stdnum\Online\VerificationResult` object. Read the `Stdnum\Online\VerificationVerdict` enum in `$result->verdict`. With the [offline setup](online-verification.md#run-the-examples-offline), the simulated HTTP 503 gives `Undetermined` with reason `Unavailable`.

```php
use Stdnum\EU\Vat;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\ViesClient;

// Use the offline $transport for this synthetic VAT number.
$client = new ViesClient($transport);
$result = $client->verify(new Vat('DE135792460'));
$label = match ($result->verdict) {
    VerificationVerdict::Positive => 'Registered for intra-EU trade',
    VerificationVerdict::Negative => 'Not registered for intra-EU trade',
    VerificationVerdict::Undetermined => 'Check unavailable',
    default => 'Review the response',
};
```

Run [vies-example.php](vies-example.php) after `composer install` in this checkout, or copy it next to an application’s `vendor/` with `nyholm/psr7` installed. It simulates all three verdicts. For a real partner, configure [a dedicated transport](online-verification.md#configure-an-explicit-client) with a PSR-18 HTTP client and PSR-17 request and stream factories for POST. Keep request and response bodies out of logs.

| Verdict | VIES evidence | What to do |
| --- | --- | --- |
| `Positive` | `valid: true` for the requested country and VAT number | Record the time and the evidence required by your own process. |
| `Negative` | `valid: false` for the requested country and VAT number | Check the submitted details with the partner. A business may be registered only domestically. |
| `Undetermined` | No conclusive response | Keep the question open. Inspect the reason and any retry delay. |

VIES can report a concurrency limit even on HTTP 200. With the [offline setup](online-verification.md#run-the-examples-offline) and the imports above, simulate a single `errorWrappers` entry and a `Retry-After: 12` header. Run PHP with `-d zend.assertions=1` to check the result.

```php
use Stdnum\Online\Outcome;

$body = '{"errorWrappers":[{"error":"MS_MAX_CONCURRENT_REQ"}]}';
$http = new FakeHttp(new Response(200, ['Retry-After' => '12'], $body));
$client = new ViesClient(new Transport($http, $factory, $factory));
$result = $client->verify(new Vat('DE135792460'));

assert($result->verdict === VerificationVerdict::Undetermined);
assert($result->reason === Outcome::Throttled);
assert($result->retryAfterSeconds === 12);
```

The [`PartnerCheck` example](frameworks.md#laravel) returns just the verdict. For diagnostics or rescheduling, keep the full `VerificationResult` from `verify()`. If another check is appropriate, schedule it at least 12 seconds after this response. A [null delay](online-verification.md#metadata-and-diagnostics) means the wait is unknown. Never assume zero.

The client sends a JSON POST to [the Commission’s public REST API](https://ec.europa.eu/taxation_customs/vies/#/technical-information) at `https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number`. The [request](https://ec.europa.eu/assets/taxud/vow-information/swagger_publicVAT.yaml) contains only `countryCode` and `vatNumber` as strings. It omits requester details, so do not expect a consultation reference. The library calls the PSR-18 client at most once per cache miss. Disable retries and redirects in that client. The library reads up to 65,536 bytes plus one byte to detect overflow. Set limits on buffering and decompression in the HTTP handler too.

A completed check needs an HTTP 200 response with a JSON boolean and both exact identifiers. Missing or conflicting identifiers, a duplicate JSON key, a failed operation, an incomplete stream, a redirect or an oversized reply leave the answer undetermined. `observedAt` is the client’s UTC observation time. The server’s `requestDate` does not set the cache age.

The Commission’s [integration test service](https://taxation-customs.ec.europa.eu/document/2e78eb36-537f-46a8-b6b6-393365254869_en) returned a positive answer, a negative answer and a timeout signal on 27 December 2026. We used its separate test path and test values. The first two required fixtures outside local VAT validation. This exercise did not check production or a member state’s register. Before relying on the client, check an eligible partner whose registration you already know. Coordinate checks across workers. The [Commission’s privacy notice](https://taxation-customs.ec.europa.eu/document/download/a6cea373-9e05-45b8-9edb-e122ef35423a_en) identifies repeated daily validation of the same number and high volumes of invalid numbers as abusive use.

## Migrate from core v0.5.1

If you already use core 0.6 or never used the old VIES client, skip this migration. To replace the old client, install the online package alongside core 0.5.1.

```sh
composer require "php-stdnum/php-stdnum:^0.5.1" "php-stdnum/online:^0.1"
```

The two clients can coexist. These fragments assume `$http` is a PSR-18 client with simulated responses, `$factory` a PSR-17 request and stream factory, `$cache` a PSR-16 v3 cache, `$secret` a private configuration value and `$vat` a validated EU VAT object. Run the alternatives separately. Replace old GET fixtures with [POST replies](vies-example.php) that echo both identifiers. Without an explicit stream factory, an uncached check returns `Undetermined` with `ConfigurationError` before dispatch.

### Previous application code

```php
// Core v0.5.1 only. Core v0.6 removed this client.
$old = new \Stdnum\Vies\Vies($http, $factory, $cache, $secret);
$status = $old->verify($vat)->status;
```

### New application code

```php
$transport = new \Stdnum\Online\Transport($http, $factory, $factory);
$client = new \Stdnum\Online\Vies\ViesClient(
    $transport,
    cache: $cache,
    cacheKeySecret: $secret,
    ttl: 86400,
    includeTraderInfo: false,
    negativeTtl: 0,
    cacheTraderInfo: false,
);
$result = $client->verify($vat);
$verdict = $result->verdict;
$decision = match ($verdict) {
    \Stdnum\Online\VerificationVerdict::Positive => 'Confirmed',
    \Stdnum\Online\VerificationVerdict::Negative => 'Review registration',
    default => 'Pending',
};
```

The result and the verdict enum are both truthy in PHP. Match the verdict explicitly. Keep `Undetermined` and any future case pending. Keep the requested subject in your own application when you need to correlate the answer.

Update bindings, type hints, named arguments and reflection-based member lists. `Stdnum\Online\VerificationResult` replaces `Stdnum\Verification\ExistenceResult`. Its `verdict` replaces `status`, and its nullable `reason` uses `Stdnum\Online\Outcome`.

| Core v0.5.1 | php-stdnum/online |
| --- | --- |
| `ExistenceStatus::Exists`, `isExists()` | `VerificationVerdict::Positive` |
| `ExistenceStatus::NotExists`, `isNotExists()` | `VerificationVerdict::Negative` |
| `ExistenceStatus::Undetermined`, `isUndetermined()` | `VerificationVerdict::Undetermined` |
| `UndeterminedReason::Timeout` | `Timeout` for a VIES timeout signal |
| `UndeterminedReason::TransportError` | `TransportError` for a failed transfer |
| `UndeterminedReason::RateLimited` | `Throttled` |
| `UndeterminedReason::MalformedResponse` | `Malformed`, `TooLarge` above the size limit or `Unavailable` for an incomplete body or a reported failure |
| `UndeterminedReason::ServiceUnavailable` | `Unavailable` for an outage, an unknown code or HTTP 404, 408 or 5xx. `AccessDenied` for HTTP 401 or 403, `IP_BLOCKED` or `VAT_BLOCKED`. `Redirect` for 3xx. `ServiceError` for other unexpected statuses, `INVALID_INPUT`, `INVALID_REQUESTER_INFO`, `INVALID_REQUESTER_MS` or `INVALID_REQUESTER_VAT_NUMBER` |

HTTP 200 can still report an error. A single entry in `errorWrappers` supplies the `error` code. A known code determines the reason even if a registration flag is present. Multiple errors, unknown codes and a failed `actionSucceed` without a specific error give `Unavailable`. HTTP 429 gives `Throttled`. A reply can include a retry delay even on success.

`OutOfScope` and `ConfigurationError` can prevent dispatch. Some replies accepted by core v0.5.1 now give `Undetermined`, including those with duplicate JSON keys, inconsistent lengths, conflicting VAT numbers or a reported failure. That includes a French number whose two-character key is `FR`, if VIES repeats the number without its key. Any exception from the HTTP client now gives `TransportError`. Core v0.5.1 let exceptions outside PSR-18 reach your code, so watch this reason if you relied on that. Review retry policies and treat unfamiliar reasons as inconclusive.

### Before upgrading core

1. Remove type hints for `Stdnum\Verification\ExistenceVerifiable` and every condition on a retired name. After the upgrade such a condition is false without an error or a log entry, so the application skips the check. Look for `instanceof`, `is_a()`, `is_subclass_of()` and `class_implements()` with the old interface, `method_exists()` and `is_callable()` on the old methods, `class_exists()` and `interface_exists()`, and filters over `Registry::all()`. This search lists them together with imports and string references. Replace `src` with your own directories. Names below `Stdnum\Online` belong to the new client. If an import gives a class another name, search for that name too.

   ```sh
   grep -rnwE 'Vies|Stdnum\\+Verification|Existence(Verifiable|Result|Status)|existence(CountryCode|NationalNumber)|is(Exists|NotExists|Undetermined)|withoutTrader' src
   ```

   Pass the VAT object directly. To replace `existenceCountryCode()` and `existenceNationalNumber()` outside verification, read the EU object’s `prefix` and `toNational()->value()`. For a national object use its fiscal prefix and `value()`.
2. While the old PHP classes are available, migrate or invalidate stored results, queued messages and sessions. An unavailable enum can make `unserialize()` return `false` for the whole payload. `session_start()` can discard the entire session, including unrelated data. A failed read leaves the check pending. Preserve original timestamps when known.
3. Exercise all three verdicts, including in workers. Once you have migrated your code and stored data, upgrade both requirements together.

```sh
composer require "php-stdnum/php-stdnum:^0.6" "php-stdnum/online:^0.1"
```

Review the lock file, rebuild the container and restart workers. A worker started before the update keeps the classes it has loaded and fails when it needs another retired one. To roll back, restore the application and its lock file together, run `composer install` and restart workers. Check that the restored code can read any stored data it needs.

## Cache and trader details

By default there is no cache and the result carries no trader details. To cache verdicts, install `psr/simple-cache:^3` with a compatible implementation. Pass `cache` and `cacheKeySecret` by name as in the [example](#new-application-code). Keep the secret long, random and separate from the backend.

The positive `ttl` defaults to 86,400 seconds. `negativeTtl` defaults to zero. A zero lifetime disables storage of that verdict. Negative lifetimes are invalid. An inconclusive answer is never cached.

Pass actual booleans. A caller without strict scalar types can turn the configuration string `"false"` into `true`, enabling disclosure or persistence of a trader’s name and address. Validate each setting separately and enable it only for an explicitly authorized boolean `true`. [Configuration and eligibility](online-verification.md)

The old `cacheTraderInfo` switch controlled both disclosure and storage. Use named arguments to choose these separately. VIES can return trader data regardless of the options. Set `includeTraderInfo` only when authorized to expose it to the application. Also set `cacheTraderInfo` only when authorized to persist it. Omit both to request only the verdict from the client, replacing `withoutTrader()`.

| Cache supplied | Include details | Store details | Effect |
| --- | --- | --- | --- |
| No | No or yes | No | Fresh response, with details only when requested |
| Yes | No | No | Cache verdicts without name or address |
| Yes | Yes | No | Bypass reads and writes to avoid losing requested fields on a hit |
| Yes | Yes | Yes | Cache positive details with the verdict, subject to availability |

Storage of details requires a cache, disclosure and a positive lifetime. Inconsistent options throw `InvalidArgumentException`. Authenticated entries are **not encrypted**. Use trusted storage with access control, retention and deletion policies.

When present, `$result->trader` is a `Stdnum\Online\Vies\TraderInfo`. Either field can be null. As in core v0.5.1, encoding this object directly with `json_encode($result->trader)` exports both `name` and `address`. Encoding `$result` omits them. Native `print_r()` and `var_dump()` omit them too. Treat `var_export()`, PHP serialization and framework dumpers such as `dump()` and `dd()` as potential disclosures.

Keys start with `online.vies.v2.`, separate from the old PHP object cache. Each 63-character key includes a digest of the country, number and cache options keyed with your secret. The client checks the signature, version, fields and age of an entry. Invalid, stale or foreign entries are misses. Hits set `fromCache` and preserve `observedAt`, `httpStatus` and `retryAfterSeconds`. Count any remaining delay from the original observation. A policy or key change starts cold. Let old entries expire or delete them according to your retention policy after the rollback window.

`cacheReadFailures()`, `cacheWriteFailures()` and `cacheFailures()` count backend failures on a client instance. A failed read allows a fresh check. A refused write counts as a write failure and leaves the verdict intact.

Update `onCacheFailure` to accept only `Stdnum\Online\Vies\CacheOperation` (`Read` or `Write`). Remove the old throwable argument and handlers for `ViesCacheWriteRefusedException`. An observer that requires two arguments or declares the old enum will silently stop reporting failures because the client catches observer errors. The counters still work.

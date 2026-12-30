# Changelog

Changes follow [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- The guides show how to [test the Laravel bindings offline](https://github.com/php-stdnum/online/blob/main/docs/guide/frameworks.md#laravel) and [recognize VIES throttling on HTTP 200](https://github.com/php-stdnum/online/blob/main/docs/guide/vies.md#check-a-registration).

### Fixed

- The [Symfony guide](https://github.com/php-stdnum/online/blob/main/docs/guide/frameworks.md#symfony) now sets `$cache: null` for uncached VIES checks so autowiring cannot inject a cache without a secret.

## [0.1.0] - 2026-12-27

Check a trading partner’s EU VAT registration, look up company records or retrieve publication metadata from PHP. Choose from [17 public services](https://github.com/php-stdnum/online/blob/v0.1.0/docs/guide/online-verification.md#service-directory). Constructing a client sends no request.

### Installation

On 64-bit PHP 8.3–8.6, run `composer require "php-stdnum/online:^0.1"`. If your application uses core classes directly, declare both packages.

```sh
composer require "php-stdnum/php-stdnum:^0.5.1" "php-stdnum/online:^0.1"
```

Online supports core `^0.5.1 || ^0.6` and PSR-7 `^1.1 || ^2.0`. Supply a PSR-18 client and PSR-17 factories. The [Guzzle and Symfony examples](https://github.com/php-stdnum/online/blob/v0.1.0/docs/guide/online-verification.md#configure-an-application-transport) use cURL. Swiss UID requires DOM. VIES caching is optional and uses PSR-16 v3.

### Migrating VIES

[Migrate on core 0.5.1](https://github.com/php-stdnum/online/blob/v0.1.0/docs/guide/vies.md#migrate-from-core-v051) while both clients are available. Upgrade to core 0.6 only after its release and once you have migrated stored results, queued messages and sessions.

Use `new Transport($http, $requests, $streams)` for JSON POST requests to the European Commission’s public REST API. Without a stream factory, an uncached check returns `Undetermined` with `ConfigurationError` before sending.

Match `$result->verdict` on the returned `VerificationResult` explicitly. Handle `Positive` and `Negative` separately and keep `Undetermined` pending. The cache observer now receives only the cache operation. Keys start with `online.vies.v2.`, keeping old entries separate. Use separate boolean settings for returning and storing trader details. PHP can coerce the string `"false"` to `true`.

### Coverage and limits

Across development versions, external checks covered all 17 services and 26 query methods. Production samples covered 16 services and 25 methods. This evidence does not cover every operation, response or final client version.

- **VIES** returned positive and negative answers and a timeout signal in the Commission’s sandbox. Production remains unverified.
- **ANAF** returned individual and batch results in production. Share one persistent `FileGate` across workers on one host. Use a shared atomic gate across hosts. An interrupted transfer can lose a retry delay. [Pause requests if the wait is unknown](https://github.com/php-stdnum/online/blob/v0.1.0/docs/guide/online-anaf.md#when-the-wait-is-unknown).
- **KAS** was tested in the official sandbox and returned a dated domestic VAT status in production.

Check eligibility, quotas and [provider terms](https://github.com/php-stdnum/online/blob/v0.1.0/NOTICE.md#online-data-sources) before making requests or sharing results. Set timeouts and response size limits in your HTTP client. Keep identifiers, request bodies and response bodies out of logs. A service reply cannot establish the holder’s identity.

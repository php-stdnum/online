# Transport and results

Validation, detection, conversion and generation never leave your server. To ask a register about a number, choose the client for that service and call it yourself. Send only the public identifier of a known organization or publication, never a personal identifier, a name or customer data. [What each call sends](results-and-records.md#what-each-call-sends) lists the host and where the identifier travels.

For 12 of the 26 methods you also pass `institutional: true`. Do that only when you have confirmed that the subject is an organization and not a private person or a sole trader. The library cannot check that and does not store your answer. With the boolean `false` it sends nothing. A lookup then reports `OutOfScope` in `$result->outcome`. Swiss UID and NPPES checks give `Undetermined` in `$result->verdict` and `OutOfScope` in `$result->reason`.

Validate configuration before calling a client. In a PHP file without `declare(strict_types=1)`, passing the string `"false"` to a boolean parameter supplies `true`. Casting the string to `bool` has the same effect. Reject unknown values and map permitted strings explicitly. Pass `institutional: $confirmed === true` only after independently establishing eligibility. An environment setting alone cannot establish who holds a number.

| Question | Guide |
| --- | --- |
| Is the supplier registered for EU cross-border VAT? | [VIES](vies.md) |
| What VAT status did ANAF report for a Romanian CUI on a given day? | [ANAF v9 and shared admission control](online-anaf.md) |
| What does the register hold on a French, Norwegian, Finnish or Polish organization? | [France, Norway, Finland and KRS](online-business.md) |
| What is the status of a British or Irish company? Is a Swiss UID assigned, or a Swiss VAT registration active? | [Companies House, CRO and Swiss UID](online-registers.md) |
| What is recorded about a research organization, a DOI, a journal or a book? | [ROR, Crossref, DataCite and DOI Foundation](online-scholarly.md) |
| What do Czech, Polish, US and French directories list for a number or postal code? | [ARES, Polish VAT status, NPPES and French communes](online-additional.md) |

## Service directory

The package covers 17 services with 26 methods. Each guide gives the terms of a service, the input type and an example. To start from a question instead, use the [operation catalog](operations.md).

A dash in the “Rate limit or condition” column means that we found no published number. Space your calls out even then.

The last column separates what a real reply showed from what we know only from documentation or simulated data. The requests from 20 to 27 December 2026 covered public organizations, official examples and published works. For VIES we used only the Commission’s integration test service. A reply on one day says nothing about the service today.

| Service and example | Input and observation | Rate limit or condition | Evidence |
| --- | --- | --- | --- |
| [VIES](vies.md) | Eligible VAT → intra-EU registration | Authorized purpose, optional cache | Official test service only, positive and negative answers and a timeout signal |
| [ANAF v9](online-anaf.md#look-up-one-organization) | Validated CUI, date and institutional confirmation → dated flags and possible ONRC, [batch](online-anaf.md#schedule-batches) | 1/s per operational client, 1–100 per call | Observed: single lookup, batch of two, miss with HTTP 404. Trade register number, activity code and larger batches simulated. |
| [Recherche d’entreprises](online-business.md#france) | SIREN, SIRET → unit, headquarters, reference SIREN, VAT list, seat postal code | 7/s/IP and 30/s/ASN, organizations with public Sirene data | Observed: unit, establishment match, VAT list. INSEE date, objection to prospecting, legal category, unit dissemination (`statut_diffusion`), establishment state and dissemination (`statut_diffusion_etablissement`), reference SIREN and postal code by schema. |
| [Brønnøysund](online-business.md#norway) | Organization number → main unit, VAT and business postal code | — Institutional units only | Observed: main unit with business address. Deleted and removed units by schema. |
| [PRH](online-business.md#finland) | Business ID → status, VAT periods and postal codes | — Trade Register scope | Observed: Business ID status, both address roles, VAT entries. Finnish addresses carried no country. |
| [KRS](online-business.md#poland) | KRS → extract, possible NIP on P | — Select entrepreneurs (P) or associations (S) | Observed: P and S extracts, NIP, state date and generation time |
| [KAS WL2](online-additional.md#polish-national-vat-status) | NIP → dated domestic VAT status | 50,000/day/IP, avoid bursts | Production returned a dated status for one institution. The missing entry (B) was observed only in the official sandbox. |
| [ARES](online-additional.md#czech-ares) | IČO → legal form, dates, reported DIČ and seat postal code | 500/min/user, sequential | Observed: legal form and update date. Formation, termination, DIČ and postal code by schema. |
| [Companies House URI](online-registers.md#companies-house-uri) | Company number → recorded status | — Selected prefixes | Observed: status |
| [CRO](online-registers.md#irish-companies-registration-office) | Company number → snapshot status | — Check current resource UUID | Observed: status and the echoed filter. Both dates were absent. |
| [Swiss UID](online-registers.md#swiss-uid-publicservices) | UID or VAT → assignment or active VAT | 20/min combined, DOM | Observed: a positive verdict from each operation. Negative verdicts by specification. |
| [NPPES](online-additional.md#us-organization-directory) | NPI → NPI-2 listing | — Occasional organization checks | Observed: one public organization |
| [API Géo](online-additional.md#french-postal-codes-and-communes) | French postal code → communes | 50/s/IP | Observed: communes of one postal code |
| [ROR](online-scholarly.md#ror-v2) | ROR, institutional ISNI → status and links | 2,000/5 min/IP, see the client ID notice | Observed: records, an ISNI query and four relationship roles. Predecessor by schema. |
| [Crossref](online-scholarly.md#crossref) | DOI, ISSN, ISBN → agency, journal, works | One in flight, 5/s single, 1/s lists | Successful requests for agency, work, journal, works by ISSN and works by ISBN-13. |
| [DataCite](online-scholarly.md#datacite) | DOI → Findable, versions, publisher, containers | 500/5 min/IP | Observed: Findable record with version links. Publisher and containers by schema. |
| [DOI Foundation](online-scholarly.md#doi-foundation) | DOI → registration agency | — Public identifiers only | Observed: agency |

### Run the examples offline

The identifiers in these guides are synthetic. Never send them to a real service. This setup answers every request from memory, so you can run the guide examples without a network. Install the packages below, then put the code at the top of a file next to `vendor/` and paste an example below it.

```sh
composer require "php-stdnum/php-stdnum:^0.6" "php-stdnum/online:^0.1" "nyholm/psr7:^1.8"
```

```php
<?php

require __DIR__.'/vendor/autoload.php';

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Stdnum\Online\Transport;

/** Answers each request with the next prepared reply. Nothing leaves the process. */
final class FakeHttp implements ClientInterface
{
    /** @var list<ResponseInterface> */
    private array $replies;

    public function __construct(ResponseInterface ...$replies)
    {
        $this->replies = array_values($replies);
    }

    public function sendRequest(#[\SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        return array_shift($this->replies) ?? new Response(503);
    }
}

$factory = new Psr17Factory();
$transport = new Transport(new FakeHttp(new Response(503)), $factory, $factory);
```

The simulated HTTP 503 sets a lookup’s `$result->outcome` to `Unavailable` and leaves `$result->value` null. For a direct check, `$result->verdict` is `Undetermined` and `$result->reason` is `Unavailable`. To see a record, give `FakeHttp` one `Response` for each request.

The [example program](online-examples.php) does that for every service except VIES. It checks each value it reads and prints one line per check. Copy it next to `vendor/`, enable `ext-dom` for Swiss UID and run `php online-examples.php`. In a checkout of this repository, run `php docs/guide/online-examples.php` after `composer install`.

## Configure an explicit client

Supply a dedicated PSR-18 client without credentials, a PSR-17 request factory and, for POST, a PSR-17 stream factory. The same object may implement both factory interfaces. Only Swiss SOAP needs `ext-dom`. [VIES](vies.md) offers an optional cache. Clients make no requests during construction.

You can share one `Transport` across clients. This example assumes your application already has `$httpClient`, `$requestFactory` and `$streamFactory`. You can also [construct them yourself](#configure-an-application-transport).

```php
// Supply a fake HTTP client when trying the examples in these guides.
$transport = new \Stdnum\Online\Transport($httpClient, $requestFactory, $streamFactory);
$vies = new \Stdnum\Online\Vies\ViesClient($transport);
$companies = new \Stdnum\Online\CompaniesHouse\CompaniesHouseClient($transport);
```

Configure TLS verification, finite connection and total timeouts, streaming or bounded buffering, no credentials or cookies, **no redirects and no automatic retries**. PSR-18 alone guarantees none of these policies.

| The library guarantees | Your HTTP client decides |
| --- | --- |
| At most one call to the injected client per method, only when you call it | Whether that client retries, follows redirects or uses a proxy |
| At most the documented number of bytes read from the PSR-7 stream, plus one | How much it buffers or decompresses before handing over the stream. Even a small compressed response can require substantial memory if your handler expands it first. |
| A redirect or transfer error delivered to the library cannot establish a fact | Connection, transfer and total time limits, TLS verification |
| Redacted library diagnostics and interception of read warnings | What its own logger, profiler, middleware or error handler records about the request |

Turn off wire logging, request tracing and response retention in your HTTP stack. A URL or request body can reveal both the identifier and the date you asked about.

Some clients put the full URL in a warning when a transfer breaks. Symfony HttpClient does so while its body is read. While the library reads a body, it catches `E_WARNING` and `E_USER_WARNING`, treats them as a failed read and does not pass on their text. Every other diagnostic goes to your own error handler, or to PHP if you have none or your handler returns false. Your handler may then see levels that you normally filter out, because PHP does not reveal its filter. If the handler throws, the read fails. The library restores your handler afterwards and leaves `error_reporting()` alone.

Use synchronous streams that leave the error handler alone. A stream that suspends a fiber can expose an unrelated task to the temporary handler. A stream that leaves its own handler installed can prevent a correct restore. Middleware can also emit warnings outside the read, which the library does not see. Keep identifiers and result objects out of logs and dumps.

Provider methods are the public entry points. All methods on `Transport` other than its constructor are internal. Never pass application URLs to its request helpers.

A public operation invokes PSR-18 at most once. A local rejection or cache hit can avoid that call. The HTTP implementation determines how many requests reach the wire. The library never follows pages or tries another service on its own.

A reused connection that closes before the reply can cause cURL to resend even a POST. Symfony’s cURL client can also send a GET up to three times if the connection breaks before the response headers are complete. Count physical requests when planning quotas. For strict budgets, use a dedicated client, disable retry middleware and check the behavior of your exact client, proxy and HTTP version before deployment.

Staying within the limits of a service is your job. Many limits apply to one IP address, so they cover every worker and application behind it. Only ANAF needs a [gate](online-anaf.md#share-one-budget), which enforces the pause between requests. When a service tells you to slow down, wait in a queue or a scheduled job and not in a web request. Follow stricter response headers, and stop when access is refused.

Credit the source and show the date when you display an answer. A successful reply does not give you the right to republish the data. See [attribution](../../NOTICE.md#online-data-sources).

### Configure an application transport

The examples below only construct objects and assume that your application has loaded Composer’s autoloader. If the application already has Guzzle or Symfony HttpClient, leave that package out of the command. For container bindings, see [Laravel and Symfony setup](frameworks.md).

Both examples require `ext-curl` for the connection options. Without it, automatic handler selection can fall back to PHP streams. A broken transfer may then look complete, a total deadline may be exceeded or the handler may allocate memory based on the announced length. With cURL, `CURLOPT_FRESH_CONNECT` requests a new connection for this transfer. `CURLOPT_FORBID_REUSE` closes the connection afterwards. Neither option rules out every retransmission.

#### Guzzle

```sh
composer require "php-stdnum/online:^0.1" "ext-curl:*" "guzzlehttp/guzzle:^7.10 || ^8.0" "guzzlehttp/psr7:^2.8 || ^3.0"
```

```php
$factory = new \GuzzleHttp\Psr7\HttpFactory();
$http = new \GuzzleHttp\Client([
    'verify' => true,
    'connect_timeout' => 2.0,
    'timeout' => 5.0,
    'read_timeout' => 2.0,
    'allow_redirects' => false,
    'cookies' => false,
    'http_errors' => false,
    'decode_content' => false,
    'curl' => [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true],
]);
$transport = new \Stdnum\Online\Transport($http, $factory, $factory);
```

Check [handler support for timeouts](https://docs.guzzlephp.org/en/stable/request-options.html) in the deployed stack. Use a cURL handler for connection deadlines. Read timeouts apply to streamed reads only. Enforce a maximum transfer size in the handler or a bounded sink before enabling traffic. The configuration above sets deadlines but does not cap buffering. `decode_content` is false because these requests ask for no compression. If you enable transparent decompression, bound the decoded size too. Do not add retry, redirect, tracking or credential middleware. If a reply breaks off in its body, Guzzle throws. The result is then a `TransportError` without status or delay, even if the service had sent a `Retry-After`. The Symfony client below keeps both. This matters most for [ANAF](online-anaf.md#when-the-wait-is-unknown). Confirm institutional scope outside the library even on routes without an explicit confirmation argument.

#### Symfony HttpClient

Use a dedicated PSR-18 adapter with the PSR-17 factory for requests and streams.

```sh
composer require "php-stdnum/online:^0.1" "ext-curl:*" "symfony/http-client:^7.4 || ^8.0" "nyholm/psr7:^1.8"
```

```php
$factory = new \Nyholm\Psr7\Factory\Psr17Factory();
$client = \Symfony\Component\HttpClient\HttpClient::create([
    'timeout' => 2.0,
    'max_duration' => 5.0,
    'max_redirects' => 0,
    'extra' => ['curl' => [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true]],
]);
$http = new \Symfony\Component\HttpClient\Psr18Client($client, $factory, $factory);
$transport = new \Stdnum\Online\Transport($http, $factory, $factory);
```

Here `timeout` limits inactivity and `max_duration` limits the whole request. Keep `max_redirects` at zero. With automatic redirects, the underlying client can send an identifier or a contact header to another URL before the library sees the response. Leave TLS verification enabled. Set transfer and memory limits appropriate to the handler and the application.

### Response integrity

The library checks the integrity signals exposed by the HTTP implementation. Each guide names the size limit of its client.

| What arrives | Outcome |
| --- | --- |
| A body over the size limit | `TooLarge` |
| A `Content-Length` that does not match, a body that is still compressed, or a read that stalls | `Unavailable` |
| JSON with more than 100,000 objects and arrays, 80,000 members or 200,000 commas in total, or more than 1,000 members in one object | `TooLarge` |
| JSON that repeats a member name within one object | `Malformed` |
| HTTP 3xx | `Redirect` |
| HTTP 401 or 403 | `AccessDenied` |
| HTTP 429 | `Throttled`, whatever the body says |
| HTTP 404, 408 or 5xx | `Unavailable` |
| Any other unexpected status | `ServiceError` |
| An exception during dispatch or while reading a successful response | `TransportError` |

Some services answer 400, 404 or 410 with a documented reply. The library inspects complete error bodies up to 8 KiB, and the guides say what it means. When a documented error body cannot be read, the generic HTTP classification still applies. KRS and Companies House give `Unknown` for a readable 404. The [Swiss UID client](online-registers.md#swiss-uid-publicservices) also reads the SOAP fault that comes with HTTP 500.

Every request asks for an uncompressed reply (`Accept-Encoding: identity`). If your HTTP client decodes a compressed reply anyway, it must also remove `Content-Encoding` and correct `Content-Length`. The library does not decompress. It rewinds a seekable stream and refuses any other stream that is not at its start. It cannot notice a transfer that was cut short if your HTTP client reports a normal end and no length. For Brønnøysund, a 404 interrupted before the first byte can then look exactly like the documented empty 404 and yield `NotFound`. Confirm a consequential decision independently.

Decoded JSON can take much more memory than the raw body. Allow space for the HTTP client’s buffers and the decoded record. The library leaves `memory_limit` unchanged.

## Read a result

A lookup returns a `Stdnum\Online\Result`. Only a `Found` outcome carries a value. For example, ANAF can find a record whose VAT flag is false. A direct check returns a [`Stdnum\Online\VerificationResult`](#direct-checks) with a verdict on one question. For instance, a Swiss VAT check can have a `Negative` verdict.

### Lookups

Check `$result->outcome` first. `Found` carries a typed `value`, and every other outcome leaves it null. [Results and records](results-and-records.md) lists all outcomes and the properties of each record.

- `NotFound` is the answer of this service to this query. The library reports it only when the reply has the exact form that the service uses for a miss. A generic 404 cannot establish absence. Check the service guide for its handling of unknown responses.
- False, null and an empty list mean different things. False is a reported negative. Null means that the service did not report the field or the library could not use it. An empty list means that nothing usable was listed.
- `partial` is true when something in an otherwise usable record was missing or unusable.
- `ConfigurationError` points to your own setup, such as a missing PSR-17 factory, a malformed CRO resource UUID or, for Swiss checks, the DOM extension or pending libxml errors.

No failure says anything about the identifier itself. Offline validation has its own reasons.

For example, this fragment uses `$transport` with a simulated reply from [Brønnøysund](online-business.md#norway). A partial record is still a match. Keep missing VAT data separate from an explicit negative.

```php
use Stdnum\NO\Organisasjonsnummer;
use Stdnum\Online\Brreg\BrregClient;
use Stdnum\Online\Outcome;

$result = (new BrregClient($transport))->lookup(new Organisasjonsnummer('987654309'), institutional: true);
$message = match ($result->outcome) {
    Outcome::Found => $result->value?->partial ? 'Some fields are unavailable' : 'Record received',
    Outcome::NotFound => 'No main unit found for this number',
    default => 'No usable record',
};
```

### Direct checks

[VIES](vies.md), [Swiss UID](online-registers.md#swiss-uid-publicservices) and [NPPES](online-additional.md#us-organization-directory) each answer one yes-or-no question. For example, NPPES says whether an organization is listed under a number. This fragment uses the `$transport` from the [offline setup](#run-the-examples-offline).

```php
use Stdnum\Online\Nppes\NppesClient;
use Stdnum\Online\VerificationVerdict;
use Stdnum\US\Npi;

$result = (new NppesClient($transport))->verifyOrganization(new Npi('1232131239'), institutional: true);
$message = match ($result->verdict) {
    VerificationVerdict::Positive => 'Organization listed',
    VerificationVerdict::Negative => 'No organization listed for this query',
    VerificationVerdict::Undetermined => 'No conclusion',
    default => 'Review the response',
};
```

Never branch on the result object as a boolean. PHP treats even a negative or undetermined result as true. A conclusive verdict has a null `reason`. `Undetermined` carries an `Outcome` that explains why the question remains open. Missing prerequisites, operational failures and contradictory replies all leave the question open. A verified listing or registration cannot establish ownership, legal existence or permission to trade. Treat any unfamiliar enum case as inconclusive.

If a service closes for good, a later release returns `Discontinued` without sending a request. See [When a service closes](compatibility.md#when-a-service-closes).

### Metadata and diagnostics

* `source` is an untranslated display label. It can vary by operation and change over time. Store your own provider and operation keys alongside it.
* Some lookup values carry `partial` or `issues`. These describe incomplete or unusable fields within an otherwise usable answer. See the provider guide for the specific names.
* `observedAt` is the UTC response or decision time, independent of register effective dates. A VIES cache hit preserves the original observation.
* `httpStatus` can be null for local outcomes and transport failures. It can also be 404 next to a usable ANAF reply.
* `retryAfterSeconds` is the longest recognizable delay across separate or combined `Retry-After` fields. It accepts seconds and HTTP dates, also honoring an explicit unit such as `3 seconds`. Overflow saturates at `PHP_INT_MAX`. Unreadable fragments cannot cancel a valid delay. No usable value gives null. Date conversion depends on accurate UTC at receipt. A null delay gives no permission to retry.

A broken injected clock raises a diagnostic exception because the observation cannot be timestamped. Translate application messages from the outcome as appropriate. Escape provider text for your display context and omit unnecessary fields.

### Record or serialize a result

`json_encode($result, JSON_THROW_ON_ERROR)` gives operational metadata without a lookup value, subject or trader details. A lookup serializes its outcome.

```json
{"source":"ROR v2","observedAt":"2026-06-15T12:00:00Z","outcome":"found","httpStatus":200,"retryAfterSeconds":null}
```

A direct check serializes its verdict, reason and cache indicator.

```json
{"source":"European Commission VIES","observedAt":"2026-06-15T12:00:00Z","verdict":"undetermined","reason":"unavailable","httpStatus":503,"retryAfterSeconds":null,"fromCache":false}
```

The string enum values are suitable for storage. New cases may appear in later releases. Use a conservative default branch. The result constructors reject inconsistent combinations. Use synthetic HTTP replies in tests. Result and record constructors can change as new fields are added.

Native `var_dump()` and `print_r()` use `__debugInfo()`. Other tools, including Symfony VarDumper, can read private properties directly. Treat `dump()`, `dd()`, `var_export()` and serialization as possible disclosures. Encoding the VIES trader object separately exports its name and address. Select individual fields deliberately. Encoding a lookup value separately can expose its public properties, including identifiers. Keep arguments, raw DTOs, stack traces and HTTP exceptions out of logs. Diagnostic JSON and redacted debug output cannot protect application logging, deliberate inspection, PHP serialization or independent tracing by middleware.

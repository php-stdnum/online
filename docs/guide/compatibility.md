# Compatibility and lifecycle

Use 64-bit PHP 8.3–8.6 with ctype, hash and JSON. These clients use PSR-18 1.x, PSR-17 1.x and PSR-7 1.1 or 2.x. Bring the implementations and set limits in your HTTP handler. PSR-16 v3 is optional for VIES. Install DOM for the Swiss SOAP client. Frameworks, loggers and containers are optional application choices.

## Public API

Client constructors and documented operations, their named parameters, result and record properties, enum values, the ANAF gate contract and the transport constructor form the supported interface. The optional clock on `FileGate` is for internal tests only and is outside this contract. The package uses the [public API of core](https://github.com/php-stdnum/php-stdnum/blob/main/docs/reference/api.md). Classes under `Internal`, declarations marked `@internal`, transport helpers, generated artifacts and development tools can change without notice.

Client code should consume results and records through their documented properties. Their constructors are outside the compatibility contract and may gain or reorder parameters. Use synthetic HTTP replies to build test data. A record is a projection for one question and can be partial. A list can be empty, and a relationship does not authorize a follow-up call. Keep the provider, operation and time alongside each recorded decision. Treat `source` as a display credit. Use an application key for aggregation. Do not parse exception messages or debug output.

Result JSON and native debug output omit subjects and record data. [Other diagnostic tools](online-verification.md#record-or-serialize-a-result) may disclose them. Native PHP serialization of these objects is outside the compatibility contract. Store only permitted fields in an application schema. New cases can appear in evolving enums. Keep unfamiliar outcomes inconclusive until the application understands them. A change to a published case’s meaning or removal of a documented parameter requires an incompatible release.

## Independent releases

During 0.x, patches preserve the public API and incompatible changes require a new minor release. Online 0.1 accepts core `^0.5.1` or `^0.6`. If your code uses core classes directly, declare that dependency and the series you support in your own `composer.json`. [Migrate VIES](vies.md#migrate-from-core-v051) before moving to 0.6. Installing it does not extend security support for older core releases. The earliest planned removal of core 0.5 support is Online 0.2. Test later core series independently. A verified expansion of the Composer range alone can ship in a patch. There is no implied support for core 0.7 or 1.0.

## When a service closes

An outage can return `Unavailable`. A retirement notice belongs in the guide and changelog, with deprecation guidance when appropriate. After confirmed closure, a package update returns `Discontinued` locally, without a request or a retry recommendation. For a direct check this is the reason for `Undetermined`. Removing a public client requires an incompatible release. No remote switch or forecast date disables an installed client.

## Troubleshooting

| Symptom | Check first |
| --- | --- |
| Composer cannot resolve a package | Check published versions, direct core constraints, PHP architecture and PSR interfaces. Run `composer prohibits` for the target version. |
| No request leaves the application | Inspect subject eligibility, the institutional declaration, stream factory, optional extensions and any gate failure. |
| A proxy page or unexpected 404 | Check the provider route and access rules. Preserve the client’s uncertainty. |
| Transfer fails after a successful status | Inspect size limits, the byte position, compression and stale length headers using synthetic responses. |
| Repeated throttling | A rate limit was reached. Count every worker and application behind the same address, wait for the longest delay you received and pause the queue until then. |
| A cache hit appears older than expected | Check `observedAt` and the configured lifetime. Cache access never refreshes an observation. |

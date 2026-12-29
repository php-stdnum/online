# Research organizations and publications

Use a [configured transport](online-verification.md) with redirects and retries disabled. Run the synthetic examples with `$transport` from the [offline setup](online-verification.md#run-the-examples-offline). For live use, supply authorized public identifiers and schedule each call through your application's provider-specific quota. Count all workers and earlier requests sharing the same IP address. Back off on throttling and respect `retryAfterSeconds`. Each lookup or page calls the PSR-18 client at most once for a GET. The underlying HTTP implementation can still retransmit a request. The library never switches providers.

Each lookup returns a [`Stdnum\Online\Result`](online-verification.md#lookups). Check `outcome` before using `value`. A `Found` page can contain zero exact matches. A `partial` result preserves supported facts when a field or row could not be used. Follow a continuation explicitly, with a page budget. Reconcile duplicates across pages because records can change during paging. Show the provider in `source` and the UTC `observedAt` alongside results.

## ROR v2

```php
use Stdnum\Global\Isni;
use Stdnum\Global\Ror;
use Stdnum\Global\RorFormat;
use Stdnum\Online\Ror\RorClient;

$ror = new RorClient($transport);
$result = $ror->lookup(new Ror('000000195'));
$organization = $result->value;
if ($organization !== null) {
    $recordUrl = $organization->ror->format(RorFormat::Uri);
    $links = $organization->isnis;
    $relations = $organization->relationships;
    $firstRole = $relations[0]->role->value ?? null;
    $firstTarget = $relations[0]->target ?? null;
    $registryStatus = $organization->status?->value;
}

// Separate query for an independently identified institution.
$page = $ror->byIsni(new Isni('0000 0000 0000 0028'), institutional: true);
$matches = $page->value?->matches;
$nextPage = $page->value?->nextPage;
```

[Single records](https://ror.readme.io/docs/api-single) include inactive and withdrawn entries. The status describes the registry record. A withdrawn record can reflect a duplicate or an erroneous addition. `lastModified` is the record's update date. Neither field verifies legal existence. The client collects all distinct, locally valid ISNIs from each [external identifier group](https://ror.readme.io/docs/fields) of type `isni`. A null `preferredIsni` does not suppress any association. Conflicting or unlisted preferences give a partial result.

Each [relationship](https://ror.readme.io/docs/relationships) describes the target relative to this organization. For example, `parent` points from the queried institution to its parent. The other roles are `child`, `related`, `predecessor` and `successor`. Temporal links can reflect corrections to the registry and do not prove legal succession. No target is fetched. An absent collection gives null. An empty one gives an empty list. Invalid targets, self-links and unknown roles make the result partial. Labels are discarded.

An ISNI can identify a person. Never send it without independent confirmation of institutional scope. A false confirmation flag returns `OutOfScope` locally. The optional third argument of `byIsni()` is `int $page = 1`. [Reverse matching](https://ror.readme.io/docs/mapping) includes all statuses and checks every candidate's ISNIs. `totalCandidates` counts raw search results. [Pages](https://ror.readme.io/docs/api-paging) run from 1 through 500 with up to 20 candidates each. If `nextPage` is present, pass it as `page:` in the next call for the same ISNI. The last accessible page is partial when more candidates exist. Conflicting duplicate records on a page are omitted. Both methods accept up to 1 MiB per response, including all records on a page.

`NotFound` requires the reply that names the requested ID as missing, without conflicting record fields such as an organization ID or an active status. The wording comes from ROR’s [public source](https://github.com/ror-community/ror-api). The API documentation gives no such guarantee. Any other 404 yields `Unavailable`.

The [ROR API](https://ror.readme.io/docs/rest-api) allows 2,000 requests per IP per five minutes. The [client ID notice](https://ror.readme.io/docs/client-id) announces a lower limit of 50 for calls without a client ID. The notice reviewed in December 2026 deferred enforcement while client ID registration was paused. Check the notice before deployment. This client sends no client ID. [ROR data and identifiers](https://ror.org/about/terms/) are CC0. Credit ROR and link to the full record URL when displaying an entry.

## Crossref

Use `CrossrefClient::work()` for DOI® metadata such as work type, ISSNs and ISBNs. For version links or the publisher’s ROR ID, query [DataCite](#datacite) separately.

```php
use Stdnum\Global\Doi;
use Stdnum\Global\Isbn10;
use Stdnum\Global\Isbn13;
use Stdnum\Global\Issn;
use Stdnum\Online\Crossref\CrossrefClient;

$crossref = new CrossrefClient($transport);
$doi = new Doi('10.1234/example');
$issn = new Issn('0000-0027');

// These are independent requests. Schedule them separately in production.
$agency = $crossref->agency($doi);
$agencyId = $agency->value?->id;
$work = $crossref->work($doi);
$serials = $work->value?->serials;
$books = $work->value?->isbns;
$journal = $crossref->journal($issn);
$page = $crossref->works($issn);
$nextCursor = $page->value?->nextCursor;
$legacy = $crossref->worksByIsbn(new Isbn10('000000006X'));
$current = $crossref->worksByIsbn(new Isbn13('9780000000064'));
$workType = $current->value?->works[0]->type ?? null;
```

All five methods request `application/json`. A successful `agency()` result identifies the registration agency in `id`. A `work()` lookup uses an [exact DOI filter](https://www.crossref.org/documentation/retrieve-metadata/rest-api/rest-api-filters/) to retrieve just the DOI, work type, ISBN and serial metadata. Every work query asks for both ISSN and ISBN data. A missing list gives `null`, an explicitly empty one gives `[]`.

Each serial pairs a validated ISSN with the `medium` reported for that same key when available. Missing or conflicting media remain null. Journal lookup requires the input ISSN in the returned list.

| Method | When the record is unavailable |
| --- | --- |
| `work()` | Zero matches give `NotFound`. More than one result gives `Ambiguous`. |
| `journal()` | A 404 with the exact text from Crossref’s [public source](https://gitlab.com/crossref/rest_api) gives `NotFound`. Other 404s give `Unavailable`. |
| `agency()` | The same text can signal that Crossref’s request to doi.org failed. It gives `Unknown`. Other 404s give `Unavailable`. |

On 24 December 2026 each method returned a usable result for one query, including a first page by ISBN-13. Paging and ISBN-10 queries were checked with synthetic replies. See the [JSON specification](https://api.crossref.org/swagger-ui/index.html) for the response fields.

Both `works()` and `worksByIsbn()` take an optional second argument `?string $cursor = null`. A null cursor requests the first page. `works()` checks every candidate on a page of up to 20 works. It drops entries with unusable keys, mismatched ISSNs or contradictory duplicates and marks the page partial. To continue, pass the latest non-null `nextCursor` as the second argument with the same ISSN. The client accepts base64-style cursor tokens up to 8,192 bytes.

A later page without a cursor ends the sequence, even when full. On a short later page the client always returns a null `nextCursor`. That alone leaves `partial` unchanged. Compare the number of records with `totalCandidates` before assuming completeness.

Continue promptly. The API description gives an unused cursor five minutes, while a later [forum notice](https://community.crossref.org/t/changes-to-cursors-filtering-and-sorting-in-the-rest-api/16246) says that cursors no longer expire. A rejected cursor gives `ServiceError`. Start again from the first page in that case. Response limits are 16 KiB for agency, 64 KiB for work, 128 KiB for journal and 256 KiB for works.

For books, `isbns` holds the reported ISBN-10 and ISBN-13 values at their original lengths. Use `worksByIsbn()` with either type for a page of works that explicitly carry the requested ISBN. The same cursor rules and 256 KiB limit apply. A [chapter can carry its book’s ISBN](https://www.crossref.org/documentation/schema-library/markup-guide-record-types/books-and-chapters/). Inspect the work type. A match does not establish that the DOI uniquely identifies an edition or that a converted ISBN was deposited.

Crossref’s [public pool](https://www.crossref.org/documentation/retrieve-metadata/rest-api/access-and-authentication/) allows one concurrent request, five single-record requests per second and one list request per second. `work()`, `works()` and `worksByIsbn()` all use the list budget, even with one result. A single queue at one request per second with no overlap is conservative. Check the rate and concurrency headers in your HTTP client and honor any tighter limits. Avoid repeated queries and slow down if latency rises.

Credit Crossref and display DOI links. [Metadata reuse](https://www.crossref.org/documentation/retrieve-metadata/rest-api/) does not grant rights to the article or its abstract.

The client identifies itself as `php-stdnum` and sends no contact address. Crossref strongly recommends a `mailto` contact and gives such requests a larger allowance. Client defaults in Guzzle and Symfony do not override the explicit header. Avoid a global query option, which can discard the DOI filter or leave the contact unsent.

To include a contact, replace the example address with an approved application mailbox. Wrap the PSR-18 `$httpClient` from the [transport setup](online-verification.md#configure-an-explicit-client) before constructing `$transport`. Use the same PSR-17 `$requestFactory` and `$streamFactory`. To try this offline, set `$httpClient = new FakeHttp();` and `$requestFactory = $streamFactory = $factory;` after the offline setup.

```php
$identified = new class ($httpClient) implements \Psr\Http\Client\ClientInterface {
    public function __construct(private \Psr\Http\Client\ClientInterface $inner)
    {
    }

    public function sendRequest(#[\SensitiveParameter] \Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
    {
        if ($request->getUri()->getHost() === 'api.crossref.org') {
            $request = $request->withHeader('User-Agent', 'ExampleApp/1.0 (mailto:ops@example.test)');
        }

        return $this->inner->sendRequest($request);
    }
};
$transport = new \Stdnum\Online\Transport($identified, $requestFactory, $streamFactory);
```

## DataCite

Use `DataCiteClient::lookup()` for metadata on a Findable DOI. Only a `Found` result carries a `Stdnum\Online\DataCite\FindableRecord` in `$result->value`.

```php
use Stdnum\Online\DataCite\DataCiteClient;
use Stdnum\Online\DataCite\VersionRole;

$result = (new DataCiteClient($transport))->lookup(new \Stdnum\Global\Doi('10.1234/example'));
$publisher = $result->value?->publisherRor;
$containers = $result->value?->containers;
$otherRelations = $result->value?->otherDoiRelations;
$parents = [];
foreach ($result->value?->versions ?? [] as $edge) {
    if ($edge->role === VersionRole::IsVersionOf) {
        $parents[] = $edge->target;
    }
}
```

The [Public API](https://support.datacite.org/docs/rest-api) returns only Findable records. The client checks both DOI fields and the state. `updated` is the reported UTC timestamp. `resourceTypeGeneral` is the reported category. Both can be absent on a partial result. The response limit is 512 KiB. `NotFound` requires the absence of a `data` member and the error object shown in DataCite's public source, with its [documented text](https://support.datacite.org/docs/api-error-codes). According to that source, the service sends the same one for a draft, for a DOI that is only registered and for a DOI of another agency, so it never proves that the DOI does not exist.

The request uses [structured publisher metadata](https://support.datacite.org/docs/datacite-rest-api-affiliation-and-publisher-default-change) with `publisher=true`. Only a declared ROR in the publisher field can supply `publisherRor`. A name or an author affiliation cannot substitute for it. The scheme name must be `ROR`. If supplied, the scheme URI must be `https://ror.org` with or without the final slash. A variant such as `ror`, a padded name or a ROR URI in the scheme name leaves `publisherRor` null and sets `partial`. The same applies to a malformed scheme, an identifier without a scheme or an unreadable publisher structure. The client ignores unrelated schemes. Valid relationships remain available independently.

`containers` retains reported [ISBN and serial targets](https://datacite-metadata-schema.readthedocs.io/en/4.7/appendices/appendix-1/relatedIdentifierType/) with their `IsPartOf` or `IsPublishedIn` role. It reads both `relatedIdentifiers` and [`relatedItems`](https://datacite-metadata-schema.readthedocs.io/en/4.7/properties/relateditem/) and keeps one entry for the same role and number. An EISSN or LISSN becomes an `Issn`, without the distinction of medium. A citation never qualifies. `containers` is null when `relatedIdentifiers` was unavailable and `relatedItems` supplied no link. Check `partial` for invalid rows or a missing collection. A record can name its host publication in free text only, so an empty list does not prove that there is none.

Each version link points from the queried DOI name to a target DOI name. [DataCite's relation vocabulary](https://datacite-metadata-schema.readthedocs.io/en/4.7/appendices/appendix-1/relationType/) distinguishes an instance of a work (`IsVersionOf`) from an updated edition of an earlier resource (`IsNewVersionOf`). The client preserves both roles and creates no inverse links.

`otherDoiRelations` counts other reported DOI relationships with valid targets. If `relatedIdentifiers` is missing or unreadable, both `versions` and `otherDoiRelations` are null and `partial` is true. An explicit empty list gives `[]` and `0`. Check `partial` before drawing conclusions from either count or list.

The [anonymous limit](https://support.datacite.org/docs/rate-limit) is 500 requests per IP per five minutes. A contact address in the `User-Agent` raises it to 1,000. The client sends `User-Agent: php-stdnum` without an address. To add one, adapt the Crossref decorator above to match only `api.datacite.org`. Use occasional direct API reads. For large collections DataCite publishes a [public data file](https://datacite.org/blog/announcing-datacites-first-public-data-file/).

| Document | What it covers |
| --- | --- |
| [REST API documentation](https://support.datacite.org/docs/rest-api) | Members and non-members can use the Public API without authentication. |
| [Data File Use Policy](https://support.datacite.org/docs/datacite-data-file-use-policy) | DataCite sets no conditions on access to its metadata, including through the APIs, and waives its rights under CC0. It can only waive rights that it owns. |
| [Website terms](https://datacite.org/terms-and-conditions/) | They govern the use of the website. They forbid automated collection from it and commercial exploitation of its material, and they contain an indemnity for breaches. They do not mention the API, and the cited documents leave their application to API use unresolved. |

This client reads the API only. It never reads DataCite web pages or the linked resource, whose own rights still apply. Credit DataCite. Review the applicable terms for your intended use, especially before commercial reuse.

## DOI Foundation

```php
use Stdnum\Online\DoiFoundation\DoiFoundationClient;

$foundation = new DoiFoundationClient($transport);
$agency = $foundation->agency(new \Stdnum\Global\Doi('10.1234/example'));
$name = $agency->value?->name;
```

[Which RA?](https://www.doi.org/the-identifier/resources/factsheets/doi-resolution-documentation/) names the registration agency of one full DOI name. The Foundation’s `name` can differ from Crossref’s `id`. Keep each provider’s label. The reply must contain exactly one record and echo the requested DOI. The response limit is 4 KiB.

| Reply | Outcome |
| --- | --- |
| HTTP 200 with `DOI does not exist` | `NotFound` at this service |
| HTTP 200 with `Invalid DOI` | `ServiceError` |
| HTTP 200 with `Unknown` | `Unknown` |
| HTTP 404 | `Unavailable` |

The [DOI Handbook](https://www.doi.org/doi-handbook/DOIHandbook_2025.pdf#page=63) describes free machine resolution and the agency query in sections 2.7.2 and 6.6. It lists these texts. The JSON key `status` that carries them is known from observation only.

The Handbook gives no numeric quota for this operation. Pace requests conservatively and respect throttling. Results may reflect cached proxy data.

The client contacts only the Foundation. Its [privacy policy](https://www.doi.org/privacy-policy/) describes logging of IP addresses and identifier queries, including potential international transfers. The Foundation may share the caller’s IP address with the registration agency. Use only public identifiers you may disclose.

## DOI scope

A provider miss gives no global verdict on a DOI name or access to a publication. The three clients use the [local DOI rules](https://github.com/php-stdnum/php-stdnum/blob/v0.5.1/docs/reference/publications-and-products.md#global-doi-provenance) for comparison.

DOI path lookups reject standalone `.` and `..` path segments locally. The Crossref DOI filter also declines commas because they separate filters. The Foundation lookup sends a comma [percent-encoded](https://www.doi.org/doi-handbook/DOIHandbook_2025.pdf), as section 4.7 of the Handbook requires. Pass a DOI name without pre-encoding its suffix. In a path, a suffix slash becomes `%2F` and a literal percent sign becomes `%25`. An encoded DOI URL is decoded by the DOI parser before the client encodes the suffix.

On 24 December 2026, the Crossref agency and work queries, the DataCite record query and the DOI Foundation agency query each accepted a DOI with an extra suffix slash. This confirms those requests only. These transport limits leave offline validation unchanged.

DOI® and DOI.ORG® are trademarks of the International DOI Foundation. These clients are independent implementations.

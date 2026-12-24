# Research organizations

**Unreleased.** These clients are available in the source tree only.

Use a [configured transport](online-verification.md) with redirects and retries disabled. Run the synthetic examples with `$transport` from the [offline setup](online-verification.md#run-the-examples-offline). For live use, supply authorized public identifiers and schedule each call through your application's provider-specific quota. Count all workers and earlier requests sharing the same IP address. Back off on throttling and respect `retryAfterSeconds`. Each lookup or page calls the PSR-18 client at most once for a GET. The underlying HTTP implementation can still retransmit a request. The library never switches providers.

Check `outcome` before using `value`. A `Found` page can contain zero exact matches. A `partial` result preserves supported facts when a field or row could not be used. Follow a continuation explicitly, with a page budget. Reconcile duplicates across pages because records can change during paging. Show the provider in `source` and the UTC `observedAt` alongside results.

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

An ISNI can identify a person. Never send it without independent confirmation of institutional scope. A false confirmation flag returns `OutOfScope` locally. [Reverse matching](https://ror.readme.io/docs/mapping) includes all statuses and checks every candidate's ISNIs. `totalCandidates` counts raw search results. [Pages](https://ror.readme.io/docs/api-paging) run from 1 through 500 with up to 20 candidates each. If `nextPage` is present, pass it as `page:` in the next call for the same ISNI. The last accessible page is partial when more candidates exist. Conflicting duplicate records on a page are omitted. Both methods accept up to 1 MiB per response, including all records on a page.

`NotFound` requires the reply that names the requested ID as missing, without conflicting record fields such as an organization ID or an active status. The wording comes from ROR’s [public source](https://github.com/ror-community/ror-api). The API documentation gives no such guarantee. Any other 404 yields `Unavailable`.

The [ROR API](https://ror.readme.io/docs/rest-api) allows 2,000 requests per IP per five minutes. The [client ID notice](https://ror.readme.io/docs/client-id) announces a lower limit of 50 for calls without a client ID. The notice reviewed in December 2026 deferred enforcement while client ID registration was paused. Check the notice before deployment. This client sends no client ID. [ROR data and identifiers](https://ror.org/about/terms/) are CC0. Credit ROR and link to the full record URL when displaying an entry.

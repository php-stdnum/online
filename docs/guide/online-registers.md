# Company status checks

**Unreleased.** These clients are available in the source tree only.

Use these clients only for known organizations you are authorized to check. Each operation below uses a [configured transport](online-verification.md) and calls the injected client at most once. The HTTP implementation or middleware can still retransmit a request. The client reads at most 64 KiB of response data plus one byte to detect overflow. Supply a PSR-18 client with finite timeouts. Disable redirects and automatic retries. Keep request bodies, response bodies and identifiers out of logs. Run these synthetic examples with `$transport` from the [offline setup](online-verification.md#run-the-examples-offline).

## Companies House URI

```php
use Stdnum\GB\CompanyNumber;
use Stdnum\Online\CompaniesHouse\CompaniesHouseClient;

$uk = new CompaniesHouseClient($transport);
$result = $uk->status(new CompanyNumber('sc012345'));
$status = $result->value?->status;
```

This negotiates JSON with the free [Companies House URI product](https://www.gov.uk/guidance/companies-house-data-products#uniform-resource-identifiers-uri). Only a matching `primaryTopic.CompanyNumber` can supply a status. In this example the canonical number is `SC012345`. A `Found` result with a null status means the company record omitted the status. Keep unfamiliar status text intact. For instance, a proposal to strike off and dissolution have different meanings. The customer guide gives 404 for a number that is not on the system, but no reply that sets it apart from a proxy or an address error. A readable 404 gives `Unknown`, including a page over the 8 KiB inspection limit. A read failure preserves `Unavailable`. The UTC observation time gives no guarantee about when the underlying state changed.

The [Companies House URI Customer Guide](https://assets.publishing.service.gov.uk/media/5d08c0f340f0b6094a379078/uniformResourceIdentifiersCustomerGuide.pdf) describes the number, status, HTTP errors and prefix coverage on pages 3–9. The client accepts all-digit company numbers and the status-capable prefixes on page 7. Other prefixes, including the name-and-number-only list on page 8, produce `OutOfScope` before dispatch. There is no REST key or fallback. The URI guide gives no numeric quota. Pace individual lookups across your workers and respect throttling.

Credit Companies House and include `$result->observedAt` when displaying the status. Review [re-use and third-party rights](https://www.gov.uk/government/publications/companies-house-accreditation-to-information-fair-traders-scheme/public-task-copyright-and-crown-copyright) before publishing. Avoid any suggestion of official endorsement. The projection omits names, addresses and filings.

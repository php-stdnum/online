# Company status and Swiss registration checks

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

## Irish Companies Registration Office

```php
use Stdnum\IE\CroCompanyNumber;
use Stdnum\Online\Cro\CroClient;

$cro = new CroClient($transport);
$result = $cro->status(new CroCompanyNumber('765432'));
$record = $result->value;
if ($record !== null) {
    $status = $record->status;
    $issues = $record->issues;
    $dates = [$record->statusDate, $record->dissolutionDate];
    $credit = CroClient::ATTRIBUTION . ' Retrieved ' . $result->observedAt->format(DATE_ATOM);
}
```

The [Company Records dataset](https://opendata.cro.ie/dataset/companies) is a daily snapshot including historical entries. The client selects four fields using a numeric company-number filter. It declines padded input such as `0765432` because that filter loses leading zeros. This gives `OutOfScope` and leaves the offline number unchanged. A malformed resource UUID gives `ConfigurationError` before dispatch. The client sends lowercase UUIDs. If the register echoes the UUID, it must match regardless of letter case.

The register can repeat the filter that it applied. If this echo names another company or adds a condition, the result is `Malformed`, with or without a row. A number, its exact decimal text, a list with only that value and the JSON text of such a filter all count as the same filter. Without an echo, a miss depends on the service and intermediaries honoring the original query. Two rows are enough to detect ambiguity. A successful response with no rows gives `NotFound`. More than one match gives `Ambiguous`. HTTP 404 indicates that the resource or endpoint is unavailable.

The status has its padding removed. Optional dates retain the reported calendar day (`YYYY-MM-DD`), independent of the observation time. A null value can indicate an absent field. Inspect `$record->issues` for the names of malformed non-null fields. An empty list means no such problem was detected. It gives no guarantee that all fields were present. There is no address, Eircode or VAT inference.

Use the [resource data dictionary](https://opendata.cro.ie/dataset/companies/resource/3fef41bc-b8f4-4b10-8434-ce51c29b1bba) to check field names, resource ID and last update. Monitor the dataset page for changes. When the publisher rotates the resource, confirm the new active Company Records schema and license, then pass the new UUID as `resourceId` to the constructor. The client keeps the CKAN destination fixed and performs no discovery or bulk download. The dataset page gives no numeric request limit. Coordinate a conservative request rate and observe any backoff.

Include `CroClient::ATTRIBUTION` in your application and identify any further changes. It credits the Companies Registration Office and links both the source and [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). Keep applicable notices when sharing, avoid extra restrictions and check third-party rights. These data have their own license, separate from the MIT license of this package.

## Swiss UID PublicServices

```php
use Stdnum\CH\Uid;
use Stdnum\CH\Vat;
use Stdnum\Online\SwissUid\SwissUidClient;
use Stdnum\Online\VerificationVerdict;

$swiss = new SwissUidClient($transport);
$assignment = $swiss->verifyAssignment(new Uid('CHE123456788'), institutional: true);
$assignmentMessage = match ($assignment->verdict) {
    VerificationVerdict::Positive => 'UID assigned',
    VerificationVerdict::Negative => 'No UID assignment',
    VerificationVerdict::Undetermined => 'Assignment unknown',
    default => 'Review the response',
};

// Schedule this separate request within the same Swiss quota.
$registration = $swiss->verifyVat(new Vat('CHE-100.000.070 TVA'), institutional: true);
$vatMessage = match ($registration->verdict) {
    VerificationVerdict::Positive => 'Active VAT registration',
    VerificationVerdict::Negative => 'No active VAT registration',
    VerificationVerdict::Undetermined => 'VAT status unknown',
    default => 'Review the response',
};
```

Set `institutional` to true only after establishing that the subject is an organization. The number alone cannot establish that. A false flag yields `Undetermined` with reason `OutOfScope`. A missing PSR-17 stream factory or PHP DOM extension gives reason `ConfigurationError` before dispatch. The client also checks for pending libxml errors before dispatch and before parsing a reply. It reports `ConfigurationError` and leaves these errors for the caller to handle. It discards its own parse diagnostics, including recovered namespace errors. The two operations have distinct meanings under the [BFS interface specification, sections 4.1.4 and 4.1.5](https://dam-api.bfs.admin.ch/hub/api/dam/assets/24605175/master).

* `verifyAssignment()` checks UID assignment, including closed organizations.
* `verifyVat()` checks active Swiss VAT (MWST) registration. Supply the actual declared VAT number. A branch or VAT group can have a different VAT UID from the organization's own UID.

The SOAP service returns only a boolean, without an echoed identifier. True gives `Positive` and false gives `Negative`. Retain the submitted number separately if you need to correlate answers. Never use the result object as a boolean. For `Undetermined`, check the [reason](online-verification.md#direct-checks) before deciding whether to retry.

The client checks SOAP 1.1, the exact response and result names, namespaces and boolean. It rejects DTDs and accepts only UTF-8. A SOAP fault always yields `Undetermined`. Even at HTTP 500 the client inspects the fault for a `Request_limit_exceeded` signal, which gives reason `Throttled`.

The interface specification prints the unseparated form `CHE` plus nine digits for `vatNumber` only. It describes `uid` as a string. The client sends the same form for both. An optional SOAP header entry is ignored. One marked `mustUnderstand` makes the reply `Malformed`.

**This service is due to close.** The Federal Statistical Office (BFS) plans to replace the UID register with a new platform, the [Business Enterprise Register](https://www.bfs.admin.ch/de/business-enterprise-register-ber-de). As announced by BFS and reviewed on 24 December 2026, the plan is to start the new platform at the beginning of the second half of 2028 and to close the UID register at the end of that year. SOAP web services 3.0 and 5.0, including the two operations used here, stop with it.

BFS plans token access for the new APIs. Its provisional [migration guide](https://dam-api.bfs.admin.ch/hub/api/dam/assets/36825482/master) also describes anonymous access to public information on legal units in section 3.2.1. A record lookup replaces the two yes-or-no checks. Public test access to the successor is expected in 2027 at the earliest. Check that page before you build on this client. The dates are provisional. The client has no calendar cutoff and makes no requests to the successor.

[Swiss Federal Chancellery service conditions](https://www.bk.admin.ch/de/uid-webservice) limit Public Services to **20 requests per minute**. Schedule both operations together with other public requests across all workers and hosts sharing the same caller budget. For example, reserve more than three seconds between dispatches and count failed attempts. Excess use can cause a temporary block. Honor any longer `retryAfterSeconds` delay. The adapter does no scheduling or automatic retries. Retain the verdict, BFS source and observation time. Avoid enumeration, relaying requests or republishing registry content.

# ARES, Polish VAT status, NPPES and French communes

Run the synthetic examples below with `$transport` from the [offline setup](online-verification.md#run-the-examples-offline). Confirm organizational scope independently before a real request. NPPES returns a [`VerificationResult`](online-verification.md#direct-checks) with a verdict. The other clients return a [`Result`](online-verification.md#lookups) with a lookup outcome. Both include the source and UTC observation time. No general search or contact details are available.

## Czech ARES

```php
use Stdnum\CZ\Ico;
use Stdnum\Online\Ares\AresClient;

$result = (new AresClient($transport))->lookup(new Ico('12345679'), institutional: true);
$legalForm = $result->value?->legalForm;
$reportedDic = $result->value?->reportedDic;
$seatCode = $result->value?->seatPostalCode;
$updated = $result->value?->updated;
```

[ARES](https://data.mf.gov.cz/api/ares.html) looks up one organization by its eight-digit IČO. The client checks the returned `ico` and reads the legal form code, update date and optional formation (`formed`) and termination (`ended`) dates. A different IČO gives `Malformed`.

A missing or undetermined legal form, missing update date, invalid date, unusable DIČ or inconsistent Czech seat address sets `partial`. Other fields may still be useful.

The [ARES schema](https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/v3/api-docs) distinguishes the reported `dic` from the VAT group number `dicSkDph`. Only the literal prefix CZ and the queried eight digits, accepted by the national DIČ validator, can supply `reportedDic`. It can be null even when the offline conversion succeeds. Neither observation confirms VAT registration or group membership.

`NotFound` requires a 404 with the documented error code `NENALEZENO` and no conflicting record fields such as `ico`. It applies to ARES alone. Any other 404 gives `Unavailable`. The [sources behind ARES](https://data.mf.gov.cz/pruvodce-daty/ares/) carry no guarantee of completeness or currency. Credit the Czech Ministry of Finance, include the update date and mark any changes.

The [address contract](https://mf.gov.cz/assets/attachments/2023-08-01_ARES-Technicka-dokumentace-Katalog-verejnych-sluzeb_v08.pdf#page=94) separates numeric `sidlo.psc` from nonstandard or foreign `pscTxt`. Only a seat standardized by the Czech register of territorial identification, addresses and real estate (RÚIAN) and marked CZ with no competing label or text code can return a typed PSČ. The client never pads digits. Both optional fields require a determined legal form. Retain the postal code only for a legitimate organizational purpose and keep locations out of logs.

The client returns `OutOfScope` for specific codes in the [Czech list of legal forms](https://apl2.czso.cz/iSMS/cisdet.jsp?kodcis=56): 101 to 108, 424 and 425, including forms closed between 2009 and 2013. It applies codes 100, 424 and 425 of the separate [Register of Persons list](https://apl2.czso.cz/iSMS/cisdet.jsp?kodcis=149) in the same way. Form 000 means not determined yet. A missing, malformed or undetermined main form leaves the record partial without a postal code or DIČ. A three-digit code outside the exclusions can pass even if unlisted. This filter cannot establish institutional scope on its own.

Limit all consumers to 500 calls per minute per user. Serialize requests, avoid repeated or incorrect queries and never enumerate or spread traffic over IP addresses to evade limits. Read limit 256 KiB.

## Polish national VAT status

`KasClient::status()` requires a validated `Stdnum\PL\Vat` for the NIP, a `YYYY-MM-DD` date string and the boolean `$institutional`. Pass `true` only for an independently confirmed organization.

```php
use Stdnum\Online\Kas\KasClient;
use Stdnum\Online\Outcome;
use Stdnum\PL\Vat;

$result = (new KasClient($transport))->status(new Vat('1234563218'), '2024-02-29', institutional: true);
$registration = match ($result->outcome) {
    Outcome::Found => $result->value?->status->name,
    Outcome::NotFound => 'No entry for this NIP on this date',
    default => 'Status unknown',
};
```

[API WL2](https://www.gov.pl/web/kas/api-wykazu-podatnikow-vat) checks one NIP at one explicit calendar date. The service covers the current year and the five years before it. It counts **50,000 requests per day for each IP address** and can block access until midnight when the limit is reached. Spread calls over time and across every application behind that address. The authority logs the queries. Read limit 32 KiB. No bank account or representative lookup is involved.

The client checks the NIP and the date in the reply before accepting a result. Read the outcome first. Only a `Found` result has a record.

| WL2 code | Outcome | Meaning for the requested date |
| --- | --- | --- |
| B | `NotFound` | No entry for this NIP on the queried VAT list |
| N | `Found` | Listed as `VatStatus::Unregistered` |
| C | `Found` | Listed as `VatStatus::Active` |
| Z | `Found` | Listed as `VatStatus::Exempt` |

Absence from the list says nothing about whether the entity exists. The status code determines the answer. WL2 makes the text label optional and specifies no label for B. A conflicting label, an unknown code or a conflicting identifier gives `Malformed`.

An invalid calendar date gives `OutOfScope` locally. A rejected NIP (I) or a date outside the covered range (D) gives `ServiceError`. A disabled service (X), HTTP 404 or a database update (`WL-195` just finished, `WL-196` in progress) gives `Unavailable`. HTTP 429 gives `Throttled`. Wait for the restriction to clear before trying again.

The client does not collect the authority’s transaction receipt or call VIES. The official test service confirmed the reply format. On 27 December 2026 a production lookup returned a matching NIP and date with a recognized status. This observation covers one institution.

## US organization directory

```php
use Stdnum\Online\Nppes\NppesClient;
use Stdnum\Online\VerificationVerdict;
use Stdnum\US\Npi;

$result = (new NppesClient($transport))->verifyOrganization(new Npi('1232131239'), institutional: true);
$message = match ($result->verdict) {
    VerificationVerdict::Positive => 'Organization listed',
    VerificationVerdict::Negative => 'No matching organization listing',
    VerificationVerdict::Undetermined => 'Listing unknown',
    default => 'Review the response',
};
```

[CMS NPPES Read API 2.1](https://npiregistry.cms.hhs.gov/api-page) receives a known organization NPI with the type filter `NPI-2`. The [verdict](online-verification.md#direct-checks) is `Positive` only for the exact number and type. A zero count and an empty result list give `Negative` for this query. An HTTP error, mismatched key or contradictory count gives `Undetermined`. Never use the result object as a boolean. For `Undetermined`, inspect `reason` before deciding what to do next.

Never submit an individual NPI. Responses can contain contact details, so disable HTTP logging and storage. A negative verdict cannot distinguish deactivation from absence or another type. A bare HTTP 404 leaves the verdict undetermined with reason `Unavailable`. A listing in the [daily directory](https://www.cms.gov/medicare/regulations-guidance/administrative-simplification/data-dissemination) does not establish a license, credential or ability to practice. The listing format was observed for one organization.

CMS does not document the format of an error. Check known organizations only occasionally. CMS applies an hourly limit without publishing its size and requires the downloadable file for bulk queries. The client does not paginate or issue bulk queries. Read limit 256 KiB.

## French postal codes and communes

```php
use Stdnum\FR\CodePostal;
use Stdnum\Online\GeoFrance\GeoFranceClient;

$geo = new GeoFranceClient($transport);
$result = $geo->communes(new CodePostal('01234'));
if ($result->value !== null) {
    $communes = $result->value->communes;
    $partial = $result->value->partial;
}
```

This synthetic example is for a fake transport. One [DINUM API Géo request](https://geo.api.gouv.fr/decoupage-administratif/communes) asks for current communes by postal code. Only rows with the exact code in `codesPostaux` contribute. A postal code can serve several communes, and each commune can have several postal codes. The result gives each distinct [INSEE commune code](https://www.insee.fr/fr/information/8740222) as reported text (`code`) and its optional `name`. A commune code can contain letters. For Paris, Lyon and Marseille the service returns the city, while Sirene addresses use the arrondissement code. Do not compare those two directly. Never infer a unique address, resident or delivery guarantee.

An empty list yields `NotFound`. Conflicting names for one commune code yield `Ambiguous`. A nonempty reply with no usable exact match yields `Malformed`. Inspect `partial` for unusable rows or absent names. Even a clean reply cannot establish complete geographical coverage. The client caps the body at 256 KiB. Coordinate [50 requests per second per IP](https://www.data.gouv.fr/dataservices/api-decoupage-administratif-api-geo) across applications. [DINUM may retain submitted data](https://geo.api.gouv.fr/cgu). Send only the postal code.

Credit DINUM API Géo, INSEE and La Poste under the [Licence Ouverte 2.0](https://www.data.gouv.fr/pages/legal/licences/etalab-2-0). Link to the [data sources](https://github.com/datagouv/decoupage-administratif#sources) and include the latest applicable data update when displaying results. The observation time records the lookup and cannot establish the date of the underlying data.

# Institutional records in France, Norway, Finland and Poland

Use a [configured transport](online-verification.md) with finite timeouts, redirects and automatic retries disabled. Use the [offline setup](online-verification.md#run-the-examples-offline) for these synthetic examples. It supplies the `$transport` used below. In production, check that you may make the request and that the number belongs to an organization **before** sending any request. A valid identifier alone cannot tell you whether it belongs to a private trader. Never send a personal identifier or use these methods to find people.

Use postal codes only for a verified institutional need. They may relate to a home office. Keep them out of public directories, logs and unsolicited marketing. A registry code alone cannot establish occupancy, delivery or a current operating address. The clients omit street names and other address text.

Each method calls the PSR-18 client at most once for a GET. The underlying HTTP implementation can still retransmit a request. The outer result describes the request, its source and the UTC observation time. Check `outcome` before interpreting `value`. When a record has `partial` set, some requested information was absent or unusable. Other fields can still be useful. Never infer a negative from a missing field. A successful projection does not guarantee a complete registry history.

| Client | Response limit | What `NotFound` means | Other missing replies |
| --- | ---: | --- | --- |
| RechercheClient | 512 KiB | An exact search with zero results | HTTP 404 is `Unavailable`. A matched unit without the requested establishment is `Unknown`. |
| BrregClient | 256 KiB | HTTP 404 without content, as [documented](https://data.brreg.no/enhetsregisteret/api/dokumentasjon/no/index.html) for this main unit | HTTP 410 for the same number is `Removed`. A 404 page with content is `Unavailable`. An intermediary returning the same complete, empty 404 as the register is indistinguishable from a genuine miss. |
| PrhClient | 512 KiB | Zero results for this Business ID in the covered companies | HTTP 404 is `Unavailable`. |
| KrsClient | 1,500,000 bytes | None. The ministry documents no reply that identifies a miss | A readable 404 gives `Unknown`, even over the inspection limit. A failed read gives `Unavailable`. |

Limits apply to the response stream. The reader can consume one extra byte to detect overflow. Multiple candidates yield `Ambiguous`. A conflicting key yields `Malformed`. A record matching a specific exclusion yields `OutOfScope` without any of its data. Check the organization independently before sending its identifier. Pace calls across your workers and respect `retryAfterSeconds`. No numeric request ceiling was confirmed for the Norwegian, Finnish or Polish routes below. Avoid bursts and repeated queries. Keep request URLs and response data out of traces, logs and storage.

## France

```php
use Stdnum\FR\Siren;
use Stdnum\FR\Siret;
use Stdnum\Online\France\RechercheClient;

$france = new RechercheClient($transport);
$siren = new Siren('123456782');

$unit = $france->entity($siren, institutional: true);
$headquarters = $unit->value?->headquarters;
$retained = $unit->value?->retainedSiren;

$site = $france->establishment(new Siret('12345678200010'), institutional: true);
$reportedParent = $site->value?->siren;
$siteActive = $site->value?->establishmentActive;
$officeCode = $site->value?->headquartersPostalCode;

$vat = $france->vatNumbers($siren, institutional: true);
$reportedNumbers = $vat->value?->vatNumbers;
```

[Recherche d’entreprises](https://www.data.gouv.fr/dataservices/api-recherche-dentreprises) can show the recorded headquarters for a SIREN even when the matching establishments list is empty. Treat that list as search results. It can omit sites. A SIRET lookup requires one matching establishment and the same SIREN in the parent record. Two rows for the same SIRET give `Ambiguous` with no record, even when they agree.

The client maps A to `true` for both `active` and `establishmentActive`. C gives `false` for the legal unit and F gives `false` for the site. Missing or unrecognized states give `null`. If the single matching row and the headquarters report different states for the same SIRET, `establishmentActive` is null and `partial` is true. The [offline conversions](https://github.com/php-stdnum/php-stdnum/blob/v0.5.1/docs/guide/relationships.md) extract the parent or construct a SIRET with a supplied NIC without checking the register.

When INSEE reports a duplicate assignment in [`siren_conserve`](https://recherche-entreprises.api.gouv.fr/openapi.json), `entity()` keeps the original query and exposes the distinct reference SIREN as `retainedSiren`. It never follows the reference. Null means no usable reference was returned. A malformed or self-referential value marks the result partial.

Only an exact SIRET lookup can expose `headquartersPostalCode`. The matching establishment and headquarters must agree on their SIRET, headquarters role, commune and postal code. Each must have `statut_diffusion_etablissement` set to O. The client skips foreign addresses and withholds inconsistent locations. A branch can still have a public SIRET without an available headquarters code. See [INSEE on partial disclosure](https://www.insee.fr/fr/information/7076590).

Only `vatNumbers()` requests the DGFiP list. Keep the query with the returned record and check `partial` before using its `vatNumbers` field.

| Query and reply | `vatNumbers` | Effect on `partial` |
| --- | --- | --- |
| `entity()` or `establishment()` | `null` | None |
| `vatNumbers()` with an explicit null or empty list | `[]` | None |
| `vatNumbers()` with a missing or unreadable field | `null` | Set to true |
| `vatNumbers()` with a list of numbers | Distinct `Stdnum\FR\Vat` values for this SIREN | Set to true if any entry is unusable |

The service can send null when it has no number to publish. A list of unusable entries also yields `[]`, with `partial` set. Other fields can make any of these records partial. An empty list cannot establish non-registration. This snapshot supplies no individual effective dates and makes no VIES call.

The client sends `User-Agent: php-stdnum (institutional SIREN/SIRET lookup)`. A default client header will not replace it.

The [search contract](https://recherche-entreprises.api.gouv.fr/openapi.json) ignores filters on direct keys. Set `institutional` only after independent confirmation. False prevents dispatch. All three methods then require full dissemination (`statut_diffusion` O) and a four-digit [INSEE legal category](https://www.insee.fr/fr/information/2028129). They return `OutOfScope` for a sole trader (every category beginning with 1), for the groups of natural persons 2110, 2210 and 2310, and when either field is absent. A null category or dissemination status and the statuses N and P also give `OutOfScope`. An invalid category format with full dissemination gives `Malformed`. A four-digit code outside the exclusions can pass even if unlisted. Headquarters disclosure is checked separately.

`prospectingOpposed` repeats the objection to commercial prospecting recorded in the French National Business Register (RNE). Treat null as unknown. It never grants permission. Check the current status at the source before any prospecting and follow the [Sirene dissemination rules](https://www.data.gouv.fr/dataservices/api-sirene-open-data). Do not reconstruct masked data. Maximum rates are **7 requests per second per IP** and **30 per second per autonomous system number (ASN)**. Under heavy load the operator can restrict access and serve public bodies first. Coordinate both across applications and respect backoff on HTTP 429.

Credit DINUM and the relevant source under [Licence Ouverte 2.0](https://www.data.gouv.fr/pages/legal/licences/etalab-2-0). Show its last update or provide an effective link to the dated source. `unitUpdatedAt` is the last INSEE update of the legal unit (`date_mise_a_jour_insee`), without a time zone. It is null for a unit absent from Sirene. The client ignores `date_mise_a_jour`, which follows the search index in the [published source](https://github.com/annuaire-entreprises-data-gouv-fr/search-infra). Obtain the [DGFiP source update](https://www.data.gouv.fr/datasets/numeros-de-tva-intracommunautaire-francais) separately for VAT data. Never present the observation time as the source update.

## Norway

```php
use Stdnum\NO\Organisasjonsnummer;
use Stdnum\Online\Brreg\BrregClient;

$norway = new BrregClient($transport);
$unit = $norway->lookup(new Organisasjonsnummer('987654309'), institutional: true);
$reportedMva = $unit->value?->vatRegistered;
$deletionDate = $unit->value?->deletedOn;
$businessCode = $unit->value?->businessPostalCode;
```

The Norwegian value added tax register is known as the MVA register. The [Enhetsregisteret v2 main-unit endpoint](https://data.brreg.no/enhetsregisteret/api/dokumentasjon/no/index.html) reports `registrertIMvaregisteret` directly. Test `$reportedMva === false` for an explicit negative. Null means unknown. Keep `vatRegisteredOn` separate from `deletedOn`. The client declines an unconfirmed institutional input locally and rejects a returned [ENK sole proprietorship or PERS individual](https://www.brreg.no/bedrift/organisasjonsformer/). A missing or unusable form leaves the record partial with neither MVA nor postal code.

The filter compares the trimmed text with ENK and PERS. Other nonempty text of up to 128 bytes without ASCII control characters can pass, even an unfamiliar code or punctuation. The register does not say whether the forms BO, SAM and TVAM can concern an individual, so confirm those yourself.

The register documents an empty HTTP 404 for a miss. An HTML error page, an explicit read failure or a conflicting `Content-Length` gives `Unavailable`. The service need not send `Content-Length: 0`. If a transfer stops before the first byte and the HTTP client reports clean EOF with no useful length or error, the PSR-7 response can look exactly like a genuine empty 404. Use an HTTP stack that reports broken transfers and seek independent confirmation for consequential decisions.

A deleted unit answers with status 200, a `deletedOn` date and fewer fields. Its MVA flag is null and the record is complete. The published format has no flag for a deleted unit. If a reply carries one anyway, the record keeps both facts, so read `deletedOn` before the flag. A unit withdrawn from the open data, for example for legal reasons, answers 410 and yields `Removed`. The register asks holders of copies to delete them too.

`businessPostalCode` comes from `forretningsadresse.postnummer` with country NO. The separate mailing address is ignored. The client omits the code for deleted units and for business addresses with an FADR annotation. Preserve the four digits including leading zeros.

When using these results, credit [Brønnøysundregistrene](https://www.brreg.no/bruke-data-fra-bronnoysundregistrene/datasett-og-api/) as supplying data under [NLOD 2.0](https://data.norge.no/nlod/en/2.0). Link both, mention the selected fields and identify any further changes. Avoid misleading presentation and implied endorsement. Stop using and remove information outside the license.

## Finland

```php
use Stdnum\FI\Ytunnus;
use Stdnum\Online\Prh\PrhClient;

$finland = new PrhClient($transport);
$record = $finland->lookup(new Ytunnus('0123450-3'));
$businessStatus = $record->value?->businessStatus;
$streetCode = $record->value?->streetPostalCode;
$mailingCode = $record->value?->mailingPostalCode;
$periods = [];
foreach ($record->value?->vatEntries ?? [] as $entry) {
    $periods[] = [$entry->role, $entry->start, $entry->end];
}
```

The daily [PRH open data service](https://avoindata.prh.fi/en/info/swagger-ui) covers companies registered or pending at the Trade Register and excludes private traders. Check the [Business ID status](https://avoindata.prh.fi/opendata-ytj-api/v3/description?code=STATUS3&lang=en) independently of the trade register code. For example, `BusinessStatus::Pending` concerns the ID, while `tradeRegisterStatus` of `'1'` means registered in the Trade Register. The client accepts the single digits 0 to 4 for the latter. The schema does not fix that range. `lastModified` is a source timestamp without a time zone.

The client reads VAT entries from [register 6](https://avoindata.prh.fi/opendata-ytj-api/v3/description?code=REK&lang=en) and preserves the [registration type](https://avoindata.prh.fi/opendata-ytj-api/v3/description?code=REK_KDI&lang=en) and dates for each recognized entry. Each `role` is a `Stdnum\Online\Prh\VatRole`. For example, `Business` covers business activity, `ImmovableProperty` concerns real estate and `EuServicesNotification` records a duty to notify.

Periods can overlap. An absent end date cannot prove a current obligation. An unknown type or an entry marked incorrect sets `partial`. A null list indicates unavailable data, while an empty list contains no usable VAT entries.

The [PRH v3 Address schema](https://avoindata.prh.fi/opendata-ytj-api/v3/schema?lang=en) separates street (1) from mailing (2). The client reads `streetPostalCode` and `mailingPostalCode` independently for up to two addresses. **More than two addresses** leave both codes null and set `partial`.

| Evidence for one role | Postal code | Effect on `partial` |
| --- | --- | --- |
| Country `FI` and a valid five-digit string | Kept | None |
| No country, consistent municipality and a valid five-digit string | Kept | None |
| Another two-letter uppercase country code | Null | None |
| No address or no postal code | Null | None |
| No country and no usable municipality, or conflicting municipalities | Null | Set to true |
| Malformed country or unusable Finnish postal code | Null | Set to true |
| Two addresses with a postal code for this role, even the same code | Null | Set to true |

The schema makes `country` optional. For an omitted, null or empty country the client requires at least one three-digit municipality code in the post offices. All non-null codes must have that form and agree. This checks consistency only. It cannot verify municipality membership or establish the country.

Credit PRH and link the original data and [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). Mention that these are selected fields and identify any other changes. Retain applicable notices. Avoid PRH or YTJ logos and presentation suggesting an official service.

## Poland

```php
use Stdnum\Online\Krs\KrsClient;
use Stdnum\Online\Krs\Register;
use Stdnum\PL\Krs;

$poland = new KrsClient($transport);
$extract = $poland->lookup(new Krs('0000001234'), Register::Entrepreneurs);
// Separate association query, without a NIP projection.
$association = $poland->lookup(new Krs('0000001235'), Register::Associations);
$asOf = $extract->value?->asOf;
$nationalNip = $extract->value?->nip;
$generatedAt = $extract->value?->generatedAt;
$retrievedAt = $extract->observedAt;
```

Select `Register::Entrepreneurs` for P or `Register::Associations` for S in the [KRS current extract API](https://prs.ms.gov.pl/krs/openApi). Keep all ten KRS digits, including leading zeros. Only P exposes a national NIP, when supplied and accepted by `Stdnum\PL\Vat`. A null NIP on S reflects that scope. Finding a NIP does not establish VAT registration. No REGON is derived from the extract. The ministry’s [catalog entry](https://dane.gov.pl/pl/dataset/27606,api-krajowego-rejestru-sadowego-api-krs) says the API needs no token and lists no download limit.

The API page documents 404 for an entity that was not found, but neither the reply body nor the extract fields. A gateway or a retired route can send the same status, so a readable 404 gives `Unknown` with `httpStatus` 404. An oversized page also gives `Unknown`, while a read failure preserves `Unavailable`. `Unknown` can mean an entity absent from the selected register or one that was struck off. Check the portal before you conclude either.

Follow the [Ministry’s reuse conditions](https://www.gov.pl/web/sprawiedliwosc/ponowne-wykorzystywanie). Credit Ministerstwo Sprawiedliwości and describe the projection and any changes. Supply the production and retrieval times when reusing information. `generatedAt` is the reported extraction time in Polish local time, without a zone. `asOf` is the separate state date from `stanZDnia`. If the production time is missing, obtain it before reuse requiring that attribution. The API does not supply a certified extract through this client.

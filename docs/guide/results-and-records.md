# Results and records

## Outcomes

Read `$result->outcome` for a lookup. For an `Undetermined` direct check, read `$result->reason`. Both use `Stdnum\Online\Outcome`. Only lookups can report `Found` or `NotFound`.

| Outcome | What happened | What to do |
| --- | --- | --- |
| `Found` | The service returned a matching record. `works()`, `worksByIsbn()` and `byIsni()` return a page of results instead, and an ANAF batch returns one entry for each number. | Read `value`. A field can still be false, null or incomplete. A page can be empty, and each entry of a batch has its own outcome. |
| `NotFound` | The service reported no match for this query. | Treat it as the answer of this service only. |
| `Removed` | The register withdrew the record. Brønnøysund only. | Delete your copy too, as the register asks. |
| `Unknown` | The service answered without settling the question. | Keep the question open. |
| `Ambiguous` | Several rows matched or contradicted each other. | Check the register yourself. |
| `Malformed` | The reply broke the documented format or named another identifier. | Discard it. |
| `OutOfScope` | This client does not cover the input, the confirmation is missing or the record is restricted. | Do not repeat the call. |
| `ConfigurationError` | A local prerequisite is missing, such as a PSR-17 factory or the DOM extension. | Fix the setup. |
| `ServiceError` | The service rejected the request or reported an error of its own. | Check the request before you repeat it. |
| `AccessDenied` | HTTP 401 or 403, or an explicit access refusal. | Stop and check the access rules. |
| `Throttled` | The service is limiting requests. | Wait at least `retryAfterSeconds`. If it is null, choose a longer pause. |
| `Unavailable` | The service was down or its reply could not be read. | Try again later. |
| `Timeout` | VIES reported a timeout. | Try again later. |
| `TransportError` | The HTTP client failed before a usable reply arrived. The service may still have received the request. | Check your HTTP client, then try again later. For ANAF, read [unknown waits](online-anaf.md#when-the-wait-is-unknown) first. |
| `Redirect` | The service answered with a redirect. The library did not follow it. | Look for an update of this package. |
| `TooLarge` | The reply exceeded the size limit of the client. | Do not repeat the call. |
| `Discontinued` | The provider closed the service for good. No client in this release returns it. | Stop scheduling calls. |
| `LocalThrottle` | Your own ANAF gate is busy or still in its pause. | Wait `retryAfterSeconds`. |
| `GateFailure` | The ANAF gate cannot trust its stored state. | Follow the [recovery steps](online-anaf.md#recover-after-an-interruption). |

## Direct checks

These methods return a `Stdnum\Online\VerificationResult`. Read `$result->verdict` for the answer to the question below.

| Method | Question |
| --- | --- |
| `ViesClient::verify()` | Is the VAT registration valid for intra-EU trade? |
| `SwissUidClient::verifyAssignment()` | Was the UID assigned? |
| `SwissUidClient::verifyVat()` | Is the VAT registration active? |
| `NppesClient::verifyOrganization()` | Does the directory list this number as an organization? |

Keep `Undetermined` pending. A negative answer applies only to the question asked. Each result includes `source`, `observedAt`, `httpStatus` and `retryAfterSeconds`. Direct checks also expose `reason`, `fromCache` and the optional VIES `trader`. See [diagnostic output](online-verification.md#record-or-serialize-a-result).

## Records

Each method returns a `Stdnum\Online\Result`. The table gives the type of `$result->value` when `$result->outcome` is `Outcome::Found`. For every other outcome the value is null. Names are relative to `Stdnum\Online`.

| Method | `value` | Properties |
| --- | --- | --- |
| `AnafClient::lookup()` | `Anaf\Record` | `cui`, `date`, `vat`, `cashAccounting`, `inactive`, `eInvoice`, `tradeRegister`, `reportedCaen`, `issues` |
| `AnafClient::batch()` | `Anaf\Batch` | `date`, `items`, `partial` |
| `AresClient::lookup()` | `Ares\Organization` | `ico`, `legalForm`, `updated`, `formed`, `ended`, `seatPostalCode`, `reportedDic`, `partial` |
| `BrregClient::lookup()` | `Brreg\Entity` | `number`, `vatRegistered`, `vatRegisteredOn`, `deletedOn`, `businessPostalCode`, `partial` |
| `CompaniesHouseClient::status()` | `CompaniesHouse\CompanyStatus` | `company`, `status` |
| `CroClient::status()` | `Cro\CompanyStatus` | `company`, `resourceId`, `status`, `statusDate`, `dissolutionDate`, `issues` |
| `CrossrefClient::agency()` | `Crossref\Agency` | `doi`, `id` |
| `CrossrefClient::work()` | `Crossref\Work` | `doi`, `type`, `serials`, `isbns`, `partial` |
| `CrossrefClient::journal()` | `Crossref\Journal` | `issn`, `serials`, `partial` |
| `CrossrefClient::works()` | `Crossref\Works` | `issn`, `works`, `totalCandidates`, `nextCursor`, `partial` |
| `CrossrefClient::worksByIsbn()` | `Crossref\IsbnWorks` | `isbn`, `works`, `totalCandidates`, `nextCursor`, `partial` |
| `DataCiteClient::lookup()` | `DataCite\FindableRecord` | `doi`, `resourceTypeGeneral`, `updated`, `versions`, `otherDoiRelations`, `publisherRor`, `containers`, `partial` |
| `DoiFoundationClient::agency()` | `DoiFoundation\Agency` | `doi`, `name` |
| `RechercheClient::entity()` | `France\LegalUnit` | `siren`, `active`, `unitUpdatedAt`, `headquarters`, `retainedSiren`, `prospectingOpposed`, `partial` |
| `RechercheClient::establishment()` | `France\LegalUnit` | `siren`, `active`, `unitUpdatedAt`, `establishment`, `establishmentActive`, `headquartersPostalCode`, `prospectingOpposed`, `partial` |
| `RechercheClient::vatNumbers()` | `France\LegalUnit` | `siren`, `active`, `unitUpdatedAt`, `vatNumbers`, `prospectingOpposed`, `partial` |
| `GeoFranceClient::communes()` | `GeoFrance\Communes` | `postalCode`, `communes`, `partial` |
| `KasClient::status()` | `Kas\Registration` | `nip`, `date`, `status` |
| `KrsClient::lookup()` | `Krs\Extract` | `krs`, `register`, `asOf`, `generatedAt`, `nip`, `partial` |
| `PrhClient::lookup()` | `Prh\Company` | `businessId`, `businessStatus`, `tradeRegisterStatus`, `lastModified`, `vatEntries`, `streetPostalCode`, `mailingPostalCode`, `partial` |
| `RorClient::lookup()` | `Ror\Organization` | `ror`, `status`, `lastModified`, `isnis`, `preferredIsni`, `relationships`, `partial` |
| `RorClient::byIsni()` | `Ror\Matches` | `isni`, `matches`, `totalCandidates`, `nextPage`, `partial` |

Some properties hold a list of entries. The names below are relative to `Stdnum\Online`.

| Property | Class of each entry | Its properties |
| --- | --- | --- |
| `Anaf\Batch::$items` | `Anaf\Entry` | `cui`, `outcome`, `record` |
| `Crossref\Works::$works`, `Crossref\IsbnWorks::$works` | `Crossref\Work` | As for `work()` above |
| `Crossref\Work::$serials`, `Crossref\Journal::$serials` | `Crossref\Serial` | `issn`, `medium` |
| `DataCite\FindableRecord::$versions` | `DataCite\VersionLink` | `role` as `DataCite\VersionRole`, `target` |
| `DataCite\FindableRecord::$containers` | `DataCite\ContainerLink` | `role` as `DataCite\ContainerRole`, `target` |
| `GeoFrance\Communes::$communes` | `GeoFrance\Commune` | `code`, `name` |
| `Prh\Company::$vatEntries` | `Prh\VatEntry` | `role` as [`Prh\VatRole`](#finnish-vat-entries), `start`, `end` |
| `Ror\Organization::$relationships` | `Ror\Relationship` | `role` as `Ror\Role`, `target` |
| `Ror\Matches::$matches` | `Ror\Organization` | As for `lookup()` above |

The `status` of a ROR record is a `Ror\Status`, and the `status` of a KAS record is a `Kas\VatStatus`. CRO and Companies House give the text that the register reported.

KAS returns `NotFound` for code B on the requested date. Code N describes a record without registration and still returns `Found`. A French VAT list that was requested and explicitly empty is distinct from an unrequested list. A missing DataCite relationship count is unknown, even when other fields are usable.

## Finnish VAT entries

`Stdnum\Online\Prh\VatRole` keeps the registration type that PRH reports for each entry. `Business` is liability for business activity. `ForeignCompanyNotification` and `EuServicesNotification` record a duty to notify and do not establish VAT liability. PRH publishes [the full text of each code](https://avoindata.prh.fi/opendata-ytj-api/v3/description?code=REK_KDI&lang=en).

| Case | PRH code |
| --- | --- |
| `Business` | 80 |
| `ImmovableProperty` | 82 |
| `AgricultureAndForestry` | 83 |
| `ReindeerHusbandry` | 84 |
| `ForeignCompanyNotification` | 85 |
| `BuyerOrSelfSupply` | 86 |
| `EuServicesNotification` | 87 |
| `Art` | 88 |
| `GrazingAssociationCoOwner` | P84 |
| `GroupMember` | V80 |

## What each call sends

These are the destinations the clients request. Verify your transport’s proxy and redirect settings. A URL usually ends up in the access log of the service and of any proxy between you.

| Service | Host | Identifier travels in | `institutional: true` |
| --- | --- | --- | --- |
| VIES | `ec.europa.eu` | POST body | no |
| ANAF | `webservicesp.anaf.ro` | POST body, with the date | yes |
| Recherche d’entreprises | `recherche-entreprises.api.gouv.fr` | URL | yes |
| Brønnøysund | `data.brreg.no` | URL | yes |
| PRH | `avoindata.prh.fi` | URL | no |
| KRS | `api-krs.ms.gov.pl` | URL | no |
| KAS | `wykazpodatnikowvat.mf.gov.pl` | URL, with the date | yes |
| ARES | `ares.gov.cz` | URL | yes |
| Companies House | `data.companieshouse.gov.uk` | URL | no |
| CRO | `opendata.cro.ie` | URL | no |
| Swiss UID | `www.uid-wse.admin.ch` | POST body | yes |
| NPPES | `npiregistry.cms.hhs.gov` | URL | yes |
| API Géo | `geo.api.gouv.fr` | URL | no |
| ROR | `api.ror.org` | URL | `byIsni()` only |
| Crossref | `api.crossref.org` | URL | no |
| DataCite | `api.datacite.org` | URL | no |
| DOI Foundation | `doi.org` | URL | no |

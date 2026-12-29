# Operation catalog

Choose a question. The bold labels summarize the inputs. Follow the method links for PHP examples, usage limits and attribution requirements. The 17 services expose 26 query methods covering 44 distinct operations. A response can answer several questions. Five publication questions have two independent sources, giving 49 service and operation pairs. Choose a provider explicitly. The library never tries another provider to resolve a disagreement.

Use validated objects from `php-stdnum/php-stdnum`. Confirm institutional scope before submitting an organization identifier and check [which calls require an explicit declaration](results-and-records.md#what-each-call-sends). Local validation alone cannot establish assignment or registration.

Try the [directory and publication examples](online-examples.php) or the [VIES example](vies-example.php) with synthetic responses. Both run offline. See [transport and results](online-verification.md) for setup, quotas, errors and privacy.

[Direct checks](#direct-checks) · [Tax and business records](#tax-and-business-records) · [French legal units and establishments](#french-legal-units-and-establishments) · [Postal codes and communes](#postal-codes-and-communes) · [Research organizations](#research-organizations) · [Publications and identifiers](#publications-and-identifiers)

## Direct checks

These methods return a [`Stdnum\Online\VerificationResult`](online-verification.md#direct-checks). Test `$result->verdict` for `Positive`, `Negative` or `Undetermined`. Only the last has a failure reason. Using the result object as a boolean would also accept a negative or inconclusive answer.

### Intra-EU VAT registration

**Validated EU or national VAT object** · [`ViesClient::verify()`](vies.md#check-a-registration)

Pass a `Stdnum\EU\Vat` or an eligible `Stdnum\Contract\NationalVatNumber` as `$subject`. VIES checks registration for cross-border transactions. A negative verdict cannot settle domestic VAT status or ownership. An outage leaves the verdict `Undetermined`.

### Swiss UID assignment

**Swiss UID and institutional confirmation** · [`SwissUidClient::verifyAssignment()`](online-registers.md#swiss-uid-publicservices)

An assigned UID can belong to a closed organization.

### Active Swiss VAT registration

**Swiss VAT number and institutional confirmation** · [`SwissUidClient::verifyVat()`](online-registers.md#swiss-uid-publicservices)

Use the declared VAT number. A group or branch can use a different number from the organization’s UID.

### US organization listing

**Organization NPI and institutional confirmation** · [`NppesClient::verifyOrganization()`](online-additional.md#us-organization-directory)

Check for an exact NPI-2 listing. Absence from this query cannot distinguish deactivation from other reasons.

## Tax and business records

Each [lookup](online-verification.md#lookups) below returns a `Stdnum\Online\Result`. Check `$result->outcome`. Only `Found` carries a [record, page or batch](results-and-records.md#records) in `$result->value`. A missing field or an empty list cannot establish a negative. Inspect `partial` or `issues` where available.

For one organization, `AnafClient::lookup(Vat $cui, string $date, bool $institutional): Result` requires all three arguments. Pass a validated `Stdnum\RO\Vat`, a calendar date in `YYYY-MM-DD` format and `institutional: true` only after independently confirming the organization. Passing `false` or an invalid date yields `OutOfScope` locally.

For a batch, supply a list of 1–100 distinct CUI values as `Stdnum\RO\Vat` objects for the same date and confirm eligibility for every entry. Inspect each entry’s own outcome and `record`. Both calls require [one shared ANAF gate](online-anaf.md#share-one-budget) with at most one request per second per operational client. A blocked or failed request leaves registration unknown.

### Romanian trade register number

**Romanian CUI (`Stdnum\RO\Vat`), date and institutional confirmation** · [`AnafClient::lookup()`](online-anaf.md#look-up-one-organization), [`AnafClient::batch()`](online-anaf.md#schedule-batches)

Read `tradeRegister` when ANAF supplies a usable ONRC number. A missing number gives no evidence about incorporation.

### Romanian tax indicators

**Romanian CUI (`Stdnum\RO\Vat`), date and institutional confirmation** · [`AnafClient::lookup()`](online-anaf.md#look-up-one-organization), [`AnafClient::batch()`](online-anaf.md#schedule-batches)

To check Romanian VAT status on a given date, read `vat` on the ANAF record. A `Found` record can report `true`, `false` or `null` (unknown). The same distinction applies independently to `cashAccounting`, `inactive` and `eInvoice`.

### Romanian electronic invoicing and activity

**Romanian CUI (`Stdnum\RO\Vat`), date and institutional confirmation** · [`AnafClient::lookup()`](online-anaf.md#look-up-one-organization), [`AnafClient::batch()`](online-anaf.md#schedule-batches)

Read `eInvoice` and the reported activity code `reportedCaen`. A listing cannot decide whether a transaction requires an invoice.

### Polish VAT status

**NIP (`Stdnum\PL\Vat`), date and institutional confirmation** · [`KasClient::status()`](online-additional.md#polish-national-vat-status)

For a listed NIP, read `status` to distinguish an unregistered taxpayer, active registration and exemption. `NotFound` means the NIP was absent from the queried Polish VAT list on this date.

### Polish register extract

**KRS number and register** · [`KrsClient::lookup()`](online-business.md#poland)

Choose entrepreneurs or associations. Keep `asOf`, `generatedAt` and the observation time separate.

### Polish tax identifier

**KRS number and register P** · [`KrsClient::lookup()`](online-business.md#poland)

Read `nip` from the entrepreneurs’ extract when available. Register S does not supply this field through the client.

### Norwegian main unit

**Organization number and institutional confirmation** · [`BrregClient::lookup()`](online-business.md#norway)

Read `number` and `deletedOn`. A deleted record differs from a record withdrawn from public data.

### Norwegian VAT indicator

**Organization number and institutional confirmation** · [`BrregClient::lookup()`](online-business.md#norway)

`vatRegistered` can be true, false or null. A null value leaves the question open.

### Finnish Business ID and register status

**Business ID** · [`PrhClient::lookup()`](online-business.md#finland)

Read `businessId`, `businessStatus`, `tradeRegisterStatus` and `lastModified`. Each register has its own status.

### Finnish VAT periods

**Business ID** · [`PrhClient::lookup()`](online-business.md#finland)

Inspect the `role`, `start` and `end` of each entry in `vatEntries`. An open period alone cannot establish a current obligation.

### Czech legal form and dates

**IČO and institutional confirmation** · [`AresClient::lookup()`](online-additional.md#czech-ares)

Read `legalForm`, `updated`, `formed` and `ended`. Some dates may be absent.

### Czech tax identifier

**IČO and institutional confirmation** · [`AresClient::lookup()`](online-additional.md#czech-ares)

Read `reportedDic` for an exact national DIČ. A group tax identifier cannot substitute for it.

### UK company status

**Company number in a supported series** · [`CompaniesHouseClient::status()`](online-registers.md#companies-house-uri)

Pass a `Stdnum\GB\CompanyNumber` to Companies House. On `Found`, read the reported `status`, which can be null. A readable HTTP 404 yields `Unknown`.

### Irish company status

**Unpadded company number** · [`CroClient::status()`](online-registers.md#irish-companies-registration-office)

Read `status` from the CRO snapshot. Check `issues` and distinguish reported dates from the retrieval date.

## French legal units and establishments

Each call requires `institutional: true` after independent confirmation of the organization. The directory restricts some records and locations even when an identifier is valid.

### French legal unit

**SIREN** · [`RechercheClient::entity()`](online-business.md#france)

Read `active` and `unitUpdatedAt` for the legal unit. An establishment can have a different status.

### French establishment

**SIRET** · [`RechercheClient::establishment()`](online-business.md#france)

Read `establishment` and `establishmentActive`. Two matching rows give `Ambiguous`. If one matching row disagrees with the headquarters about the state of the same SIRET, its status is null and the record is partial.

### French headquarters

**SIREN** · [`RechercheClient::entity()`](online-business.md#france)

Read the reported headquarters SIRET from `headquarters`. This lookup does not enumerate all sites.

### Parent unit of a French establishment

**SIRET** · [`RechercheClient::establishment()`](online-business.md#france)

Read `siren` from the matching legal unit. The site can be closed.

### Reference SIREN for a duplicate assignment

**SIREN** · [`RechercheClient::entity()`](online-business.md#france)

Read `retainedSiren` when INSEE supplies a distinct reference. The client never follows the link.

### Published French VAT numbers

**SIREN** · [`RechercheClient::vatNumbers()`](online-business.md#france)

Only this method requests `vatNumbers`. Check `partial` for unusable entries. An empty list cannot establish non-registration.

## Postal codes and communes

A postal code cannot establish occupancy or delivery. Keep institutional addresses out of logs.

### French communes for a postal code

**French postal code** · [`GeoFranceClient::communes()`](online-additional.md#french-postal-codes-and-communes)

Each matching entry in `communes` carries an INSEE `code` and an optional `name`. One postal code can serve several communes.

### French headquarters postal code

**SIRET and institutional confirmation** · [`RechercheClient::establishment()`](online-business.md#france)

Read `headquartersPostalCode` only for a publicly disclosed headquarters with matching address data.

### Norwegian business postal code

**Organization number and institutional confirmation** · [`BrregClient::lookup()`](online-business.md#norway)

Read `businessPostalCode` for a domestic business address. Preserve leading zeros.

### Finnish street and mailing postal codes

**Business ID** · [`PrhClient::lookup()`](online-business.md#finland)

Read `streetPostalCode` and `mailingPostalCode` independently. More than two reported addresses leave both codes null and set `partial`.

### Czech seat postal code

**IČO and institutional confirmation** · [`AresClient::lookup()`](online-additional.md#czech-ares)

Read `seatPostalCode` from a standardized Czech seat address when disclosure is permitted.

## Research organizations

Use the relationship direction reported by the source. Never infer that a list is complete from a single page.

### ROR record status

**ROR ID** · [`RorClient::lookup()`](online-scholarly.md#ror-v2)

Read `status` and `lastModified`. An inactive or withdrawn organization record can remain available.

### Institutional ISNIs

**ROR ID** · [`RorClient::lookup()`](online-scholarly.md#ror-v2)

Read `isnis` for distinct identifiers reported by the organization registry. A preferred key can be absent.

### ROR candidates for an institutional ISNI

**ISNI and institutional confirmation** · [`RorClient::byIsni()`](online-scholarly.md#ror-v2)

Inspect `matches` for exact links and `nextPage` for more candidates. Never submit the ISNI of a person.

### Related research organizations

**ROR ID** · [`RorClient::lookup()`](online-scholarly.md#ror-v2)

Each link in `relationships` has a `role` and a `target`. A successor link alone cannot establish legal succession.

## Publications and identifiers

For a page of works, check `partial` and `nextCursor` before drawing conclusions. A DOI can identify a chapter, an article, a dataset or another resource. A link cannot establish access rights.

### DOI registration agency

**DOI** · Crossref · [`CrossrefClient::agency()`](online-scholarly.md#crossref) · DOI Foundation · [`DoiFoundationClient::agency()`](online-scholarly.md#doi-foundation)

Crossref supplies an agency `id`. The DOI Foundation supplies its own `name`. Preserve the source with each answer.

### DOI metadata

**DOI** · Crossref · [`CrossrefClient::work()`](online-scholarly.md#crossref) · DataCite · [`DataCiteClient::lookup()`](online-scholarly.md#datacite)

Choose the provider and pass a `Stdnum\Global\Doi`. On `Found`, read `doi` and `type` on the Crossref work or `doi`, `resourceTypeGeneral` and `updated` on the DataCite Findable record. The type and timestamp fields can be null. A miss at one provider gives no global verdict and triggers no fallback.

### Serials linked to a DOI

**DOI** · Crossref · [`CrossrefClient::work()`](online-scholarly.md#crossref) · DataCite · [`DataCiteClient::lookup()`](online-scholarly.md#datacite)

Crossref reports `serials` with an ISSN and possible `medium`. In DataCite, inspect `containers` for ISSN targets and their roles.

### Ten-digit ISBNs linked to a DOI

**DOI** · Crossref · [`CrossrefClient::work()`](online-scholarly.md#crossref) · DataCite · [`DataCiteClient::lookup()`](online-scholarly.md#datacite)

Read `Isbn10` entries in Crossref’s `isbns` or targets in DataCite’s `containers`. Each link retains the original identifier length.

### Thirteen-digit ISBNs linked to a DOI

**DOI** · Crossref · [`CrossrefClient::work()`](online-scholarly.md#crossref) · DataCite · [`DataCiteClient::lookup()`](online-scholarly.md#datacite)

Read `Isbn13` entries in Crossref’s `isbns` or targets in DataCite’s `containers`. A chapter can carry the ISBN of its book.

### Works linked to an ISSN

**ISSN** · [`CrossrefClient::works()`](online-scholarly.md#crossref)

Inspect the DOI of each item in `works`. Pass `nextCursor` explicitly to continue with the same ISSN.

### Works linked to a ten-digit ISBN

**ISBN-10** · [`CrossrefClient::worksByIsbn()`](online-scholarly.md#crossref)

Inspect `works` for exact ISBN-10 matches. A single page can omit further matches.

### Works linked to a thirteen-digit ISBN

**ISBN-13** · [`CrossrefClient::worksByIsbn()`](online-scholarly.md#crossref)

Inspect `works` for exact ISBN-13 matches. The client never tries a converted ISBN.

### Journal identifiers

**ISSN** · [`CrossrefClient::journal()`](online-scholarly.md#crossref)

Read the echoed `issn` and the linked `serials`. The medium can be absent.

### DOI version links

**DOI** · [`DataCiteClient::lookup()`](online-scholarly.md#datacite)

Read each `role` and `target` in `versions`. A link to an earlier version does not imply a reverse link. A null `otherDoiRelations` means the count is unknown.

### Publisher ROR ID

**DOI** · [`DataCiteClient::lookup()`](online-scholarly.md#datacite)

Read `publisherRor` from structured publisher metadata only. An author affiliation cannot substitute for the publisher.

# Exact institutional checks

**Unreleased.** These clients are available in the source tree only.

Run the synthetic examples below with `$transport` from the [offline setup](online-verification.md#run-the-examples-offline). Confirm organizational scope independently before a real request. Each client returns the named source, a UTC observation time and either a lookup outcome or a verification verdict. No general search or contact details are available.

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

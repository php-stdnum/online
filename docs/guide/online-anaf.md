# Check Romanian VAT status by CUI with ANAF

[ANAF's synchronous services](https://static.anaf.ro/static/10/Anaf/Informatii_R/Servicii_web/servicii_sincron.html) include a [v9 POST contract](https://static.anaf.ro/static/10/Anaf/Informatii_R/Servicii_web/doc_WS_V9.txt) for fiscal registers. Use [a dated lookup](#look-up-one-organization) to check whether ANAF reports a Romanian organization as registered for VAT (*plătitor de TVA*) on a given date.

If a form labels the field CIF, first establish that it holds the organization’s [Romanian CUI](https://github.com/php-stdnum/php-stdnum/blob/main/docs/reference/ro.md#ro-cif-vat-provenance). Its digits alone cannot distinguish an organization from a sole trader or establish VAT registration. Never submit CNPs or identifiers of individuals.

[Conditions](#conditions-of-use) · [Shared budget](#share-one-budget) · [Unknown waits](#when-the-wait-is-unknown) · [Recovery](#recover-after-an-interruption) · [Single lookup](#look-up-one-organization) · [Batches](#schedule-batches)

## Conditions of use

This package contains client code. It holds no ANAF data and relays no requests. Each call goes from your application straight to ANAF, so the operator of that application is the user of the service and decides how to use the answers.

| Document | What it says | What it means here |
| --- | --- | --- |
| [Web services page](https://www.anaf.ro/portal/servicii-online/servicii-pentru-terti/servicii-web-api) | The services allow “integrarea cu aplicații și extragerea automată de date electronice” (integration with applications and automatic extraction of electronic data, our translation). It links v9. | Calls from application code are the published purpose. |
| [v9 contract](https://static.anaf.ro/static/10/Anaf/Informatii_R/Servicii_web/doc_WS_V9.txt) | At most 100 CUI values per request and one request per second per client. “Orice tentativa de suprasolicitare a serverului va fi pedepsita conform reglementarilor in vigoare.” | Attempts to overload the server are punished under the rules in force. The document refers to the law and names no amount. The gate below is mandatory. |
| [General portal terms](https://www.anaf.ro/portal/termeni-conditii-generale) | Information may be used “exclusiv în scop informativ și necomercial” (exclusively for informational and non-commercial purposes, our translation), with its source. Databases are listed among the protected content. Abusive use can be sanctioned under the law. | The terms name neither v9 nor web services. Whether they restrict commercial reuse of v9 answers is unresolved. |
| [General API terms](https://static.anaf.ro/static/10/Anaf/termeni_conditii_API.pdf) | No logos and no claims such as “aprobat MF sau ANAF” (approved by the Ministry of Finance or ANAF, our translation). Access can be suspended. | They cover Ministry of Finance and ANAF APIs in general and do not name v9. Follow them in your application too. |

ANAF has not reviewed or approved this client. The MIT license covers the code and grants no rights in ANAF data. Settle the unresolved point for your own use before you resell, publish or redistribute answers. [Attribution](../../NOTICE.md#online-data-sources)

## Share one budget

Treat all v9 users of the operational client as one budget across tenants, processes, workers, scheduled jobs and application requests. Consider a common budget across deployments sharing an egress address. ANAF does not define the client in terms of PHP objects or individual identifiers.

For one Unix host, provision one persistent file outside the web root on a local filesystem with reliable exclusive `flock`, `fsync` and a shared monotonic clock. Use an absolute, resolved path inside a private directory (mode 0700) owned by the application account. A symbolic link anywhere in the path is refused, so resolve the directory with `realpath()` first. Create it under the same account that runs the application. Use one persistent host directory shared by all containers on that host. A file in each container or each release directory creates independent budgets. Run this **once at installation**, with `$budgetFile` set by deployment configuration. Omit the optional second argument of `FileGate` in applications. It supplies a clock for tests.

```php
$created = \Stdnum\Online\Anaf\FileGate::initialize($budgetFile);
if (!$created) {
    throw new \RuntimeException('Cannot initialize a new ANAF budget.');
}
```

Initialization refuses existing files and dangling symbolic links. A failed initialization can leave an empty file. Investigate before retrying. Remove an empty file only if you know it was never used or have completed the recovery procedure below. Keep the directory and its parents under trusted control. These checks do not protect against a process swapping path components during a call. Never initialize on each request, rotate or delete the file, clone a live budget, or use distinct files for different jobs. The file contains a marker, or the time of the last completion and its cooldown with an integrity check. No identifiers are stored.

The gate takes a nonblocking exclusive lock and durably marks the send pending before dispatch. It keeps the lock during the request and starts a full second of cooldown after completion, including failure or timeout. This minimum applies even to a zero delay.

The longest usable `Retry-After` wins, including repeated fields and comma-separated values. For example, `3, 10` requires ten seconds. The client also honors an explicit unit such as `3 seconds` as a precaution. An unrecognized value cannot cancel a valid one. If all values are unreadable or the header is absent, `retryAfterSeconds` is null and the gate enforces its one-second minimum. A null delay never authorizes a retry. Pause scheduled requests if the provider signals throttling without a usable delay.

A delay in seconds needs no time conversion. An HTTP date requires accurate UTC at receipt. A fast clock can shorten that delay, and a slow one can extend it. After conversion, the gate measures the saved duration with the monotonic clock. Later corrections to UTC and worker restarts do not change it.

A busy lock returns `LocalThrottle` with a one-second recheck hint. A known wait returns a rounded-up delay. Neither guarantees admission on the next attempt.

### When the wait is unknown

The gate can only respect a wait that reaches the library. If the connection breaks, your HTTP client decides what is left of the reply. We tested the [documented configurations](online-verification.md#configure-an-application-transport) against a local server that answers 429 with a `Retry-After`.

| The connection breaks | Symfony HttpClient 7.4 and 8.2 | Guzzle 7.19 and 8.8 |
| --- | --- | --- |
| In the body | `Throttled` with the wait | `TransportError`, status and wait are lost |
| Before the headers are complete | Usually `TransportError` without a status | `TransportError` without a status |

Guzzle throws an exception in both cases. PSR-18 defines no way to ask it for the headers that had already arrived. It also does not say whether the request left your server. A refused connection can look the same as a reply that never came.

After such a call the gate enforces its one second and then admits the next request. That respects the published rate limit, but ANAF may have asked for more. Pause all scheduled calls after a `TransportError` with a null `httpStatus`, and after `Throttled` with a null `retryAfterSeconds`.

If your application must stay closed in these two cases, wrap the gate. On any other status an unreadable `Retry-After` looks like a missing one, so the next call is still admitted after one second. Use the wrapper in every process that shares the budget.

```php
<?php

namespace App\Registry;

use Closure;
use RuntimeException;
use SensitiveParameter;
use Stdnum\Online\Anaf\Gate;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;

/** Keeps the budget closed when ANAF may have asked for a wait that never arrived. */
final readonly class StrictGate implements Gate
{
    public function __construct(private Gate $gate)
    {
    }

    public function dispatch(#[SensitiveParameter] Closure $send): Result|int|null
    {
        return $this->gate->dispatch(static function () use ($send): Result {
            $result = $send();
            $noReply = $result->outcome === Outcome::TransportError && $result->httpStatus === null;
            $noDelay = $result->outcome === Outcome::Throttled && $result->retryAfterSeconds === null;
            if ($noReply || $noDelay) {
                // The gate keeps its pending marker when the callback throws.
                throw new RuntimeException('The wait is unknown.');
            }

            return $result;
        });
    }
}
```

With `new StrictGate(new FileGate($budgetFile))` that call returns `GateFailure`, even if it failed before anything was sent. No later call sends a request, in any process or after a restart, until someone completes the [recovery steps](#recover-after-an-interruption).

No gate can see a request that the HTTP client, a proxy or cURL repeats on its own. It counts admissions, not requests on the wire.

### Stop workers safely

Before a deployment or reload, stop admitting jobs and let active calls finish. Give each HTTP request a finite total timeout. Allow extra time to process the response and save the cooldown.

- For PHP-FPM, allow that whole interval in `process_control_timeout`. If you set `request_terminate_timeout`, allow enough time for the rest of the application request too. A reload during a send can otherwise leave the budget pending.
- For CLI workers, let a `SIGTERM` handler request shutdown after the current job. Give the supervisor or container enough time before it sends `SIGKILL`.
- For queue workers, queue the check again with the reported delay after `LocalThrottle` and stop the queue after `GateFailure`. Turn off automatic retries for jobs that may have sent a request. In Laravel `release()` uses up an attempt, so a job with a single try must dispatch a new delayed job instead. Make sure that the queue does not hand out a running job again (`retry_after` in Laravel, the visibility timeout in other queues).
- In a web request, do not wait for the gate. Show the last answer with its date and let a job ask again.
- Avoid forking during dispatch. `FileGate` requests close-on-exec where supported. A fork without an exec can still inherit the lock. Other workers receive `LocalThrottle` until the lock is released. Never replace a locked file.

### Coordinate multiple hosts

Different hosts or clock domains need an application implementation of `Gate::dispatch()` with shared, atomic coordination. **Commit the exclusive reservation durably before invoking the callback.** A database transaction held open for the entire call could roll back on a crash and erase the reservation after the request has left.

Invoke the callback synchronously at most once. Keep the reservation exclusive through completion, then persist the longer of one second and the provider delay before returning the original result. A busy gate returns a positive wait in seconds without invoking the callback. A coordination failure returns null. Leave the reservation pending for operator recovery if the callback throws or the final write fails.

Never retry a transaction that sends a request. Do not retain, defer or suspend the callback. A per-process cache or a lock that can expire mid-send is insufficient. Coordinate all applications and direct calls under the same budget.

## Recover after an interruption

| Event | What the gate does | What you do |
| --- | --- | --- |
| The host restarts between requests | The monotonic clock starts again from zero. The gate cannot tell how long the host was down, so a clock reset can start the full wait again. Repeated resets can extend it further. With no `Retry-After` that is one second. | Nothing. |
| A worker or the host stops during a request, or the observation clock fails at receipt | The file keeps its pending marker. A failed observation clock raises a sanitized `RuntimeException` even if the failure is transient. With a working clock, later attempts return `GateFailure` even after a restart. | Follow the steps below. |
| The [strict gate](#when-the-wait-is-unknown) meets an unknown wait | The file keeps its pending marker. No later call sends a request. | Follow the steps below. |
| The gate cannot save the cooldown after a response | `GateFailure` carries the original `observedAt`, `httpStatus` and any usable `retryAfterSeconds`. It withholds the record. | Stop all callers. Keep the status and delay for recovery. Never resend automatically. |
| The file is missing, corrupt or unsafe | `GateFailure`. | Find the cause, then follow the steps below. |
| The provider reports an exceptionally long wait | Later calls return `LocalThrottle`. Values beyond the integer range saturate at `PHP_INT_MAX`, effectively closing the budget. | Stop scheduling calls. Keep the budget closed unless the provider confirms a correction. Apply that correction in step 3 below before recovering the file. |

`GateFailure` alone cannot distinguish a pending request from an unsafe file or a coordinator fault. A pending marker never clears itself, because ANAF may have received the request. If storage fails, even restoring the pending marker can fail. Treat a completion error as a reason to stop all callers, regardless of the visible file contents. To recover a local file safely, take these steps.

1. Stop every process and scheduled job using this budget. Confirm no request remains in flight.
2. Check the configured path, file ownership and permissions. Inspect the file without changing it. A literal `pending` marks an unresolved send. Treat missing or corrupt state as uncertain too.
3. Check your application's records for the last possible completion and any longer delay. Wait at least a full second from that completion and respect the entire provider delay. If you cannot establish that the wait has elapsed, keep the budget closed.
4. Only when recovery is safe, remove the unusable file, call `FileGate::initialize()` once and restart the workers.

Do not automate these steps or repeat an uncertain request automatically. With a shared coordinator, stop callers on every host and follow the coordinator's recovery procedure under the same conditions.

### If nobody recorded the wait

A worker can die, or a connection can break, just after ANAF asked for a longer wait. Neither the file nor the library can bring that number back. The v9 contract describes no such wait and no upper limit for one. The longest wait in your own records is no limit either, because the next one can be longer. No waiting time is therefore certain to be long enough.

Keep the budget closed while you look for evidence. A log of `json_encode($result)` for each call helps. It holds the outcome, HTTP status, delay and time, and no identifiers. If the wait stays unknown, reopening the budget is a decision for the person who answers for your use of ANAF. Write down the reason. Then send a single request from one worker, and restart the schedule only after a usable reply. Stop the schedule again if ANAF answers 429 or 403.

## Look up one organization

`Stdnum\Online\Anaf\AnafClient` declares `public function lookup(#[SensitiveParameter] Vat $cui, #[SensitiveParameter] string $date, #[SensitiveParameter] bool $institutional): Result`. **All three arguments are required.**

* Pass the CUI as a validated `Stdnum\RO\Vat` object. A raw string raises `TypeError`.
* Pass a real calendar date as `YYYY-MM-DD`.
* Pass `institutional: true` only after independently confirming that the subject is an eligible organization. A boolean `false` or an invalid date gives `OutOfScope` without sending a request.

Use the same [gate](#share-one-budget) for single and batch calls across all workers. Allow at most one request per second per operational client and respect any longer delay.

Use the [transport setup](online-verification.md#configure-an-explicit-client) with PSR-17 request and stream factories. Without a stream factory an eligible lookup or batch reports the outcome `ConfigurationError` before taking a slot. An unexpected factory failure during dispatch can still consume a slot. Use a dedicated cURL client with retries and redirects disabled. Ask cURL to open a fresh connection (`CURLOPT_FRESH_CONNECT`) and close it after the transfer (`CURLOPT_FORBID_REUSE`). A stale connection can cause cURL to resend even a POST within a single admission. These settings address connection reuse. Check the entire HTTP stack for other sources of retries.

The return type is `Stdnum\Online\Result`. Only `Outcome::Found` gives you a `Stdnum\Online\Anaf\Record` in `$result->value`. Check its `vat` field for the VAT registration status on the requested date. In the [offline example](online-examples.php), ANAF’s simulated reply contains a record with `vat` set to `false`.

Use the [offline `$transport`](online-verification.md#run-the-examples-offline) for this synthetic CUI. Set `$budgetFile` to a separate test budget file initialized as above. The default simulated HTTP 503 leaves the lookup inconclusive.

```php
use Stdnum\Online\Anaf\AnafClient;
use Stdnum\Online\Anaf\FileGate;
use Stdnum\Online\Outcome;
use Stdnum\RO\Vat;

// Synthetic organization, fake HTTP only.
$anaf = new AnafClient($transport, new FileGate($budgetFile));
$result = $anaf->lookup(new Vat('19'), '2024-02-29', institutional: true);
$status = match ($result->outcome) {
    Outcome::Found => match ($result->value?->vat) {
        true => 'ANAF reports VAT registration',
        false => 'ANAF reports no VAT registration',
        null => 'VAT indicator unavailable',
    },
    Outcome::NotFound => 'No record for this CUI on this date',
    default => 'Lookup inconclusive',
};
```

For other [outcomes](results-and-records.md#outcomes), keep VAT status open. For example, `LocalThrottle` means the gate blocked a call. Stop all callers on [`GateFailure`](#recover-after-an-interruption). After a `TransportError`, check for [unknown waits](#when-the-wait-is-unknown) before scheduling another call.

All four indicators are nullable booleans. They describe national VAT registration under article 316 (`vat`), VAT on collection (`cashAccounting`), fiscal inactivity (`inactive`) and presence in the RO e-Factura register (`eInvoice`) on the requested day. Each `false` is an explicit negative and each `null` means the indicator was missing or unusable. An e-Factura listing does not decide a legal obligation. [VIES](vies.md#check-a-registration) checks cross-border registration separately.

Review `issues` for invalid fields and missing date echoes. It uses ANAF field names (`data`, `scpTVA`, `statusTvaIncasare`, `statusInactivi`, `statusRO_e_Factura`, `nrRegCom` and `cod_CAEN`). A mismatched date invalidates that entry. A single record retains an `unexpectedEntries` warning when the response contains additional rows.

`tradeRegister` holds a locally valid organization `RO\Onrc` if supplied. `reportedCaen` keeps reported digits, including leading zeros in strings. Neither field establishes a dated history, an activity list or a CAEN revision. Both were empty for the two public institutions in the observed batch. An absent number or malformed activity code leaves the fiscal flags available.

The client checks the first letter of the trade register number, ignoring leading whitespace and ASCII case. A second ASCII letter immediately after the first invalidates the prefix.

| Reported number | Effect on an otherwise usable record |
| --- | --- |
| J (company) or C (cooperative) | The fiscal flags remain available. A malformed number leaves `tradeRegister` null and adds `nrRegCom` to `issues`. |
| Missing, null or text with no ASCII word characters | `tradeRegister` is null. Punctuation and some non-ASCII text can pass as empty. |
| Any other prefix, including F (sole trader, individual undertaking or family undertaking), or digits without a letter | `OutOfScope` |
| A non-null value of the wrong type | `OutOfScope` |

The v9 schema includes `forma_juridica` and `forma_organizare`. The reviewed extracts provide neither an authoritative value list nor a reliable rule for classifying legal status. A professional practice may lack a trade register number too. Confirm the organization independently before sending any key, including every entry of a batch.

### Read a miss

| Reply | Outcome |
| --- | --- |
| The submitted CUI is in `notFound` and nothing else is in the reply | `NotFound`. ANAF returned no entry for it on that date. |
| The CUI is in `notFound` next to other or unusable entries | `Malformed` for a single lookup. A batch keeps the miss and sets `partial`. |
| The CUI appears nowhere | `Unknown` |
| HTTP 404 without the documented reply | `Unavailable`. A proxy or a retired address can answer 404 too. |

One observed HTTP 404 carried an empty `found` list and a nonempty `notFound` list. The exact key could not be confirmed. ANAF does not document a status for this case. The client checks the lists and the submitted keys. `httpStatus` then stays 404 next to a `NotFound` outcome or a `Found` batch.

ANAF’s published example includes `cod` and `message`. The client checks both together and requires `200` and `SUCCESS`. Observed replies contained exactly `found` and `notFound`. In that shape the client requires an exact date echo on each found record. Extra envelope fields or only one status field make this shape unusable.

Observations through 23 December 2026 covered single institutions and a batch of two public institutions with a common date. A further single lookup returned a usable record on 24 December 2026. On 27 December 2026 the batch client matched both identifiers and dates in a two-entry production reply. Larger batches, mixed replies and other errors were tested with simulated data.

## Schedule batches

For 1–100 distinct CUIs, `AnafClient::batch()` requires a list of validated `Stdnum\RO\Vat` objects, a shared `YYYY-MM-DD` date and institutional confirmation for every entry. Only a `Found` result carries a `Stdnum\Online\Anaf\Batch` in `$batch->value`. Reuse the `$anaf` client above in a later job. For a local example, queue a simulated batch reply and wait for the gate to admit a new call.

```php
// Run in a later scheduled job using the same gate.
$companies = [new \Stdnum\RO\Vat('19'), new \Stdnum\RO\Vat('4916')];
$batch = $anaf->batch($companies, '2024-02-29', institutional: true);
$delay = $batch->retryAfterSeconds;
foreach ($batch->value?->items ?? [] as $item) {
    $observation = [$item->cui, $item->outcome, $item->record?->vat];
}
```

For a larger import, queue each group from `array_chunk($companies, 100)` separately. Schedule the next job only after the cooldown. The queue must also respect longer upstream delays. The library never sleeps, retries or splits a request. Empty lists, duplicates, non-list keys, more than 100 values, invalid dates and missing institutional confirmation fail locally. Each dispatch passes one JSON list to the injected client, including single checks. Middleware retries would bypass the gate. Reading is capped at 2 MiB. The [JSON limits](online-verification.md#response-integrity) also apply. Allow memory for the response, decoded data and application state. A worker that dies before committing the cooldown leaves the budget pending.

A `Found` batch means a usable envelope. Inspect `partial` and each entry in original input order. The client joins by canonical CUI, checks date echoes and marks duplicate answers `Ambiguous`, conflicting dates `Malformed` and omissions `Unknown`. Only explicit `notFound` membership yields `NotFound`. Unexpected keys make the batch partial. Attribute returned facts to ANAF with the query day and UTC observation time. No raw register, contact, address or account data is needed for display.

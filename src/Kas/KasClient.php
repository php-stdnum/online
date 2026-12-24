<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Kas;

use SensitiveParameter;
use stdClass;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;
use Stdnum\PL\Vat;

/** @see https://www.gov.pl/web/kas/api-wykazu-podatnikow-vat */
final readonly class KasClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'KAS • API WL2';

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /**
     * NotFound means this NIP was absent from the queried VAT list on this date.
     * An unregistered taxpayer listed under code N still has a record.
     *
     * @param bool $institutional Pass true only for a known organization. False returns OutOfScope without sending a request.
     * @return Result<Registration>
     */
    public function status(#[SensitiveParameter] Vat $nip, #[SensitiveParameter] string $date, #[SensitiveParameter] bool $institutional): Result
    {
        if (! $institutional || Fields::date($date) === null) {
            return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
        }

        return $this->transport->json(
            self::SOURCE,
            'https://wykazpodatnikowvat.mf.gov.pl/api2/status/nip/'.$nip->compact().'?date='.$date,
            static fn (#[SensitiveParameter] stdClass $root): Registration|Outcome => self::registration($root, $nip, $date),
            32768,
            // WL-195 and WL-196 report a database update that just finished or is still running.
            signal: static fn (int $status, #[SensitiveParameter] ?string $body): ?Outcome => $status === 400
                && in_array(Fields::object($body)->code ?? null, ['WL-195', 'WL-196'], true) ? Outcome::Unavailable : null,
        );
    }

    private static function registration(#[SensitiveParameter] stdClass $root, #[SensitiveParameter] Vat $nip, #[SensitiveParameter] string $date): Registration|Outcome
    {
        // A WL2 error and a successful lookup cannot describe the same request.
        if (isset($root->code)) {
            return Outcome::Malformed;
        }
        $subject = ($root->result ?? null) instanceof stdClass ? ($root->result->subject ?? null) : null;
        if (! $subject instanceof stdClass || ($subject->nip ?? null) !== $nip->compact()) {
            return Outcome::Malformed;
        }
        $code = $subject->statusCode ?? null;
        if (in_array($code, ['I', 'D', 'X'], true)) {
            return $code === 'X' ? Outcome::Unavailable : Outcome::ServiceError;
        }
        // The OpenAPI example echoes DD-MM-YYYY while the query uses ISO dates.
        $echo = $subject->requestedDate ?? null;
        if (! in_array($echo, [$date, implode('-', array_reverse(explode('-', $date)))], true)) {
            return Outcome::Malformed;
        }

        $label = $subject->statusVat ?? '';
        if ($code === 'B') {
            // WL2 specifies no label for absence. Decline a conflicting or unfamiliar label.
            return in_array($label, ['', 'Niezarejestrowany'], true) ? Outcome::NotFound : Outcome::Malformed;
        }

        $status = is_string($code) ? VatStatus::tryFrom($code) : null;
        $expected = match ($status) {
            VatStatus::Active => 'Czynny',
            VatStatus::Exempt => 'Zwolniony',
            VatStatus::Unregistered => 'Niezarejestrowany',
            null => null,
        };
        if ($status === null || ($label !== '' && $label !== $expected)) {
            return Outcome::Malformed;
        }

        return new Registration($nip, $date, $status);
    }
}

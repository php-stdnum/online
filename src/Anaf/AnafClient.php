<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Anaf;

use RuntimeException;
use SensitiveParameter;
use stdClass;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;
use Stdnum\RO\Onrc;
use Stdnum\RO\Vat;
use Throwable;

/** @see https://static.anaf.ro/static/10/Anaf/Informatii_R/Servicii_web/doc_WS_V9.txt */
final readonly class AnafClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'ANAF v9';
    private const URL = 'https://webservicesp.anaf.ro/api/PlatitorTvaRest/v9/tva';

    public function __construct(#[SensitiveParameter] private Transport $transport, #[SensitiveParameter] private Gate $gate)
    {
    }

    /**
     * @param bool $institutional Pass true only for a known organization. False returns OutOfScope without sending a request.
     * @return Result<Record>
     */
    public function lookup(#[SensitiveParameter] Vat $cui, #[SensitiveParameter] string $date, #[SensitiveParameter] bool $institutional): Result
    {
        $result = $this->batch([$cui], $date, $institutional);
        $entry = $result->value?->items[0];
        $outcome = $entry->outcome ?? $result->outcome;
        if ($outcome === Outcome::NotFound && $result->value?->partial) {
            // Other or unusable keys in the reply contradict a plain miss for this one.
            $outcome = Outcome::Malformed;
        }

        return new Result(
            self::SOURCE,
            $result->observedAt,
            $outcome,
            $entry?->record,
            $result->httpStatus,
            $result->retryAfterSeconds,
        );
    }

    /**
     * @param list<Vat> $cuis One to 100 distinct, known organizations.
     * @param bool $institutional Pass true only for known organizations. False returns OutOfScope without sending a request.
     * @return Result<Batch>
     * @throws RuntimeException If the observation clock fails.
     */
    public function batch(#[SensitiveParameter] array $cuis, #[SensitiveParameter] string $date, #[SensitiveParameter] bool $institutional): Result
    {
        if (! $institutional || Fields::date($date) === null || count($cuis) > 100 || ! $this->validList($cuis)) {
            return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
        }
        $indexed = [];
        $request = [];
        foreach ($cuis as $cui) {
            $number = (int) $cui->compact();
            if (isset($indexed[$number])) {
                return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
            }
            $indexed[$number] = $cui;
            $request[] = ['cui' => $number, 'data' => $date];
        }
        if (! $this->transport->supportsPost()) {
            return $this->transport->reject(self::SOURCE, Outcome::ConfigurationError);
        }
        $body = json_encode($request, JSON_THROW_ON_ERROR);
        $dispatch = fn () => $this->transport->json(
            self::SOURCE,
            self::URL,
            static fn (#[SensitiveParameter] stdClass $root): Batch|Outcome => self::correlate($root, $indexed, $date),
            2_097_152,
            body: $body,
            signal: static fn (int $status, #[SensitiveParameter] ?string $reply): Batch|Outcome|null => $status === 404 ? self::emptyReply($reply, $indexed, $date) : null,
        );

        // Consume the permission before I/O, even on failure. A coordinator
        // cannot replay a callback later or substitute a different observation.
        // Clearing both references also releases the subjects if the gate keeps the callback.
        $sent = null;
        try {
            $result = $this->gate->dispatch(function () use (&$dispatch, &$sent): Result {
                $send = $dispatch;
                $dispatch = null;
                if ($send === null) {
                    return $this->transport->reject(self::SOURCE, Outcome::GateFailure);
                }

                return $sent = $send();
            });
            if ($result instanceof Result && $result === $sent) {
                return $result;
            }
            if ($dispatch !== null && is_int($result)) {
                return $this->denied($result);
            }
        } catch (Throwable) {
            // Discard coordinator exceptions including their previous exceptions.
        } finally {
            $undated = $dispatch === null && $sent === null;
            $observed = $sent;
            $dispatch = $sent = null;
        }

        // The permission was consumed but the transport could not timestamp
        // the observation. Do not call the same clock to date a gate failure.
        if ($undated) {
            throw new RuntimeException('Online observation clock failed.');
        }

        // The gate could not confirm completion. Withhold the record but keep
        // the HTTP evidence the operator needs to respect the provider delay.
        if ($observed !== null) {
            return new Result(
                self::SOURCE,
                $observed->observedAt,
                Outcome::GateFailure,
                httpStatus: $observed->httpStatus,
                retryAfterSeconds: $observed->retryAfterSeconds,
            );
        }

        return $this->transport->reject(self::SOURCE, Outcome::GateFailure);
    }

    /** @return Result<never> */
    private function denied(int $seconds): Result
    {
        return $seconds > 0
            ? $this->transport->reject(self::SOURCE, Outcome::LocalThrottle, $seconds)
            : $this->transport->reject(self::SOURCE, Outcome::GateFailure);
    }

    /**
     * @param array<mixed> $values
     * @phpstan-assert-if-true non-empty-list<Vat> $values
     */
    private function validList(#[SensitiveParameter] array $values): bool
    {
        if ($values === [] || ! array_is_list($values)) {
            return false;
        }
        foreach ($values as $value) {
            if (! $value instanceof Vat) {
                return false;
            }
        }
        return true;
    }

    /**
     * The service sends 404 with its documented reply when it finds none of the
     * keys. The same status without that reply says nothing about them.
     *
     * @param non-empty-array<int, Vat> $expected
     */
    private static function emptyReply(#[SensitiveParameter] ?string $body, #[SensitiveParameter] array $expected, #[SensitiveParameter] string $date): Batch|Outcome|null
    {
        $root = Fields::object($body);

        return $root !== null && ($root->found ?? null) === [] && is_array($root->notFound ?? null) && $root->notFound !== []
            ? self::correlate($root, $expected, $date) : null;
    }

    /** @param non-empty-array<int, Vat> $expected */
    private static function correlate(
        #[SensitiveParameter] stdClass $root,
        #[SensitiveParameter] array $expected,
        #[SensitiveParameter] string $date,
    ): Batch|Outcome {
        // v9 also serves a bare found/notFound pair. Never interpret a
        // partial status envelope or an error payload as that compact shape.
        $compact = ! property_exists($root, 'cod') && ! property_exists($root, 'message');
        if ($compact) {
            if (count(get_object_vars($root)) !== 2) {
                return Outcome::Malformed;
            }
        } elseif (! is_int($root->cod ?? null) || ! is_string($root->message ?? null)) {
            return Outcome::Malformed;
        } elseif ($root->cod !== 200 || $root->message !== 'SUCCESS') {
            return Outcome::ServiceError;
        }
        if (! is_array($root->found ?? null) || ! is_array($root->notFound ?? null)) {
            return Outcome::Malformed;
        }

        return self::matchEntries($root->found, $root->notFound, $expected, $date, $compact);
    }

    /**
     * @param array<mixed> $found
     * @param array<mixed> $notFound
     * @param non-empty-array<int, Vat> $expected
     */
    private static function matchEntries(
        #[SensitiveParameter] array $found,
        #[SensitiveParameter] array $notFound,
        #[SensitiveParameter] array $expected,
        #[SensitiveParameter] string $date,
        bool $compact,
    ): Batch {
        // A single lookup unwraps its entry, so surface a batch-level inconsistency there too.
        $extra = count($expected) === 1 && count($found) + count($notFound) > 1;
        $matches = [];
        $partial = false;
        foreach ($found as $row) {
            if (! $row instanceof stdClass || ! ($row->date_generale ?? null) instanceof stdClass) {
                $partial = true;
                continue;
            }
            $general = $row->date_generale;
            $key = self::key($general->cui ?? null);
            if ($key === null || ! isset($expected[$key])) {
                $partial = true;
                continue;
            }
            $id = $expected[$key];
            $matches[$key] = match (true) {
                isset($matches[$key]) => new Entry($id, Outcome::Ambiguous),
                ($compact || property_exists($general, 'data')) && ($general->data ?? null) !== $date => new Entry($id, Outcome::Malformed),
                ! self::organization($general->nrRegCom ?? null) => new Entry($id, Outcome::OutOfScope),
                default => new Entry($id, Outcome::Found, self::record($id, $date, $general, $row, $extra)),
            };
        }
        foreach ($notFound as $raw) {
            $key = self::key($raw);
            if ($key === null || ! isset($expected[$key])) {
                $partial = true;
                continue;
            }
            $matches[$key] = new Entry($expected[$key], isset($matches[$key]) ? Outcome::Ambiguous : Outcome::NotFound);
        }

        return self::orderedBatch($date, $expected, $matches, $partial);
    }

    /**
     * @param non-empty-array<int, Vat> $expected
     * @param array<int, Entry> $matches
     */
    private static function orderedBatch(
        #[SensitiveParameter] string $date,
        #[SensitiveParameter] array $expected,
        #[SensitiveParameter] array $matches,
        bool $partial,
    ): Batch {
        $items = [];
        foreach ($expected as $number => $id) {
            $entry = $matches[$number] ?? new Entry($id, Outcome::Unknown);
            $partial = $partial || ! in_array($entry->outcome, [Outcome::Found, Outcome::NotFound, Outcome::OutOfScope], true) || ($entry->record->issues ?? []) !== [];
            $items[] = $entry;
        }
        return new Batch($date, $items, $partial);
    }

    private static function key(#[SensitiveParameter] mixed $raw): ?int
    {
        return is_int($raw) || (is_string($raw) && preg_match('/^[1-9][0-9]{1,9}$/D', $raw)) ? (int) $raw : null;
    }

    /**
     * The class letter of a trade register number is J for companies, C for cooperatives and
     * F for sole traders, individual and family undertakings. Public institutions have no number.
     */
    private static function organization(#[SensitiveParameter] mixed $number): bool
    {
        return $number === null || (is_string($number) && preg_match('/^\W*$|^\s*[JC](?![A-Z])/i', $number) === 1);
    }

    private static function record(
        #[SensitiveParameter] Vat $id,
        #[SensitiveParameter] string $date,
        #[SensitiveParameter] stdClass $general,
        #[SensitiveParameter] stdClass $row,
        bool $extra,
    ): Record {
        $issues = isset($general->data) ? [] : ['data'];
        if ($extra) {
            $issues[] = 'unexpectedEntries';
        }
        $flags = [];
        foreach ([
            'scpTVA' => $row->inregistrare_scop_Tva ?? null,
            'statusTvaIncasare' => $row->inregistrare_RTVAI ?? null,
            'statusInactivi' => $row->stare_inactiv ?? null,
            'statusRO_e_Factura' => $general,
        ] as $field => $section) {
            $value = $section instanceof stdClass ? ($section->$field ?? null) : null;
            if (! is_bool($value)) {
                $issues[] = $field;
                $value = null;
            }
            $flags[$field] = $value;
        }
        $number = $general->nrRegCom ?? null;
        $registration = is_string($number) ? Onrc::tryParse($number) : null;
        if (is_string($number) && $registration === null && preg_match('/\w/', $number) === 1) {
            $issues[] = 'nrRegCom';
        }
        $code = $general->cod_CAEN ?? null;
        $caen = (is_string($code) || is_int($code)) && preg_match('/^[0-9]{1,4}$/D', (string) $code) ? (string) $code : null;
        if ($code !== null && $code !== '' && $caen === null) {
            $issues[] = 'cod_CAEN';
        }

        return new Record(
            cui: $id,
            date: $date,
            vat: $flags['scpTVA'],
            cashAccounting: $flags['statusTvaIncasare'],
            inactive: $flags['statusInactivi'],
            eInvoice: $flags['statusRO_e_Factura'],
            tradeRegister: $registration,
            reportedCaen: $caen,
            issues: $issues,
        );
    }
}

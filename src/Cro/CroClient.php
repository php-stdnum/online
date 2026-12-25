<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Cro;

use SensitiveParameter;
use stdClass;
use Stdnum\IE\CroCompanyNumber;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\Json;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;

/** One company in the Irish CRO Company Records daily snapshot. */
final readonly class CroClient
{
    use RedactsDebugInfo;

    public const ATTRIBUTION = 'Companies Registration Office, Company Records (https://opendata.cro.ie/dataset/companies). '
        .'Contains Irish Public Sector Data licensed under a Creative Commons Attribution 4.0 International (CC BY 4.0) licence '
        .'(https://creativecommons.org/licenses/by/4.0/). Selected fields, trimmed status and calendar dates.';

    private const SOURCE = 'Companies Registration Office, Ireland — Company Records (CC BY 4.0)';

    private string $resourceId;

    /** When CRO rotates the resource, supply its verified replacement UUID from the dataset page. */
    public function __construct(
        #[SensitiveParameter] private Transport $transport,
        #[SensitiveParameter] string $resourceId = '3fef41bc-b8f4-4b10-8434-ce51c29b1bba',
    ) {
        $this->resourceId = strtolower($resourceId);
    }

    /** @return Result<CompanyStatus> */
    public function status(#[SensitiveParameter] CroCompanyNumber $company): Result
    {
        // The datastore's numeric filter cannot preserve a leading-zero spelling.
        $number = (int) $company->compact();
        if ((string) $number !== $company->compact()) {
            return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
        }
        if (! preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $this->resourceId)) {
            return $this->transport->reject(self::SOURCE, Outcome::ConfigurationError);
        }

        $query = http_build_query([
            'resource_id' => $this->resourceId,
            'filters' => json_encode(['company_num' => $number], JSON_THROW_ON_ERROR),
            'fields' => 'company_num,company_status,company_status_date,comp_dissolved_date',
            'limit' => 2,
        ], '', '&', PHP_QUERY_RFC3986);

        return $this->transport->json(
            self::SOURCE,
            'https://opendata.cro.ie/api/3/action/datastore_search?'.$query,
            fn (#[SensitiveParameter] stdClass $root): CompanyStatus|Outcome => $this->parse($root, $company),
            65536,
        );
    }

    private function parse(#[SensitiveParameter] stdClass $root, #[SensitiveParameter] CroCompanyNumber $company): CompanyStatus|Outcome
    {
        if (($root->success ?? null) === false) {
            return Outcome::ServiceError;
        }
        $result = $root->result ?? null;
        if (($root->success ?? null) !== true || ! $result instanceof stdClass
            || (property_exists($result, 'resource_id') && (! is_string($result->resource_id) || strtolower($result->resource_id) !== $this->resourceId))) {
            return Outcome::Malformed;
        }
        // The answer to another or a narrower query settles nothing here.
        if (property_exists($result, 'filters') && ! self::describes($result->filters, $company)) {
            return Outcome::Malformed;
        }
        $total = $result->total ?? null;
        $rows = $result->records ?? null;
        if (! is_int($total) || ! is_array($rows) || ! array_is_list($rows) || count($rows) !== min(2, $total)) {
            return Outcome::Malformed;
        }
        if ($total === 0) {
            return Outcome::NotFound;
        }
        foreach ($rows as $record) {
            if (! $record instanceof stdClass) {
                return Outcome::Malformed;
            }
            if (! self::names($record->company_num ?? null, $company)) {
                return Outcome::Malformed;
            }
            if ($total === 1) {
                return $this->project($record, $company);
            }
        }

        return Outcome::Ambiguous;
    }

    /** The echo can repeat the JSON text of the request or hold its single value in a list. */
    private static function describes(#[SensitiveParameter] mixed $filter, #[SensitiveParameter] CroCompanyNumber $company): bool
    {
        $filter = is_string($filter) ? Json::decode($filter) : $filter;
        if (! $filter instanceof stdClass || array_keys(get_object_vars($filter)) !== ['company_num']) {
            return false;
        }
        $number = $filter->company_num;

        return self::names(is_array($number) && count($number) === 1 ? $number[0] : $number, $company);
    }

    private static function names(#[SensitiveParameter] mixed $number, #[SensitiveParameter] CroCompanyNumber $company): bool
    {
        return $number === $company->compact() || $number === (int) $company->compact();
    }

    private function project(#[SensitiveParameter] stdClass $row, #[SensitiveParameter] CroCompanyNumber $company): CompanyStatus
    {
        $status = Fields::text($row->company_status ?? null);
        $statusDate = self::date($row->company_status_date ?? null);
        $dissolutionDate = self::date($row->comp_dissolved_date ?? null);
        $invalid = [];
        foreach (['company_status' => $status, 'company_status_date' => $statusDate, 'comp_dissolved_date' => $dissolutionDate] as $field => $parsed) {
            if (isset($row->$field) && $parsed === null) {
                $invalid[] = $field;
            }
        }

        return new CompanyStatus(
            company: $company,
            resourceId: $this->resourceId,
            status: $status,
            statusDate: $statusDate,
            dissolutionDate: $dissolutionDate,
            issues: $invalid,
        );
    }

    private static function date(#[SensitiveParameter] mixed $value): ?string
    {
        $timestamp = Fields::localTime($value);

        return $timestamp === null ? Fields::date($value) : substr($timestamp, 0, 10);
    }
}

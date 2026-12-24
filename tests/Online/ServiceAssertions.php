<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Tests\Online;

use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\VerificationResult;
use Stdnum\Online\VerificationVerdict;

final class ServiceAssertions
{
    public static function assertTransportFailure(Result|VerificationResult $result, FakeHttp $http): void
    {
        if ($result instanceof VerificationResult) {
            expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
                ->and($result->reason)->toBe(Outcome::TransportError);
        } else {
            expect($result->outcome)->toBe(Outcome::TransportError)
                ->and($result->value)->toBeNull();
        }
        expect($result->httpStatus)->toBeNull()
            ->and($http->requests)->toHaveCount(1)
            ->and(serialize($result))->not->toContain('PRIVATE');
    }

    /** Check the record itself. The outer result hides it independently. */
    public static function assertRedacted(object $record, string ...$fragments): void
    {
        ob_start();
        try {
            var_dump($record);
            $dump = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $printed = print_r($record, true);
        $serialized = serialize($record);
        foreach ($fragments as $fragment) {
            expect($serialized)->toContain($fragment)
                ->and($printed)->not->toContain($fragment)
                ->and($dump)->not->toContain($fragment);
        }
    }
}

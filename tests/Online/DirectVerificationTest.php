<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Stdnum\Online\Nppes\NppesClient;
use Stdnum\Online\VerificationResult;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\US\Npi;

it('makes a conclusive empty directory response a negative answer about listing', function () {
    $http = new FakeHttp(['result_count' => 0,'results' => []]);
    $result = (new NppesClient($http->transport()))->verifyOrganization(new Npi('1232131239'), true);
    expect(get_class($result))->toBe(VerificationResult::class)
        ->and(json_decode(json_encode($result, JSON_THROW_ON_ERROR), true)['verdict'])->toBe('negative');
});

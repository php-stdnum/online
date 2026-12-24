<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\SwissUid;

use Nyholm\Psr7\Response;
use Stdnum\CH\Uid;
use Stdnum\Tests\Online\FakeHttp;

require dirname(__DIR__, 2).'/vendor/autoload.php';

// Simulate the missing extension even when DOM is compiled into the binary.
function extension_loaded(string $name): bool
{
    return ! ($name === 'dom' && $GLOBALS['scenario'] === 'no DOM') && \extension_loaded($name);
}

[, $scenario, $method] = $argv;
$http = new FakeHttp(new Response(503));
$registry = new SwissUidClient($http->transport());
$uid = new Uid('CHE123456788');
$result = $method === 'verifyAssignment' ? $registry->verifyAssignment($uid, true) : $registry->verifyVat($uid->toVat(), true);
echo json_encode([count($http->requests), $result->reason->name], JSON_THROW_ON_ERROR), "\n";

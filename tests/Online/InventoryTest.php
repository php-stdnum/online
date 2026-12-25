<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Stdnum\Online\Result;
use Stdnum\Online\VerificationResult;

// The README, composer.json and the guides state these totals by hand.
it('keeps the operation catalog and the stated totals in step with the clients', function () {
    $root = dirname(__DIR__, 2).'/';
    $clients = glob($root.'src/*/*Client.php') ?: [];
    $methods = [];
    $confirmed = 0;
    foreach ($clients as $file) {
        $client = basename($file, '.php');
        $class = new ReflectionClass('Stdnum\\Online\\'.basename(dirname($file)).'\\'.$client);
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (in_array((string) $method->getReturnType(), [Result::class, VerificationResult::class], true)) {
                $methods[] = $client.'::'.$method->getName().'()';
                $confirmed += (int) in_array('institutional', array_column($method->getParameters(), 'name'), true);
            }
        }
    }

    $listed = [];
    $pairs = 0;
    $operations = array_slice(explode("\n### ", (string) file_get_contents($root.'docs/guide/operations.md')), 1);
    foreach ($operations as $operation) {
        preg_match_all('/\[`((\w+Client)::\w+\(\))`\]/', $operation, $links);
        array_push($listed, ...$links[1]);
        $pairs += count(array_unique($links[2]));
    }
    expect(array_values(array_diff($methods, $listed)))->toBe([])
        ->and(array_values(array_diff($listed, $methods)))->toBe([]);

    $totals = ['services' => count($clients), 'methods' => count($methods), 'operations' => count($operations), 'pairs' => $pairs];
    $stated = $wrong = [];
    foreach ([$root.'README.md', $root.'composer.json', ...glob($root.'docs/guide/*.md') ?: []] as $page) {
        $text = (string) file_get_contents($page);
        preg_match_all('/\b(\d+) (?:public |query |distinct |service and operation )?(services|methods|operations|pairs)\b/', $text, $found, PREG_SET_ORDER);
        foreach ($found as [$statement, $number, $subject]) {
            $stated[$subject] = true;
            if ((int) $number !== $totals[$subject]) {
                $wrong[] = basename($page).': '.$statement;
            }
        }
    }
    expect($wrong)->toBe([])
        ->and(array_diff_key($totals, $stated))->toBe([])
        ->and((string) file_get_contents($root.'docs/guide/online-verification.md'))->toContain($confirmed.' of the '.count($methods).' methods');
});

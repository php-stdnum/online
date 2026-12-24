<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

it('protects the institutional declaration even when the caller passes the wrong type', function () {
    $checked = [];
    foreach (glob(dirname(__DIR__, 2).'/src/*/*Client.php') as $file) {
        $class = 'Stdnum\\Online\\'.basename(dirname($file)).'\\'.basename($file, '.php');
        foreach ((new ReflectionClass($class))->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                if ($parameter->getName() === 'institutional') {
                    $checked[] = $method->getName();
                    expect($parameter->getAttributes(SensitiveParameter::class))->toHaveCount(1, $class.'::'.$method->getName());
                }
            }
        }
    }
    expect($checked)->not->toBeEmpty();
});

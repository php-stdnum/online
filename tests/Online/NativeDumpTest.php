<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Stdnum\Online\Result;
use Stdnum\Online\VerificationResult;

// Error pages, logs and debuggers print objects with var_dump() or print_r().
it('hides the state of every client, option and record from native dumps', function () {
    $open = $checked = [];
    $src = dirname(__DIR__, 2).'/src';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $file) {
        $name = 'Stdnum\\Online\\'.strtr(substr($file->getPathname(), strlen($src) + 1, -strlen('.php')), '/', '\\');
        // These two print operational details on purpose and have tests of their own.
        if (! class_exists($name) || in_array($name, [Result::class, VerificationResult::class], true)) {
            continue;
        }
        $class = new ReflectionClass($name);
        // An enum has no private state, and a class without properties has nothing to print.
        if ($class->isEnum() || $class->getProperties() === []) {
            continue;
        }
        $checked[] = $name;
        if (! $class->hasMethod('__debugInfo') || $class->newInstanceWithoutConstructor()->__debugInfo() !== []) {
            $open[] = $name;
        }
    }
    expect($open)->toBe([])->and(count($checked))->toBeGreaterThan(40);
});

<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

it('runs the registry examples against synthetic HTTP responses', function () {
    $checks = require dirname(__DIR__, 2).'/docs/guide/online-examples.php';
    expect($checks)->toHaveCount(50);
});

it('loads the copied example from its own Composer project', function () {
    $base = sys_get_temp_dir().'/example-'.bin2hex(random_bytes(12));
    $app = $base.'/apps/client';
    mkdir($app.'/vendor', 0700, true);
    mkdir($base.'/vendor', 0700);
    $script = $app.'/online-examples.php';
    try {
        copy(dirname(__DIR__, 2).'/docs/guide/online-examples.php', $script);
        foreach ([$base, $app] as $project) {
            file_put_contents($project.'/vendor/autoload.php', '<?php $loadedFrom = dirname(__DIR__);');
        }
        $loadedFrom = null;
        $lessons = require $script;
        expect($loadedFrom)->toBe(realpath($app))->and($lessons)->toHaveCount(50);
    } finally {
        unlink($script);
        foreach ([$app, $base] as $project) {
            unlink($project.'/vendor/autoload.php');
            rmdir($project.'/vendor');
        }
        rmdir($app);
        rmdir($base.'/apps');
        rmdir($base);
    }
});

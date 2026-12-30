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

// A reader pastes the fragments of a page one after another below the offline setup.
it('compiles the PHP code of a page in one file', function (string $page) {
    $code = static function (string $file): array {
        preg_match_all('/^```php\n(.*?)^```/ms', (string) file_get_contents(dirname(__DIR__, 2).'/'.$file), $blocks);

        return $blocks[1];
    };
    $complete = static fn (string $block): bool => str_starts_with($block, '<?php');
    $setup = current(array_filter($code('docs/guide/online-verification.md'), $complete));
    // Without an opening tag PHP would accept any text.
    expect($setup)->toBeString();
    $programs = array_filter($code($page), $complete);
    $programs[] = $setup.implode("\n", array_diff_key($code($page), $programs));
    $file = (string) tempnam(sys_get_temp_dir(), 'guide');
    $errors = [];
    foreach ($programs as $program) {
        file_put_contents($file, $program);
        $output = [];
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file).' 2>&1', $output, $status);
        $errors = $status === 0 ? $errors : [...$errors, ...$output];
    }
    unlink($file);
    expect($errors)->toBe([]);
})->with(function () {
    foreach (['README.md', ...glob(dirname(__DIR__, 2).'/docs/guide/*.md')] as $page) {
        // tests/Frameworks/check.php runs the provider, settings and examples as separate files.
        if (basename($page) !== 'frameworks.md') {
            yield basename($page) => $page === 'README.md' ? $page : 'docs/guide/'.basename($page);
        }
    }
});

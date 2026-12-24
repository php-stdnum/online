<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

// Run in the source checkout. Both ZIPs and the consumer project live outside it.
[$program, $gitArchive, $composerArchive, $directory, $core, $message] = $argv;
$expected = ['README.md', 'LICENSE', 'LICENSES/MIT.txt', 'LICENSES/CC-BY-4.0.txt', 'CHANGELOG.md', 'REUSE.toml', 'NOTICE.md', 'composer.json'];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('src', FilesystemIterator::SKIP_DOTS)) as $file) {
    $expected[] = $file->getPathname();
}
sort($expected);
foreach ([$gitArchive, $composerArchive] as $path) {
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('Cannot open distribution.');
    }
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (str_ends_with($name, '/')) {
            continue;
        }
        if (! in_array($name, $expected, true) || $zip->getFromIndex($i) !== file_get_contents($name)) {
            throw new RuntimeException('Unexpected file or content in '.$name);
        }
        $files[] = $name;
    }
    sort($files);
    if ($files !== $expected) {
        throw new RuntimeException('Incomplete or duplicate distribution entries.');
    }
    $zip->close();
}
$package = json_decode(file_get_contents('composer.json'), true, flags: JSON_THROW_ON_ERROR);
$package['version'] = 'dev-main';
$package['dist'] = ['type' => 'zip', 'url' => 'file://'.realpath($composerArchive), 'shasum' => sha1_file($composerArchive)];
$consumer = [
    'repositories' => [['type' => 'package', 'package' => $package]],
    'require' => ['php-stdnum/online' => 'dev-main', 'php-stdnum/php-stdnum' => $core, 'psr/http-message' => $message, 'nyholm/psr7' => '^1.8'],
];
if (! mkdir($directory, 0700) || ! file_put_contents($directory.'/composer.json', json_encode($consumer, JSON_THROW_ON_ERROR))) {
    throw new RuntimeException('Cannot create a fresh consumer.');
}
echo count($expected)." distribution files verified.\n";

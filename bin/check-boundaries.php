<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Stdnum\Tests\Architecture\Boundary;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Boundary.php';

$boundary = new Boundary();
$count = $errors = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/src', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $count++;
    foreach ($boundary->violations(file_get_contents($file->getPathname())) as $message) {
        fwrite(STDERR, $file->getFilename().' '.$message.PHP_EOL);
        $errors++;
    }
}
echo "Checked $count runtime files. Found $errors boundary violations.\n";
exit((int) ($count === 0 || $errors !== 0));

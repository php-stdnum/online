<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Stdnum\Tests\Architecture\Boundary;

require_once dirname(__DIR__).'/bin/Boundary.php';

it('rejects dependencies that are unavailable to a supported consumer', function (string $code) {
    $failures = (new Boundary())->violations('<?php namespace Stdnum\Online; '.$code);
    expect($failures)->not->toBeEmpty();
})->with([
    'support via alias' => 'use Stdnum\Support\InputBound as B; B::accepts("");',
    'internal via group' => 'use Stdnum\Internal\{Hidden as H}; new H();',
    'internal production symbol' => 'new \Stdnum\Registry\ManifestGenerator();',
    'undocumented registry method' => '\Stdnum\Registry\Registry::flush();',
    'vies' => 'new \Stdnum\Vies\Vies();',
    'verification' => 'function x(\Stdnum\Verification\ExistenceVerifiable $n) {}',
    'old cache data' => '$x = "Stdnum\\\\Verification\\\\ExistenceResult";',
    'fixture' => 'file_get_contents($root."/tests/fixtures/example.json");',
    'resources' => 'fopen($root."/resources/registry/manifest.generated.php", "r");',
    'build' => 'require $root."/bin/generate-inventory";',
    'core test' => 'use Stdnum\Tests\Reality\RealityHttp; new RealityHttp();',
    'core dev dependency' => 'new \Illuminate\Support\Collection();',
    'dev transport' => 'new \Nyholm\Psr7\Response();',
    'reflection' => 'use ReflectionClass as Inspect; new Inspect($name);',
    'bound closure' => '\Closure::bind(fn () => null, null, $class);',
    'dynamic type' => 'new $class();',
    'indirect symbol' => '$x = "Stdnum".chr(92)."Internal"; new $x();',
    'hidden property via closure' => '(function () { return $this->{$field}; })->bindTo($vat, $vat);',
    'dynamic call' => '$vat->{$method}();',
    'internal registry data' => '\Stdnum\Registry\Provenance::all();',
    'indirect relative file' => 'fopen(__DIR__ . "/../../core/data", "r");',
]);

it('accepts public registry calls and local aliases', function () {
    $code = <<<'CODE'
        <?php
        namespace Stdnum\Online;
        use Stdnum\EU\Vat as Subject;
        use Stdnum\Registry\Registry;
        function key(Subject $value) {
            return [Registry::resolve(Subject::class), $value->toNational()->compact()];
        }
        CODE;
    expect((new Boundary())->violations($code))->toBe([]);
});

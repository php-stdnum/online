<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use App\Providers\RegistryServiceProvider;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Psr\SimpleCache\CacheInterface;
use Stdnum\EU\InvalidVatException;
use Stdnum\EU\Vat;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\ViesClient;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

$root = dirname(__DIR__, 2);
$host = realpath($argv[1]);
if ($host === false || ! is_file($host.'/vendor/autoload.php')) {
    throw new RuntimeException('Pass the temporary Composer project directory.');
}
require $host.'/vendor/autoload.php';

if (ini_get('zend.assertions') !== '1' || ! ini_get('assert.exception')) {
    throw new RuntimeException('Enable PHP assertions and assertion exceptions.');
}
assert((new ReflectionClass(ViesClient::class))->getFileName() === $root.'/src/Vies/ViesClient.php');
assert((new ReflectionClass(Vat::class))->getFileName() === $host.'/vendor/php-stdnum/php-stdnum/src/EU/Vat.php');

$guide = file_get_contents($root.'/docs/guide/frameworks.md');
preg_match_all('/^```yaml\n(.*?)^```/ms', $guide, $yaml);
assert(count($yaml[1]) === 2);
[$services, $replacement] = $yaml[1];
file_put_contents($host.'/services.yaml', $services);
file_put_contents($host.'/uncached.yaml', "services:\n".$replacement);
$_ENV['VIES_CACHE_KEY'] = bin2hex(random_bytes(32));

foreach ([true, false] as $cached) {
    $container = new ContainerBuilder();
    $loader = new YamlFileLoader($container, new FileLocator($host));
    $loader->load('services.yaml');
    if (! $cached) {
        $container->removeDefinition('app.vies_cache');
        $loader->load('uncached.yaml');
    }
    // A separate PSR-16 alias remains available to autowiring in both modes.
    $container->register('cache.app', ArrayAdapter::class);
    $container->register('app.shared_cache', Psr16Cache::class)->addArgument(new Reference('cache.app'));
    $container->setAlias(CacheInterface::class, 'app.shared_cache');
    $container->getDefinition(ViesClient::class)->setAutowired(true)->setPublic(true);
    $http = new MockHttpClient(fn () => new MockResponse('{"countryCode":"DE","vatNumber":"135792460","valid":true}'));
    $container->set('app.registry_client', $http);
    $container->compile(true);

    $client = $container->get(ViesClient::class);
    $vat = Vat::parse('DE135792460');
    $first = $client->verify($vat);
    $second = $client->verify($vat);
    assert($first->verdict === VerificationVerdict::Positive && ! $first->fromCache);
    assert($second->verdict === VerificationVerdict::Positive && $second->fromCache === $cached);
    assert($http->getRequestsCount() === ($cached ? 1 : 2));
}
echo "Symfony resolved both VIES configurations with a PSR-16 alias.\n";

// The Laravel fragments belong in separate files with their own imports.
preg_match_all('/^```php\n(.*?)^```/ms', $guide, $php);
assert(count($php[1]) === 4);
[$provider, $settings, $partner, $example] = $php[1];
file_put_contents($host.'/RegistryServiceProvider.php', $provider);
file_put_contents($host.'/services.php', "<?php return [\n".$settings."];\n");
file_put_contents($host.'/PartnerCheck.php', "<?php\n".$partner);
file_put_contents($host.'/example.php', "<?php\n".$example);
require $host.'/RegistryServiceProvider.php';
require $host.'/PartnerCheck.php';

$app = new Application($host);
$app->instance('config', new Repository([
    'services' => require $host.'/services.php',
    'cache' => ['stores' => ['array' => ['driver' => 'array']]],
]));
$app->register(CacheServiceProvider::class);
$app->register(RegistryServiceProvider::class);
assert($app->isShared(Transport::class) && $app->isShared(ViesClient::class));
require $host.'/example.php';
assert(count($history) === 1 && $verdict === VerificationVerdict::Positive);
try {
    $check(Vat::parse('DE135792461'));
    throw new RuntimeException('Expected an invalid checksum.');
} catch (InvalidVatException) {
    assert(count($history) === 1);
}
echo "Laravel sent one simulated request and rejected invalid input locally.\n";

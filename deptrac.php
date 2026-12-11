<?php

declare(strict_types=1);

use Deptrac\Deptrac\Contract\Config\Collector\BoolConfig;
use Deptrac\Deptrac\Contract\Config\Collector\ClassLikeConfig;
use Deptrac\Deptrac\Contract\Config\Collector\PhpInteralConfig;
use Deptrac\Deptrac\Contract\Config\DeptracConfig;
use Deptrac\Deptrac\Contract\Config\Layer;
use Deptrac\Deptrac\Contract\Config\Ruleset;

return static function (DeptracConfig $config): void {
    // Only installed PSR interfaces are inward contracts, not other Psr\ classes or traits.
    $classMap = require __DIR__.'/vendor/composer/autoload_classmap.php';
    $psrInterfaces = [];
    foreach (array_keys($classMap) as $name) {
        if (str_starts_with($name, 'Psr\\') && interface_exists($name)) {
            $psrInterfaces[] = $name;
        }
    }
    if ($psrInterfaces === []) {
        throw new RuntimeException('PSR interfaces are missing; install the locked dependencies with optimized autoloading.');
    }

    $psrInterface = ClassLikeConfig::create('^(?:'.implode('|', $psrInterfaces).')$');
    // Deptrac's PHP class-like config escapes namespace separators for the regex.
    $namespace = static fn (string $prefix): ClassLikeConfig => ClassLikeConfig::create('^'.$prefix.'\\');
    $internal = PhpInteralConfig::create('.*');

    $config
        ->paths(__DIR__.'/app')
        ->layers(
            $domain = Layer::withName('Domain')->collectors($namespace('App\\Domain')),
            $application = Layer::withName('Application')->collectors($namespace('App\\Application')),
            $adapter = Layer::withName('Adapter')->collectors($namespace('App\\Adapter')),
            $composition = Layer::withName('Composition')->collectors($namespace('App\\Providers')),
            $common = Layer::withName('Fight Common')->collectors($namespace('Fight\\Common')),
            $accessDomain = Layer::withName('AccessControl Domain')->collectors($namespace('Fight\\AccessControl\\Domain')),
            $accessApplication = Layer::withName('AccessControl Application')->collectors($namespace('Fight\\AccessControl\\Application')),
            $accessAdapter = Layer::withName('AccessControl Adapter')->collectors($namespace('Fight\\AccessControl\\Adapter')),
            $psr = Layer::withName('PSR interfaces')->collectors($psrInterface),
            $framework = Layer::withName('Framework')->collectors($namespace('Illuminate')),
            $php = Layer::withName('PHP internals')->collectors($internal),
            $thirdParty = Layer::withName('Third party')->collectors(BoolConfig::create(
                [ClassLikeConfig::create('.*')],
                [$namespace('App'), $namespace('Fight\\Common'), $namespace('Fight\\AccessControl'), $namespace('Illuminate'), $psrInterface, $internal]
            ))
        )
        ->rulesets(
            Ruleset::forLayer($domain)->accesses($domain, $common, $accessDomain, $php),
            Ruleset::forLayer($application)->accesses($application, $domain, $common, $accessDomain, $accessApplication, $psr, $php),
            Ruleset::forLayer($adapter)->accesses($adapter, $application, $domain, $common, $accessDomain, $accessApplication, $accessAdapter, $psr, $framework, $php, $thirdParty),
            Ruleset::forLayer($composition)->accesses($composition, $adapter, $application, $domain, $common, $accessDomain, $accessApplication, $accessAdapter, $psr, $framework, $php, $thirdParty)
        );
};

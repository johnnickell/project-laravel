<?php

declare(strict_types=1);

try {
    $provider = getenv('FIGHT_PHP_TOOLING');
    if ($provider === false || getenv('FIGHT_TOOLING_PAIR') === false) {
        throw new RuntimeException('Run the build through the installed Fight tooling launcher');
    }
    require $provider.'/bootstrap.php';
    require __DIR__.'/native-runtime-policy.php';
    require __DIR__.'/build-inputs.php';
    require __DIR__.'/build-phase.php';
    require __DIR__.'/build-policy.php';
    require __DIR__.'/build-verification.php';

    [, $launcher, $requested, $phase] = $argv;
    exit(nativeBuild(dirname(__DIR__), $launcher, $requested, $phase, array_slice($argv, 4)));
} catch (Throwable $error) {
    fwrite(STDERR, 'Build incomplete: '.$error->getMessage()."\n");
    exit(1);
}

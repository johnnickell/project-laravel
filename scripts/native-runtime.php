<?php

declare(strict_types=1);

try {
    $provider = getenv('FIGHT_PHP_TOOLING');
    if ($provider === false || getenv('FIGHT_TOOLING_PAIR') === false) {
        throw new RuntimeException('Run the runtime adapter through the installed Fight tooling launcher');
    }
    require $provider.'/bootstrap.php';
    require __DIR__.'/native-runtime-policy.php';

    umask(0077);
    [, $launcher, $requested, $phase] = $argv;
    exit(nativeRuntime(dirname(__DIR__), $launcher, $requested, $phase, array_slice($argv, 4)));
} catch (Throwable $error) {
    fwrite(STDERR, 'Runtime incomplete: '.$error->getMessage()."\n");
    exit(1);
}

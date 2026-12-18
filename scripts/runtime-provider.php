<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\CheckoutSelection;
use Fight\Tooling\IngressSupplier;
use Fight\Tooling\MountGuard;
use Fight\Tooling\Provider;
use Fight\Tooling\RuntimeWorkflow;

$provider = getenv('FIGHT_PHP_TOOLING');
if ($provider === false || getenv('FIGHT_TOOLING_PAIR') === false) {
    fwrite(STDERR, "Run the runtime adapter through the installed Fight tooling launcher.\n");
    exit(1);
}
require $provider.'/bootstrap.php';

try {
    $root = __DIR__.'/..';
    [$script, $action] = $argv;
    Provider::require(1, match ($action) {
        'supplier'     => ['ingress', 'ingress-workflow'],
        'check-mounts' => ['retirement', 'consumer-recheck', 'configured-mounts', 'protected-files'],
        default        => ['runtime', 'runtime-workflow']
    });
    $result = match ($action) {
        'select'       => (static function () use ($root, $argv): array {
            [, , $selector, $checkout] = $argv;
            $entries = Native::registrations($root);
            $main = CheckoutSelection::main($root, $entries[0]['path']);

            return [
                'main'    => $main,
                'entry'   => CheckoutSelection::match($entries, $selector),
                'project' => CheckoutSelection::project('fight-wt-', $main, $checkout)
            ];
        })(),
        'inspect'      => RuntimeWorkflow::inspect($argv[2], $argv[3], $argv[4], $argv[5], static fn (): null => null),
        'supplier'     => IngressSupplier::root($argv[2]),
        'check-mounts' => (static function () use ($argv): bool {
            [, , $safe, $python] = $argv;
            $targets = array_slice($argv, 4);
            MountGuard::check($safe, $targets, static function () use ($python, $safe, $targets): void {
                Native::run([$python, '-B', '-m', 'local_tooling.source', $safe, ...$targets], __DIR__);
            });

            return true;
        })(),
        default        => throw new RuntimeException('Unknown runtime adapter operation')
    };
    echo Native::json($result), "\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Managed runtime incomplete: '.$error->getMessage()."\n");
    exit(1);
}

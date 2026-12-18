<?php

declare(strict_types=1);

use Fight\Runtime\Native;

// Pass the lock descriptor so an orphaned Docker child keeps the checkout locked.
function runtimeForward(array $command, string $checkout, mixed $lock, ?array $environment = null): int
{
    if (! is_resource($lock)) {
        return Native::process($command, $checkout, $environment, timeout: null)[0];
    }
    $process = proc_open($command, [STDIN, STDOUT, STDERR, $lock], $pipes, $checkout, $environment);
    Native::require(is_resource($process), 'Cannot start selected command');

    return proc_close($process);
}

function runtimeStopGateway(array $selection, mixed $lock): int
{
    ['main' => $main, 'checkout' => $checkout, 'project' => $project] = $selection;
    $matches = [];
    foreach (runtimeInventory($main) as $container) {
        $labels = $container['Config']['Labels'] ?? [];
        if (
            $container['State']['Running'] && ($labels['com.docker.compose.project'] ?? null) === $project
            && ($labels['com.docker.compose.service'] ?? null) === 'https'
        ) {
            Native::require(($labels['io.fight.checkout'] ?? null) === $checkout
                && ($labels['com.docker.compose.project.working_dir'] ?? null) === $checkout
                && strtolower($labels['com.docker.compose.oneoff'] ?? '') === 'false', 'Unexpected gateway ownership; leave it running');
            $matches[] = $container['Id'];
        }
    }
    Native::require(count($matches) <= 1, 'Multiple running gateways for https; leave them running');

    return $matches === [] ? 0 : runtimeForward(['docker', 'container', 'stop', $matches[0]], $checkout, $lock);
}

function runtimeUp(array $config, array $selection, array $command, array $environment, bool $buildOnly, mixed $lock, Closure $check): int
{
    ['checkout' => $checkout, 'project' => $project] = $selection;
    foreach ($config['directories'] ?? [] as $directory) {
        Native::mkdir(runtimeDirectory($checkout.'/'.$directory));
    }
    $phases = [
        [$config['startup'] ?? [], $environment],
        [[...$command, 'build', '--pull'], array_replace($environment, ['BUILDX_NO_DEFAULT_ATTESTATIONS' => '1'])],
        [$config['setup'] ?? [], $environment]
    ];
    if (! $buildOnly) {
        $phases[] = [[...$command, 'up', '--detach', '--no-build', '--wait', '--wait-timeout', '120'], $environment];
    }
    foreach ($phases as [$arguments, $env]) {
        if ($arguments !== []) {
            $check();
            $exit = runtimeForward($arguments, $checkout, $lock, $env);
            if ($exit !== 0) {
                return $exit;
            }
        }
    }
    if (! $buildOnly) {
        $check();
        $exit = runtimeStopGateway($selection, $lock);
        if ($exit !== 0) {
            return $exit;
        }
        echo 'Compose ready: '.$project."; inspect published ports with ./bin/runtime docker compose ps\n";
    }

    return 0;
}

function runtimeDown(string $root, array $selection, mixed $lock, bool $allowEffects = true): int
{
    ['main' => $main, 'checkout' => $checkout, 'live' => $live, 'locator' => $locator] = $selection;
    $inventory = static function () use ($root, $checkout, $selection): array {
        Native::require(runtimeSelection($root, $checkout, true) === $selection, 'Runtime identity changed before the Docker effect');

        return runtimeGuard($selection, exact: true);
    };
    $initial = $inventory();
    if ($initial['containers'] === [] && $initial['networks'] === []) {
        echo "No active project runtime to stop; named data or images may be retained\n";

        return 0;
    }
    Native::require($allowEffects, 'Docker resources reappeared during guarded removal; retain the locator');
    Native::require($locator !== null, 'Native runtime remains without an exact locator; retain it');
    Native::require($selection['final'] === null && ($live || $selection['pin'] === null), 'Native runtime remains after source removal; preserve recovery state');

    $effect = static function (string $kind, string $action, array $ids) use ($main, $lock, $inventory, $initial): int {
        $current = $inventory()[$kind];
        Native::require(array_diff($ids, $current) === [] && array_diff($current, $initial[$kind]) === [], 'Docker effect target changed; retain remaining resources');

        return runtimeForward(['docker', substr($kind, 0, -1), $action, ...$ids], $main, $lock);
    };
    $containers = $initial['containers'];
    if ($containers !== []) {
        $exit = $effect('containers', 'stop', $containers);
        if ($exit !== 0) {
            return $exit;
        }
        $remaining = $inventory()['containers'];
        if ($remaining !== []) {
            $exit = $effect('containers', 'rm', $remaining);
            if ($exit !== 0) {
                return $exit;
            }
        }
    }
    foreach ($initial['networks'] as $id) {
        $exit = $effect('networks', 'rm', [$id]);
        if ($exit !== 0) {
            return $exit;
        }
    }
    $remaining = $inventory();
    Native::require($remaining['containers'] === [] && $remaining['networks'] === [], 'Remaining project resources; retain the locator');
    echo "Runtime stopped; named data volumes and images retained\n";

    return 0;
}

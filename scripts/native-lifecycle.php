<?php

declare(strict_types=1);

use Fight\Runtime\Native;

// Pass the lock descriptor so an orphaned Docker child keeps the checkout locked.
function runtimeForward(array $command, string $checkout, mixed $lock, ?array $environment = null, ?array $streams = null): int
{
    if (! is_resource($lock) && $streams === null) {
        return Native::process($command, $checkout, $environment, timeout: null)[0];
    }
    $descriptors = $streams ?? [STDIN, STDOUT, STDERR];
    if (is_resource($lock)) {
        $descriptors[] = $lock;
    }
    $process = proc_open($command, $descriptors, $pipes, $checkout, $environment);
    Native::require(is_resource($process), 'Cannot start selected command');

    return proc_close($process);
}

function runtimeStopGateway(array $selection, mixed $lock, string $service = 'https'): int
{
    ['main' => $main, 'checkout' => $checkout, 'project' => $project] = $selection;
    $matches = [];
    foreach (runtimeInventory($main) as $container) {
        $labels = $container['Config']['Labels'] ?? [];
        if (
            $container['State']['Running'] && ($labels['com.docker.compose.project'] ?? null) === $project
            && ($labels['com.docker.compose.service'] ?? null) === $service
        ) {
            Native::require(($labels['io.fight.checkout'] ?? null) === $checkout
                && ($labels['com.docker.compose.project.working_dir'] ?? null) === $checkout
                && strtolower($labels['com.docker.compose.oneoff'] ?? '') === 'false', 'Unexpected gateway ownership; leave it running');
            $matches[] = $container['Id'];
        }
    }
    Native::require(count($matches) <= 1, 'Multiple running gateways for '.$service.'; leave them running');

    return $matches === [] ? 0 : runtimeForward(['docker', 'container', 'stop', $matches[0]], $checkout, $lock);
}

function runtimeUp(
    array $config,
    array $selection,
    array $command,
    array $environment,
    bool $buildOnly,
    mixed $lock,
    Closure $check,
    ?Closure $ready = null
): int {
    ['checkout' => $checkout, 'project' => $project] = $selection;
    foreach ($config['directories'] ?? [] as $directory) {
        runtimeAppDirectory($checkout.'/'.$directory);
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
        $exit = $ready === null ? runtimeStopGateway($selection, $lock) : $ready();
        if ($exit !== 0) {
            return $exit;
        }
        echo 'Compose ready: '.$project."; inspect published ports with ./bin/runtime docker compose ps\n";
    }

    return 0;
}

function runtimeDockerId(string $main): string
{
    $id = Native::text(['docker', 'info', '--format', '{{.ID}}'], $main);
    Native::require($id !== '' && ! str_contains($id, "\n"), 'Cannot verify Docker daemon identity');

    return $id;
}

function runtimeRetirementTags(string $root, array $selection): array
{
    $roles = runtimeConfig($root)['images'] ?? [];
    $project = $selection['project'];

    return array_unique([
        ...array_map(static fn (string $role): string => $project.'-'.$role.':latest', $roles),
        ...array_keys($selection['pending']['resources']['images'] ?? [])
    ]);
}

function runtimeSetRetirement(string $root, array $selection, ?array $pending): array
{
    $checkout = $selection['checkout'];
    $record = $selection['current'];
    Native::require(
        $record !== null && runtimeSelection($root, $checkout) === $selection,
        'Docker retirement locator changed before writing recovery state'
    );
    if ($pending === null) {
        unset($record['docker_retirement']);
        if ($selection['retiring'] === null && isset($record['identity'])) {
            // A verified Docker-only resume may have restored the transaction's original HEAD.
            $record['checkout_binding'] = runtimeCheckoutBinding($selection);
        }
    } else {
        $record['docker_retirement'] = $pending;
    }
    runtimeWrite($selection['state'].'/locator.json', Native::json($record)."\n");
    $selection['locator'] = $selection['current'] = $record;
    $selection['pending'] = $pending;
    Native::require(runtimeSelection($root, $checkout) === $selection, 'Docker retirement locator changed after writing recovery state');

    return $selection;
}

function runtimeDown(
    string $root,
    array $selection,
    mixed $lock,
    bool $allowEffects = true,
    ?array $retirementTooling = null,
    ?Closure $finishCheck = null
): int {
    ['main' => $main, 'checkout' => $checkout, 'live' => $live, 'locator' => $locator, 'pending' => $pending] = $selection;
    $retire = $retirementTooling !== null;
    $dockerId = $retire ? ($pending['docker_id'] ?? runtimeDockerId($main)) : null;
    $imageTags = $retire ? runtimeRetirementTags($root, $selection) : null;
    $check = static function () use ($root, $main, $checkout, &$selection, $dockerId, $finishCheck): void {
        $finishCheck?->__invoke();
        Native::require(runtimeSelection($root, $checkout, true) === $selection, 'Runtime identity changed before the Docker effect');
        Native::require($dockerId === null || runtimeDockerId($main) === $dockerId, 'Docker daemon changed; restore the original endpoint');
    };
    $inventory = static function () use ($check, &$selection, $imageTags): array {
        $check();
        $resources = runtimeGuard($selection, exact: true, imageTags: $imageTags);
        if ($imageTags !== null) {
            $check();
        }

        return $resources;
    };
    $initial = $inventory();
    if ($pending === null && ($retire ? array_filter($initial) === [] : $initial['containers'] === [] && $initial['networks'] === [])) {
        if ($finishCheck === null) {
            echo $retire ? "Runtime already absent; shared images and caches retained\n" : "No active project runtime to stop; named data or images may be retained\n";
        }

        return 0;
    }
    Native::require($allowEffects, 'Docker resources reappeared during guarded removal; retain the locator');
    Native::require($locator !== null, 'Native runtime remains without an exact locator; retain it');
    Native::require(
        $selection['final'] === null && ($live || (! $retire && $selection['pin'] === null)),
        'Native runtime remains after source removal; preserve recovery state'
    );
    if ($retire && $pending === null) {
        Native::require(
            is_resource($lock) && $selection['entry']['branch'] === $locator['branch']
            && ($selection['retiring'] === null || $selection['retiring'] === $selection['revision']),
            'Docker retirement needs the original registered branch and revision'
        );
        $pending = [
            'tooling'   => $retirementTooling,
            'revision'  => $selection['revision'],
            'docker_id' => $dockerId,
            'paths'     => runtimeRetirementPaths($selection),
            'resources' => $initial
        ];
        if ($finishCheck !== null) {
            $pending['finish'] = true;
        }
        Native::require(runtimeRetirementRecord($pending, $selection['project']), 'Unqualified Docker retirement inventory');
        $selection = runtimeSetRetirement($root, $selection, $pending);
    }
    $planned = $pending['resources'] ?? $initial;
    $observe = static function () use ($inventory, $planned, $retire): array {
        $current = $inventory();
        foreach ($retire ? RETIREMENT_KINDS : ['containers', 'networks'] as $kind) {
            Native::require(
                array_diff_assoc($current[$kind], $planned[$kind]) === [],
                'Docker effect target changed; retain remaining '.$kind
            );
        }

        return $current;
    };
    $effect = static function (string $kind, string $action, array $ids) use ($main, $lock, $observe): int {
        $current = $observe()[$kind];
        Native::require(array_diff($ids, array_keys($current)) === [], 'Docker effect target disappeared; recheck before retrying');

        return runtimeForward(['docker', substr($kind, 0, -1), $action, ...$ids], $main, $lock);
    };
    $initial = $observe();
    $containers = array_keys($initial['containers']);
    if ($containers !== []) {
        $exit = $effect('containers', 'stop', $containers);
        if ($exit !== 0) {
            return $exit;
        }
        $remaining = array_keys($observe()['containers']);
        if ($remaining !== []) {
            $exit = $effect('containers', 'rm', $remaining);
            if ($exit !== 0) {
                return $exit;
            }
        }
    }
    $kinds = $retire ? ['networks', 'volumes', 'images'] : ['networks'];
    foreach ($kinds as $kind) {
        $ids = array_map(strval(...), array_keys($initial[$kind]));
        if ($kind === 'volumes') {
            // Keep the legacy refusal in place until all the other data is gone.
            $marker = $selection['project'].'_'.DATA_GUARD;
            $ids = array_merge(array_diff($ids, [$marker]), array_intersect($ids, [$marker]));
        }
        foreach ($ids as $id) {
            $exit = $effect($kind, 'rm', [$id]);
            if ($exit !== 0) {
                return $exit;
            }
        }
    }
    $remaining = $observe();
    Native::require(
        array_filter(array_intersect_key($remaining, array_flip(['containers', ...$kinds]))) === [],
        'Remaining project resources; retain the locator'
    );
    if ($retire) {
        runtimeSetRetirement($root, $selection, null);
    }
    if ($finishCheck === null) {
        echo $retire ? "Runtime retired; shared images and build caches retained\n" : "Runtime stopped; named data volumes and images retained\n";
    }

    return 0;
}

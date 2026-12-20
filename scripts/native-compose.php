<?php

declare(strict_types=1);

use Fight\Runtime\Native;

function runtimeCompose(string $root, array $selection): array
{
    ['checkout' => $checkout, 'project' => $project, 'isolated' => $isolated, 'common' => $common] = $selection;
    foreach (['vendor', 'var', 'client/node_modules'] as $relative) {
        $base = $checkout.'/'.$relative;
        runtimeDirectory(dirname($base));
        $info = runtimeStat($base);
        if ($info === null) {
            continue;
        }
        Native::require(($info['mode'] & 0170000) === 0040000, 'Mutable tree must belong to this checkout: '.$relative);
        foreach (
            new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            ) as $file
        ) {
            if ($file->isLink()) {
                $target = $file->getRealPath();
                Native::require(
                    $target !== false && Native::beneath($target, $checkout),
                    'Mutable-tree symlink escapes this checkout'
                );
            }
        }
    }
    $environment = array_filter(getenv(), static fn (string $name): bool => ! str_starts_with($name, 'COMPOSE_'), ARRAY_FILTER_USE_KEY);
    $uid = Native::text(['id', '-u'], $checkout);
    $gid = Native::text(['id', '-g'], $checkout);
    $config = runtimeConfig($root);
    foreach ($config['environment'] ?? [] as $key => $value) {
        $environment[$key] = strtr($value, ['{project}' => $project, '{checkout}' => $checkout, '{uid}' => $uid, '{gid}' => $gid]);
    }
    $environment = array_replace(
        $environment,
        ['FIGHT_CHECKOUT' => $checkout, 'FIGHT_PROJECT' => $project, 'FIGHT_UID' => $uid, 'FIGHT_GID' => $gid]
    );
    $command = ['docker', 'compose', '--project-directory', $checkout, '--project-name', $project,
        '--env-file', ! $isolated && is_file($checkout.'/.env') ? $checkout.'/.env' : '/dev/null',
        '--file', $checkout.'/compose.yaml'];
    $model = Native::query([...$command, '--profile', '*', 'config', '--format=json'], $checkout, $environment);
    $override = ['services:'];
    foreach ($model['services'] as $name => $service) {
        $override[] = '  '.$name.':';
        $labels = ['io.fight.checkout' => $checkout];
        $override[] = '    labels: '.Native::json($labels);
        if (! empty($service['build'])) {
            $override[] = '    image: '.$project.'-'.$name;
            $override[] = '    build: '.Native::json(['labels' => $labels]);
        }
        if ($isolated && ! empty($service['ports'])) {
            $ports = array_map(static fn (array $port): array => [
                'target'    => $port['target'],
                'published' => '0',
                'host_ip'   => '127.0.0.1',
                'protocol'  => $port['protocol'] ?? 'tcp'
            ], $service['ports']);
            $override[] = '    ports: !override '.Native::json($ports);
        }
        foreach ($service['volumes'] ?? [] as $mount) {
            if ($mount['type'] === 'bind') {
                $source = $mount['source'];
                Native::require(Native::beneath($source, $checkout), 'Source configuration references foreign storage');
                // Compose may create an absent bind path. Every existing parent must still be canonical.
                runtimeDirectory(dirname($source));
                $info = runtimeStat($source);
                Native::require($info === null || realpath($source) === $source, 'Source configuration references aliased storage');
            }
        }
        if (! empty($service['build']) && ($config['mount_git'] ?? true) && is_file($checkout.'/.git')) {
            $override[] = '    volumes: '.Native::json([['type' => 'bind', 'source' => $common, 'target' => $common, 'read_only' => true]]);
        }
    }
    foreach (['volumes', 'networks'] as $kind) {
        if (empty($model[$kind])) {
            continue;
        }
        $commandKind = substr($kind, 0, -1);
        $existing = Native::lines(Native::text(['docker', $commandKind, 'ls', '--format', '{{.Name}}'], $checkout));
        $label = 'label=com.docker.compose.project='.$project;
        $selected = Native::lines(Native::text(['docker', $commandKind, 'ls', '--filter', $label, '--format', '{{.Name}}'], $checkout));
        $unowned = array_diff($existing, $selected);
        $override[] = $kind.':';
        foreach ($model[$kind] as $name => $resource) {
            Native::require(empty($resource['external']), 'Shared external resources require a separate operator');
            Native::require(! in_array($project.'_'.$name, $unowned, true), 'Foreign Compose '.$commandKind.' name; retain it');
            $owner = $kind === 'volumes' && $name === DATA_GUARD ? 'io.fight.protected-checkout' : 'io.fight.checkout';
            $override[] = '  '.$name.':';
            $override[] = '    name: '.Native::json($project.'_'.$name);
            $override[] = '    labels: '.Native::json([$owner => $checkout]);
        }
    }

    return [$command, $environment, implode("\n", $override)."\n"];
}

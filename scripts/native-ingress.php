<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\IngressSupplier;
use Fight\Tooling\Provider;

function runtimeIngressSupplier(?string $explicit = null): ?string
{
    $supplier = $explicit ?? getenv('FIGHT_INGRESS_SUPPLIER');
    if ($supplier === false) {
        $config = getenv('XDG_CONFIG_HOME');
        if ($config === false) {
            $home = getenv('HOME');
            Native::require(is_string($home) && str_starts_with($home, '/'), 'Set an absolute HOME or XDG_CONFIG_HOME for local ingress discovery');
            $config = $home.'/.config';
        }
        Native::require(str_starts_with($config, '/'), 'XDG_CONFIG_HOME must be absolute');
        $pointer = runtimeDirectory(rtrim($config, '/').'/fight').'/local-ingress.json';
        $info = runtimeStat($pointer);
        if ($info === null) {
            return null;
        }
        Native::require(($info['mode'] & 0170000) === 0100000, 'Aliased or non-regular local ingress discovery refused');
        $record = runtimeUniqueJson(Native::read($pointer), true, 'Duplicate local ingress discovery fields');
        $supplier = $record['supplier'] ?? null;
    }
    Provider::require(1, ['ingress', 'ingress-workflow']);
    Native::require(is_string($supplier) && str_starts_with($supplier, '/')
        && IngressSupplier::root($supplier) === $supplier, 'Select the exact canonical Fight Agent OS supplier checkout');
    foreach (['ingress', 'local-domain'] as $command) {
        $entry = $supplier.'/bin/'.$command;
        Native::require(
            realpath($entry) === $entry && is_file($entry) && is_executable($entry),
            'Configured local ingress supplier unavailable; restore its executable '.$command.' command'
        );
    }

    return $supplier;
}

function runtimeSupplierCommand(string $supplier, array $selection, string $command, string $action): array
{
    $arguments = [$supplier.'/bin/'.$command, $action, $command === 'ingress' ? '--consumer-root' : '--project-root', $selection['main']];
    if ($action !== 'herd-config' && $selection['isolated']) {
        array_push($arguments, '--worktree', $selection['checkout']);
    }

    return $arguments;
}

function runtimeSupplierEnvironment(): array
{
    $environment = getenv();
    // The configured checkout owns its CLI and registry code, not Laravel's installed provider.
    unset($environment['FIGHT_PHP_TOOLING']);
    $environment['FIGHT_RUNTIME_PHP_PREPARED_ONLY'] = '1';

    return $environment;
}

function runtimeSupplierRead(string $supplier, array $command, mixed $lock = null): mixed
{
    if (is_resource($lock)) {
        $output = tmpfile();
        $diagnostics = tmpfile();
        Native::require(is_resource($output) && is_resource($diagnostics), 'Cannot capture supplier result');
        $exit = runtimeForward($command, $supplier, $lock, runtimeSupplierEnvironment(), [STDIN, $output, $diagnostics]);
        rewind($output);
        rewind($diagnostics);
        $json = stream_get_contents($output);
        $error = stream_get_contents($diagnostics);
        fclose($output);
        fclose($diagnostics);
    } else {
        [$exit, $json, $error] = Native::process($command, $supplier, runtimeSupplierEnvironment(), capture: true);
    }
    Native::require($exit === 0, 'Supplier '.$command[1].' failed (exit '.$exit.'): '.trim($error));
    Native::require(is_string($json), 'Cannot read supplier result');

    return runtimeUniqueJson($json, true, 'Duplicate supplier response fields');
}

function runtimeBindingIdentity(array $binding): string
{
    $id = $binding['id'] ?? null;
    $host = $binding['host'] ?? null;
    Native::require(
        is_string($id) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $id) === 1,
        'Invalid supplier binding identity'
    );
    runtimeIngressHost($host);

    return $id.':'.$host;
}

function runtimeIngressHost(mixed $host): string
{
    $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
    Native::require(
        is_string($host) && strlen($host) <= 253 && preg_match('/^'.$label.'(?:\.'.$label.')+$/D', $host) === 1,
        'Invalid supplier HTTPS hostname'
    );

    return $host;
}

function runtimeEnrolledUp(
    array $config,
    string $supplier,
    array $selection,
    array $options,
    array $command,
    array $environment,
    mixed &$lock,
    Closure $check
): int {
    $ensure = runtimeSupplierCommand($supplier, $selection, 'local-domain', 'ensure');
    if (isset($options['--task'])) {
        array_push($ensure, '--task', $options['--task']);
    }
    $check();
    $registered = runtimeSupplierRead($supplier, $ensure, $lock);
    Native::require($registered === null || is_array($registered), 'Invalid supplier registration result');
    $identity = $registered === null ? null : runtimeBindingIdentity($registered);
    if (isset($options['--mailpit-inbox']) || isset($options['--horizon-ui'])) {
        Native::require($identity !== null, 'Enroll the exact checkout before offering browser tools');
        require_once __DIR__.'/native-browser-tools.php';
        $binding = runtimeBrowserBinding($supplier, $selection, $identity);
        $hosts = runtimeBrowserHosts($selection, $binding, $options);
        $check();
        $command = [...$command, '--file', runtimeBrowserOverlay($supplier, $selection, $binding, $hosts)];
        $environment['FIGHT_LOCAL_APP_URL'] = 'https://'.$hosts['app'];
        $ready = static function () use ($supplier, $selection, $command, $environment, $lock, $hosts, $check, $identity, $binding): int {
            $recheck = static function () use ($check, $supplier, $selection, $identity, $binding): void {
                $check();
                Native::require(runtimeBrowserBinding($supplier, $selection, $identity) === $binding, 'Supplier grants changed during browser-tool startup');
            };

            return runtimeBrowserReady($selection, $command, $environment, $lock, $hosts, $recheck);
        };
    } else {
        $ready = static function () use ($selection, &$lock, $supplier, $identity): int {
            $exit = runtimeStopGateway($selection, $lock);
            if ($exit !== 0 || $identity === null) {
                return $exit;
            }
            $preview = runtimeSupplierCommand($supplier, $selection, 'ingress', 'preview');
            fclose($lock);
            $lock = null;

            // The supplier re-enters the selected checkout through its own locked Compose wrapper.
            return runtimeForward([...$preview, '--expect-binding', $identity], $supplier, null, runtimeSupplierEnvironment());
        };
    }

    return runtimeUp($config, $selection, $command, $environment, isset($options['--build-only']), $lock, $check, $ready);
}

function runtimeIngressArguments(array $arguments): array
{
    $action = null;
    $options = [];
    for ($i = 0; $i < count($arguments); $i++) {
        [$key, $value] = array_pad(explode('=', $arguments[$i], 2), 2, null);
        if (in_array($key, ['--help', '-h'], true)) {
            echo "Usage: ingress {preview|certificate|herd-config} [--supplier PATH] [--worktree PATH]\n"."  certificate [--certificate-action {setup|renew|restore|status|remove}]\n";

            return [null, []];
        }
        if (in_array($key, ['--supplier', '--worktree', '--certificate-action'], true)) {
            $value ??= $arguments[++$i] ?? null;
            runtimeArgument(is_string($value) && ! str_starts_with($value, '-'), 'expected a value for '.$key);
            $options[$key] = $value;
        } else {
            runtimeArgument(
                $action === null && $value === null && in_array($key, ['preview', 'certificate', 'herd-config'], true),
                'unexpected ingress argument: '.$key
            );
            $action = $key;
        }
    }
    runtimeArgument($action !== null, 'an ingress action is required');
    runtimeArgument(! isset($options['--certificate-action']) || in_array(
        $options['--certificate-action'],
        ['setup', 'renew', 'restore', 'status', 'remove'],
        true
    ), 'unknown certificate action');
    Native::require($action === 'certificate' || ! isset($options['--certificate-action']), 'Certificate action belongs to the certificate command');
    Native::require($action !== 'herd-config' || ! isset($options['--worktree']), 'Herd config includes all registered previews for this framework');

    return [$action, $options];
}

function nativeIngress(string $root, string $launcher, string $requested, string $phase, array $arguments): int
{
    [$action, $options] = runtimeIngressArguments($arguments);
    if ($action === null) {
        return 0;
    }
    $selector = $options['--worktree'] ?? null;
    $selection = runtimeSelection($root, $selector, defaultMain: $action === 'herd-config');
    ['main' => $main, 'checkout' => $checkout, 'isolated' => $isolated] = $selection;
    Native::require($selector === null || ($isolated && $selector === $checkout), 'Select an exact isolated worktree path');
    Native::require(
        $selection['live'] && $selection['retiring'] === null && $selection['pending'] === null,
        'Runtime is retiring; retain the recovery state'
    );
    $tooling = runtimeLease($root, $launcher, $requested, $phase, $selection, ['ingress', ...$arguments]);
    $supplier = runtimeIngressSupplier($options['--supplier'] ?? null);
    Native::require($supplier !== null, 'Select --supplier or install a local ingress supplier first');
    $command = runtimeSupplierCommand($supplier, $selection, 'ingress', $action);
    $certificate = $options['--certificate-action'] ?? null;
    if ($certificate !== null) {
        array_push($command, '--certificate-action', $certificate);
    }
    if ($action !== 'preview' && ($action !== 'certificate' || $certificate === null || $certificate === 'status')) {
        return runtimeForward($command, $supplier, null, runtimeSupplierEnvironment());
    }
    $lock = runtimeLock($checkout);
    try {
        Native::require(runtimeSelection($root, $checkout) === $selection, 'Runtime identity changed during ingress admission');
        if ($action === 'preview') {
            foreach (runtimeInventory($main) as $container) {
                $labels = $container['Config']['Labels'] ?? [];
                Native::require(
                    ! ($container['State']['Running'] && ($labels['com.docker.compose.project'] ?? null) === $selection['project']
                    && ($labels['com.docker.compose.service'] ?? null) === 'https'),
                    'Browser-tool gateway is active; use ordinary bin/up to return to preview'
                );
            }
        }
        $managed = $selection['pin'] !== null || getenv('FIGHT_MANAGED_RUNTIME') === '1';
        if ($managed) {
            Native::require($selection['pin'] !== null || array_filter(runtimeGuard($selection)) === [], 'Unpinned Docker runtime or data exists; retain it');
            runtimePin($selection, $tooling);
        }
        if ($action === 'certificate') {
            return runtimeForward($command, $supplier, $lock, runtimeSupplierEnvironment());
        }
    } finally {
        fclose($lock);
    }

    // Preview calls the consumer's locked Compose wrapper itself.
    return runtimeForward($command, $supplier, null, runtimeSupplierEnvironment());
}

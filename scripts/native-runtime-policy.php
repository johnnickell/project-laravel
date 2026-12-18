<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\CheckoutSelection;
use Fight\Tooling\Provider;
use Fight\Tooling\RuntimeWorkflow;

const RUNTIME_CAPABILITIES = ['runtime', 'runtime-workflow'];
const TOOLING_DIGESTS = ['pair', 'provider_sha256', 'cli_archive_sha256', 'cli_sha256'];
const RESOURCE_KINDS = ['containers', 'networks', 'volumes'];
const DATA_GUARD = 'postgres-data-guard';

function runtimeStat(string $path): ?array
{
    clearstatcache(true, $path);
    $info = @lstat($path);
    if ($info !== false) {
        return $info;
    }
    $parent = dirname($path);
    if ($path !== $parent && runtimeStat($parent) === null) {
        return null;
    }
    $entries = @scandir($parent);
    Native::require(is_array($entries) && ! in_array(basename($path), $entries, true), 'Cannot qualify path: '.$path);

    return null;
}

function runtimeDirectory(string $path): string
{
    Native::require(
        str_starts_with($path, '/') && preg_match('~//|/\.{1,2}(?:/|$)|/$~D', $path) !== 1,
        'Expected an exact absolute checkout/runtime path: '.$path
    );
    for ($part = $path; $part !== '/'; $part = dirname($part)) {
        $info = runtimeStat($part);
        Native::require(
            $info === null || (($info['mode'] & 0170000) === 0040000 && realpath($part) === $part),
            'Aliased or non-directory checkout/runtime path: '.$part
        );
    }

    return $path;
}

function runtimeGit(string $root, string $option): string
{
    return Native::text(['git', 'rev-parse', '--path-format=absolute', $option], $root);
}

function runtimeConfig(string $root): array
{
    return json_decode(Native::read($root.'/etc/local-tooling.json'), true, flags: JSON_THROW_ON_ERROR);
}

function runtimeFields(array $value, array $fields): bool
{
    return count($value) === count($fields) && array_diff($fields, array_keys($value)) === [];
}

function runtimeDigest(mixed $value): bool
{
    return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
}

function runtimeOid(mixed $value): bool
{
    return is_string($value) && preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D', $value) === 1;
}

function runtimeTooling(array $value): bool
{
    return runtimeFields($value, [...TOOLING_DIGESTS, 'api', 'platform', 'php']) && $value['api'] === 1
        && is_string($value['platform']) && $value['platform'] !== '' && is_string($value['php']) && $value['php'] !== ''
        && array_all(TOOLING_DIGESTS, static fn (string $key): bool => runtimeDigest($value[$key]));
}

function runtimeLocator(
    string $file,
    string $state,
    string $main,
    string $checkout,
    string $project,
    bool $final = false
): ?array {
    $info = runtimeStat($file);
    if ($info === null) {
        return null;
    }
    Native::require(
        ($info['mode'] & 0170000) === 0100000 && ($final || $info['nlink'] === 1),
        'Refusing non-regular or aliased locator: '.$file
    );
    $raw = Native::read($file);
    $record = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    // All accepted keys are distinct, even across the nested identity objects.
    preg_match_all('~("(?:[^"\\\\]|\\\\.)*")\s*(:)?~s', $raw, $tokens, PREG_SET_ORDER);
    $keys = [];
    foreach ($tokens as $token) {
        if (($token[2] ?? '') === ':') {
            $key = json_decode($token[1], flags: JSON_THROW_ON_ERROR);
            Native::require(! isset($keys[$key]), 'Duplicate locator fields; retain locator and runtime');
            $keys[$key] = true;
        }
    }
    Native::require(is_array($record) && ($record['path'] ?? null) === $checkout && ($record['project'] ?? null) === $project
        && is_string($record['branch'] ?? null), 'Locator identity mismatch');
    if ($record['branch'] !== '') {
        Native::run(['git', 'check-ref-format', 'refs/heads/'.$record['branch']], $main, capture: true);
    }
    $core = ['path', 'branch', 'project'];
    $fields = array_diff_key($record, ['retirement_oid' => true, 'managed_runtime' => true]);
    $owned = runtimeFields($fields, [...$core, 'runtime', 'main', 'identity']);
    $legacy = $state === $main.'/var/worktrees/'.$project;
    Native::require(
        ($owned || runtimeFields($fields, [...$core, 'runtime']) || ($legacy && runtimeFields($fields, $core)))
        && (! array_key_exists('runtime', $record) || $record['runtime'] === $state),
        'Unknown or partial locator fields; retain locator and runtime'
    );
    if ($owned) {
        $directory = runtimeStat($state);
        $identity = $record['identity'];
        Native::require(
            $record['main'] === $main && is_array($identity) && array_is_list($identity)
            && count($identity) === 2 && is_int($identity[0]) && is_int($identity[1])
            && (($final && $directory === null) || ($directory !== null && $identity === [$directory['dev'], $directory['ino']])),
            'Runtime locator ownership mismatch; retain locator and runtime'
        );
    }
    if (array_key_exists('managed_runtime', $record)) {
        $managed = $record['managed_runtime'];
        Native::require(
            $owned && is_array($managed) && runtimeFields($managed, ['tooling', 'revision'])
            && runtimeOid($managed['revision']) && is_array($managed['tooling']) && runtimeTooling($managed['tooling']),
            'Invalid managed runtime identity; retain the locator'
        );
    }
    Native::require(
        ! array_key_exists('retirement_oid', $record) || runtimeOid($record['retirement_oid']),
        'Invalid locator retirement revision'
    );

    return $record;
}

function runtimeNonempty(string $path): bool
{
    return runtimeStat($path) !== null && new FilesystemIterator($path)->valid();
}

function runtimeSelection(string $root, ?string $selector, bool $removed = false): array
{
    $entries = Native::registrations($root);
    $main = runtimeDirectory(CheckoutSelection::main($root, $entries[0]['path']));
    $common = runtimeDirectory(runtimeGit($root, '--git-common-dir'));
    $selector ??= runtimeGit($root, '--show-toplevel');
    // API 1 also recognizes TASK prefixes; Laravel only admits its original three selectors.
    $exact = array_values(array_filter($entries, static fn (array $entry): bool => in_array(
        $selector,
        [$entry['path'], $entry['branch'], basename($entry['path'])],
        true
    )));
    $entry = CheckoutSelection::match($exact, $selector);
    Native::require(
        $entry !== null || ($removed && str_starts_with($selector, '/')),
        'Expected a registered worktree or exact retired absolute path'
    );
    $checkout = runtimeDirectory($entry['path'] ?? $selector);
    $live = runtimeStat($checkout) !== null;
    Native::require($entry === null ? ! $live : ($live && runtimeGit($checkout, '--show-toplevel') === $checkout
        && runtimeGit($checkout, '--git-common-dir') === $common), 'Registered Git checkout identity mismatch');
    $isolated = $checkout !== $main;
    $project = $isolated ? CheckoutSelection::project('fight-wt-', $main, $checkout) : runtimeConfig($main)['project'];
    Native::require(
        is_string($project) && preg_match('/^[a-z0-9][a-z0-9_-]*$/D', $project) === 1,
        'Invalid Compose project'
    );
    $legacy = runtimeDirectory($main.'/var/worktrees/'.$project);
    $state = $legacy;
    $scratch = null;
    if ($isolated) {
        $sibling = dirname($main).'/.worktrees';
        $layout = $sibling.'/'.basename($main);
        $external = runtimeDirectory($layout.'/runtime/'.$project);
        $scratch = runtimeDirectory($main.'/.runs/compose/'.$project);
        if (dirname($checkout) === $layout.'/source') {
            $competing = [$legacy, $scratch, $legacy.'.retiring.json'];
            $state = $external;
            $scratch = null;
        } else {
            Native::require(! Native::beneath($checkout, $sibling), 'Foreign sibling source slot');
            $competing = [$external, $external.'.retiring.json'];
        }
        Native::require(
            ! array_any($competing, static fn (string $path): bool => runtimeStat($path) !== null),
            'Competing worktree runtime layout; preserve existing state'
        );
    }
    $current = runtimeLocator($state.'/locator.json', $state, $main, $checkout, $project);
    $final = $isolated ? runtimeLocator($state.'.retiring.json', $state, $main, $checkout, $project, true) : null;
    Native::require($final === null || (! $live && $current === null && ! runtimeNonempty($state)
        && ($scratch === null || runtimeStat($scratch) === null)), 'Retirement locator conflicts with source or runtime state');
    $locator = $current ?? $final;
    Native::require($live || $locator !== null || (runtimeStat($state) === null
        && ($scratch === null || runtimeStat($scratch) === null)), 'Unregistered path lacks exact runtime locator');
    Native::require($locator !== null || ! runtimeNonempty($state), 'Runtime locator is missing; retain the runtime state');
    $revision = $live ? runtimeGit($checkout, 'HEAD') : null;
    $pin = $locator['managed_runtime'] ?? null;
    $retiring = $locator['retirement_oid'] ?? null;
    if ($pin !== null) {
        Native::require(
            ($live ? ($entry['branch'] === $locator['branch'] && $pin['revision'] === $revision
            && ($retiring === null || $retiring === $revision)) : $retiring === $pin['revision']),
            'Recorded managed runtime branch or revision changed; restore the original identity'
        );
    }

    return compact(
        'main',
        'common',
        'checkout',
        'entry',
        'live',
        'isolated',
        'project',
        'state',
        'current',
        'final',
        'locator',
        'revision',
        'pin',
        'retiring'
    );
}

function runtimeArgument(bool $valid, string $message): void
{
    if (! $valid) {
        fwrite(STDERR, 'runtime: error: '.$message."\n");
        exit(2);
    }
}

function runtimeArguments(array $arguments): array
{
    $action = array_shift($arguments);
    $values = [];
    $forward = [];
    $options = ['--worktree', '--task', '--mailpit-inbox', '--horizon-ui', '--outcome', '--published-oid', '--pr',
        '--build-only', '--retire', '--help'];
    for ($index = 0; $index < count($arguments); $index++) {
        $argument = $arguments[$index];
        if ($argument === '--') {
            array_push($forward, ...array_slice($arguments, $index));
            break;
        }
        [$key, $value] = array_pad(explode('=', $argument, 2), 2, null);
        $candidates = str_starts_with($key, '--') ? array_values(array_filter(
            $options,
            static fn (string $option): bool => str_starts_with($option, $key)
        )) : [];
        if ($argument === '-h' || in_array('--help', $candidates, true)) {
            return ['legacy', null, []]; // Keep argparse's complete help and usage for the mixed-mode wrapper.
        }
        if ($candidates === []) {
            $forward[] = $argument;

            continue;
        }
        runtimeArgument(count($candidates) === 1, 'ambiguous runtime option: '.$key);
        $option = $candidates[0];
        if (in_array($option, ['--retire', '--build-only'], true)) {
            runtimeArgument($value === null, 'unexpected value for '.$option);
            $values[$option] = true;
        } else {
            if ($value === null) {
                $value = $arguments[++$index] ?? null;
                runtimeArgument($value !== null && ! str_starts_with($value, '-'), 'expected a value for '.$option);
            }
            $values[$option] = $value;
        }
    }
    Native::require(
        ! isset($values['--mailpit-inbox']) && ! isset($values['--horizon-ui']),
        'Browser tools can only be offered during full startup'
    );
    Native::require($action === 'image-name' || ! isset($values['--retire']), '--retire is only supported by down');

    return [$action, $values['--worktree'] ?? null, $forward];
}

function runtimeIdentity(string $root, string $launcher, string $pair): array
{
    $identity = Native::query([$launcher, 'discover', $pair, '1', implode(',', RUNTIME_CAPABILITIES)], $root);
    $identity = array_intersect_key($identity, array_flip([...TOOLING_DIGESTS, 'api', 'platform', 'php']));
    Native::require(runtimeTooling($identity) && $identity['pair'] === $pair, 'Unverified runtime provider or CLI identity');

    return $identity;
}

function runtimeLease(string $root, string $launcher, string $requested, string $phase, array $selection, array $arguments): array
{
    $boot = getenv('FIGHT_TOOLING_PAIR');
    $recorded = $selection['pin']['tooling'] ?? null;
    $pair = $recorded['pair'] ?? $boot;
    Native::require(
        $requested === '' || $requested === $pair,
        'Managed runtime needs its exact recorded tooling pair; retain the locator'
    );
    $initial = in_array($phase, ['bootstrap', 'recovery-reader'], true);
    Native::require(
        $recorded !== null || $phase === 'bootstrap',
        'No verified active Fight PHP tooling pair; run the verified managed setup command'
    );
    if ($pair !== $boot) {
        Native::require($initial, 'Managed runtime pair changed during admission; retain the locator');
        exit(Native::process([$launcher, 'run', $pair, '1', implode(',', RUNTIME_CAPABILITIES), __DIR__.'/native-runtime.php',
            $launcher, $requested, hash('sha256', Native::json($selection)), ...$arguments], $root, timeout: null)[0]);
    }
    Native::require(
        $initial || ($recorded !== null && $phase === hash('sha256', Native::json($selection))),
        'Managed runtime locator changed during admission'
    );
    Provider::require(1, RUNTIME_CAPABILITIES);
    $identity = runtimeIdentity($root, $launcher, $pair);
    if ($recorded !== null) {
        $expected = array_replace($identity, $recorded);
        Native::require($identity === $expected, 'Runtime provider or CLI identity changed; restore the recorded pair');
    }

    return $identity;
}

function runtimeInventory(string $main): array
{
    $ids = static fn (): array => Native::lines(Native::text(['docker', 'ps', '-aq'], $main));
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $listed = $ids();
        try {
            return $listed === [] ? [] : Native::query(['docker', 'inspect', ...$listed], $main);
        } catch (RuntimeException) {
            $current = $ids();
            Native::require(
                array_diff($listed, $current) !== [] || array_diff($current, $listed) !== [],
                'Docker container inventory unavailable'
            );
        }
    }
    throw new RuntimeException('Docker container inventory changed repeatedly; retry after concurrent jobs finish');
}

function runtimeGuard(array $selection): array
{
    ['main' => $main, 'checkout' => $checkout, 'project' => $project] = $selection;
    $inventory = runtimeInventory($main);
    $owned = [];
    foreach ($inventory as $container) {
        $labels = $container['Config']['Labels'] ?? [];
        if (($labels['com.docker.compose.project'] ?? null) !== $project) {
            continue;
        }
        Native::require(($labels['io.fight.checkout'] ?? null) === $checkout, 'Unknown/foreign project container; retain it');
        $owned[] = $container['Id'];
        foreach ($container['Mounts'] as $mount) {
            if ($mount['Type'] === 'bind' && $mount['Destination'] === '/app') {
                Native::require(Native::canonical($mount['Source']) === $checkout, 'Project container mounts another checkout');
            }
        }
    }
    $resources = RuntimeWorkflow::inspect($main, $checkout, $project, $selection['state'], static fn (): null => null)['resources'];
    Native::require(
        count($resources['containers']) === count($owned) && array_all(
            $resources['containers'],
            static fn (string $id): bool => array_any($owned, static fn (string $full): bool => str_starts_with($full, $id))
        ),
        'Selected Docker inventory changed during admission; retry'
    );
    $marker = $project.'_'.DATA_GUARD;
    if (! in_array($marker, $resources['volumes'], true)) {
        Native::require(
            Native::text(['docker', 'volume', 'ls', '-q', '--filter', 'name=^'.$marker.'$'], $main) === '',
            'Foreign PostgreSQL data guard; retain it'
        );
    }
    foreach (['volumes', 'networks'] as $kind) {
        foreach ($resources[$kind] as $id) {
            [$resource] = Native::query(['docker', substr($kind, 0, -1), 'inspect', $id], $main);
            $labels = $resource['Labels'] ?? [];
            if ($kind === 'volumes' && $id === $marker) {
                Native::require(
                    ($labels['com.docker.compose.volume'] ?? null) === DATA_GUARD
                    && ($labels['io.fight.protected-checkout'] ?? null) === $checkout
                    && ! array_key_exists('io.fight.checkout', $labels) && $resource['Driver'] === 'local' && empty($resource['Options']),
                    'Unknown PostgreSQL data guard; retain it'
                );
            } else {
                Native::require(($labels['io.fight.checkout'] ?? null) === $checkout, 'Unknown/foreign project '.$kind.'; retain it');
            }
            foreach ($inventory as $container) {
                if (in_array($container['Id'], $owned, true)) {
                    continue;
                }
                $foreign = $kind === 'volumes' ? array_any($container['Mounts'], static fn (array $mount): bool => ($mount['Name'] ?? null) === $resource['Name']) : array_any(
                    $container['NetworkSettings']['Networks'] ?? [],
                    static fn (array $network): bool => ($network['NetworkID'] ?? null) === $resource['Id']
                );
                Native::require(! $foreign, 'Resource has a foreign/stopped consumer: '.$kind);
            }
        }
    }

    return $resources;
}

function runtimeWrite(string $path, string $content): void
{
    $info = runtimeStat($path);
    Native::require(
        $info === null || (($info['mode'] & 0170000) === 0100000 && $info['nlink'] === 1),
        'Refusing non-regular or aliased runtime file: '.$path
    );
    // The old writer deliberately leaves this fixed name on interruption. Keep that hold.
    Native::require(runtimeStat($path.'.tmp') === null, 'Interrupted runtime write; retain '.$path.'.tmp');
    Native::writePrivate($path, $content, exclusive: $info === null);
}

function runtimePin(array $selection, array $tooling): void
{
    [
        'main'     => $main,
        'checkout' => $checkout,
        'state'    => $state,
        'entry'    => $entry,
        'project'  => $project,
        'revision' => $revision,
        'current'  => $current
    ] = $selection;
    Native::require(
        $current === null || $current['branch'] === $entry['branch'],
        'Unpinned runtime locator branch does not match Git'
    );
    Native::require($current !== null || ! runtimeNonempty($state), 'Existing runtime has no ownership locator; retain it');
    Native::mkdir($state);
    runtimeDirectory($state);
    $physical = runtimeStat($state);
    $record = $entry + [
        'project'         => $project,
        'runtime'         => $state,
        'main'            => $main,
        'identity'        => [$physical['dev'], $physical['ino']],
        'managed_runtime' => ['tooling' => $tooling, 'revision' => $revision]
    ];
    Native::require(
        runtimeLocator($state.'/locator.json', $state, $main, $checkout, $project) === $current,
        'Runtime locator changed before pinning; retain the runtime state'
    );
    if ($record != $current) {
        runtimeWrite($state.'/locator.json', Native::json($record)."\n");
    }
    Native::require(
        runtimeLocator($state.'/locator.json', $state, $main, $checkout, $project) == $record,
        'Managed runtime locator could not be verified after pinning'
    );
}

function runtimeLegacy(string $root, array $arguments): int
{
    return Native::process(
        ['sh', '-c', 'exec python3 -B scripts/runtime.py "$@"', 'runtime', ...$arguments],
        $root,
        timeout: null
    )[0];
}

function nativeRuntime(string $root, string $launcher, string $requested, string $phase, array $arguments): int
{
    [$action, $selector, $forward] = runtimeArguments($arguments);
    if ($action === 'legacy' || ($action === 'docker' && ($forward[0] ?? null) !== 'ps')) {
        return runtimeLegacy($root, $arguments);
    }
    $selection = runtimeSelection($root, $selector, $action === 'inspect');
    $tooling = runtimeLease($root, $launcher, $requested, $phase, $selection, $arguments);
    [
        'checkout' => $checkout,
        'project'  => $project,
        'state'    => $state,
        'live'     => $live,
        'pin'      => $pin,
        'locator'  => $locator,
        'revision' => $revision,
        'retiring' => $retiring,
        'final'    => $final
    ] = $selection;
    if ($action === 'image-name') {
        Native::require(
            count($forward) === 1 && preg_match('/^[\p{L}\p{N}]+$/uD', str_replace('-', '', $forward[0])) === 1,
            'Expected one image role'
        );
        echo $project.'-'.$forward[0], "\n";

        return 0;
    }
    Native::require($action !== 'inspect' || $forward === [], 'Unexpected inspect arguments');
    Native::require($action !== 'exec' || ($live && $retiring === null), 'Managed runtime is retiring; retain the recovery state');
    $lock = null;
    if ($live && ($pin !== null || $action !== 'docker')) {
        $gitDirectory = runtimeDirectory(runtimeGit($checkout, '--git-dir'));
        $lock = @fopen($gitDirectory, 'r');
        Native::require(is_resource($lock) && flock($lock, LOCK_EX | LOCK_NB), 'Cannot lock the exact Git worktree directory');
        $held = fstat($lock);
        $actual = runtimeStat(runtimeDirectory(runtimeGit($checkout, '--git-dir')));
        Native::require(
            $held !== false && $actual !== null && $held['dev'] === $actual['dev'] && $held['ino'] === $actual['ino'],
            'Git worktree changed during lock acquisition; retain the locator'
        );
    }
    try {
        Native::require(
            runtimeSelection($root, $selector, $action === 'inspect') === $selection,
            'Runtime identity changed during admission; retain the locator'
        );
        $resources = runtimeGuard($selection);
        if ($action === 'docker') {
            return Native::process(['docker', 'ps', '--filter', 'label=com.docker.compose.project='.$project,
                ...array_slice($forward, 1)], $root, timeout: null)[0];
        }
        if ($live && $retiring === null) {
            $hasRuntime = array_filter($resources) !== [];
            $legacy = $pin === null && getenv('FIGHT_MANAGED_RUNTIME') !== '1' && (! $selection['isolated'] || $hasRuntime);
            if ($legacy) {
                Native::require(! $hasRuntime || $locator !== null, 'Native runtime remains without an exact locator; retain it');
                flock($lock, LOCK_UN);

                return runtimeLegacy($root, $arguments);
            }
            require_once __DIR__.'/native-compose.php';
            [$command, $environment, $override] = runtimeCompose($root, $selection);
            Native::require(
                runtimeSelection($root, $selector) === $selection,
                'Runtime identity changed before writing configuration; retain the locator'
            );
            if ($pin === null) {
                Native::require(
                    array_filter(runtimeGuard($selection)) === [],
                    'Unpinned Docker runtime or data exists; retain it and use a fresh managed checkout'
                );
            }
            runtimePin($selection, $tooling);
            runtimeWrite($state.'/override.yaml', $override);
            if ($action === 'exec') {
                foreach (['var/cache/laravel', 'var/cache/phpunit'] as $directory) {
                    Native::mkdir($checkout.'/'.$directory);
                }
                $process = proc_open(
                    [...$command, '--file', $state.'/override.yaml', 'run', '--rm', '-T', 'api', ...$forward],
                    [STDIN, STDOUT, STDERR, $lock],
                    $pipes,
                    $checkout,
                    $environment
                );
                Native::require(is_resource($process), 'Cannot start selected application command');

                return proc_close($process);
            }
        }
        $file = $final === null ? $state.'/locator.json' : $state.'.retiring.json';
        echo Native::json([
            'checkout'  => $checkout,
            'project'   => $project,
            'runtime'   => $state,
            'locator'   => is_file($file) ? $file : null,
            'branch'    => $selection['entry']['branch'] ?? $locator['branch'] ?? null,
            'revision'  => $revision,
            'resources' => array_replace(array_fill_keys(RESOURCE_KINDS, []), $resources)
        ]), "\n";

        return 0;
    } finally {
        if (is_resource($lock)) {
            fclose($lock);
        }
    }
}

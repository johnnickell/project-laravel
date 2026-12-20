<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\CheckoutSelection;
use Fight\Tooling\Provider;
use Fight\Tooling\RuntimeWorkflow;

const RUNTIME_CAPABILITIES = ['runtime', 'runtime-workflow'];
const TOOLING_DIGESTS = ['pair', 'provider_sha256', 'cli_archive_sha256', 'cli_sha256'];
const RESOURCE_KINDS = ['containers', 'networks', 'volumes'];
const RETIREMENT_KINDS = ['containers', 'networks', 'volumes', 'images'];
const DATA_GUARD = 'postgres-data-guard';

// Capture the caller's mask before the runtime entry point applies its private-state mask.
define('RUNTIME_APP_UMASK', umask());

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

function runtimeAppDirectory(string $path): void
{
    runtimeDirectory($path);
    // These checkout paths are mounted into the app, not private tooling state.
    $previous = umask(RUNTIME_APP_UMASK);
    try {
        Native::require(is_dir($path) || @mkdir($path, 0755, true) || is_dir($path), 'Cannot create application directory '.$path);
    } finally {
        umask($previous);
    }
    runtimeDirectory($path);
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

function runtimeUniqueJson(string $raw, bool $associative, string $message): mixed
{
    $record = json_decode($raw, $associative, flags: JSON_THROW_ON_ERROR);
    Native::require(preg_match_all('~("(?:[^"\\\\]|\\\\.)*")\s*(:)?|[{}]~s', $raw, $tokens, PREG_SET_ORDER) !== false, $message);
    $objects = [];
    foreach ($tokens as $token) {
        if ($token[0] === '{') {
            $objects[] = [];
        } elseif ($token[0] === '}') {
            array_pop($objects);
        } elseif (($token[2] ?? '') === ':') {
            $key = json_decode($token[1], flags: JSON_THROW_ON_ERROR);
            $object = array_key_last($objects);
            Native::require(! isset($objects[$object][$key]), $message);
            $objects[$object][$key] = true;
        }
    }

    return $record;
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
    $record = runtimeUniqueJson(Native::read($file), true, 'Duplicate locator fields; retain locator and runtime');
    Native::require(is_array($record) && ($record['path'] ?? null) === $checkout && ($record['project'] ?? null) === $project
        && is_string($record['branch'] ?? null), 'Locator identity mismatch');
    if ($record['branch'] !== '') {
        Native::run(['git', 'check-ref-format', 'refs/heads/'.$record['branch']], $main, capture: true);
    }
    $core = ['path', 'branch', 'project'];
    $fields = array_diff_key($record, ['retirement_oid' => true, 'managed_runtime' => true, 'docker_retirement' => true, 'checkout_binding' => true]);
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
    if (array_key_exists('checkout_binding', $record)) {
        $binding = $record['checkout_binding'];
        Native::require(
            $owned && is_array($binding) && runtimeFields($binding, ['paths', 'revision', 'since'])
            && runtimePathIdentity($binding['paths'], 6) && runtimeOid($binding['revision'])
            && is_int($binding['since']) && $binding['since'] > 0,
            'Invalid physical checkout binding; retain the locator'
        );
    }
    Native::require(
        ! array_key_exists('retirement_oid', $record) || runtimeOid($record['retirement_oid']),
        'Invalid locator retirement revision'
    );

    if (array_key_exists('docker_retirement', $record)) {
        $pending = $record['docker_retirement'];
        Native::require(
            ! $final && is_array($pending) && runtimeRetirementRecord($pending, $project),
            'Invalid Docker retirement recovery record; retain the locator'
        );
    }

    return $record;
}

function runtimeRetirementRecord(array $record, string $project): bool
{
    if (array_key_exists('finish', $record)) {
        if ($record['finish'] !== true) {
            return false;
        }
        unset($record['finish']);
    }
    if (
        ! runtimeFields($record, ['tooling', 'revision', 'docker_id', 'paths', 'resources']) || ! runtimeOid($record['revision'])
        || ! is_array($record['tooling']) || ! runtimeTooling($record['tooling'])
        || ! is_string($record['docker_id']) || $record['docker_id'] === ''
        || ! runtimePathIdentity($record['paths'], 8)
        || ! is_array($record['resources']) || ! runtimeFields($record['resources'], RETIREMENT_KINDS)
    ) {
        return false;
    }
    foreach ($record['resources'] as $kind => $objects) {
        if (! is_array($objects)) {
            return false;
        }
        foreach ($objects as $id => $identity) {
            $valid = match ($kind) {
                'containers', 'networks' => runtimeDigest($id) && $id === $identity,
                'volumes' => preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]+$/D', (string) $id) === 1 && runtimeDigest($identity),
                'images' => preg_match('/^'.preg_quote($project, '/').'-[a-z0-9_-]+:latest$/D', (string) $id) === 1
                    && is_string($identity) && str_starts_with($identity, 'sha256:') && runtimeDigest(substr($identity, 7))
            };
            if (! $valid) {
                return false;
            }
        }
    }

    return true;
}

function runtimePathIdentity(mixed $identity, int $length): bool
{
    return is_array($identity) && array_is_list($identity) && count($identity) === $length
        && array_all($identity, static fn (mixed $value): bool => is_int($value));
}

function runtimePhysicalPaths(string ...$paths): array
{
    $identity = [];
    foreach ($paths as $path) {
        $info = runtimeStat(runtimeDirectory($path));
        Native::require($info !== null, 'Physical Git or runtime path disappeared; retain the locator');
        array_push($identity, $info['dev'], $info['ino']);
    }

    return $identity;
}

function runtimeRetirementPaths(array $selection): array
{
    return [...$selection['checkoutIdentity'], ...runtimePhysicalPaths($selection['state'])];
}

function runtimeCheckoutBinding(array $selection): array
{
    return ['paths' => $selection['checkoutIdentity'], 'revision' => $selection['revision'], 'since' => time()];
}

// Old locators have no source inode. The registration and source must predate that record.
function runtimeLegacyBirth(string $root, string $path): array
{
    $command = PHP_OS_FAMILY === 'Darwin' ? ['stat', '-f', '%.9FB', $path] : ['stat', '-c', '%W %w', '--', $path];
    $pattern = PHP_OS_FAMILY === 'Darwin' ? '/^([1-9]\d*)\.(\d{9})$/D' : '/^([1-9]\d*) .+\.(\d{9}) [+-]\d{4}$/D';
    [$exit, $birth] = Native::process($command, $root, capture: true);
    Native::require(
        $exit === 0 && preg_match($pattern, trim($birth), $parts) === 1,
        'Cannot verify creation time for the legacy checkout binding; retain the locator: '.$path
    );

    return [(int) $parts[1], (int) $parts[2]];
}

function runtimeForwardHistory(array $selection, string $gitDirectory, int $since, ?string $anchor): bool
{
    $git = ['git', '--no-replace-objects', '--no-lazy-fetch'];
    $checkout = $selection['checkout'];
    $revision = $selection['revision'];
    if ($anchor !== null) {
        [$status] = Native::process([...$git, 'merge-base', '--is-ancestor', $anchor, $revision], $checkout, capture: true);
        Native::require($status !== 1, 'Runtime revision rewound or diverged from its recorded commit; restore the original history');
        Native::require($status === 0, 'Cannot verify runtime revision ancestry; retain the locator');
    }

    Native::require(
        runtimeGit($checkout, '--show-ref-format') === 'files',
        'Cannot verify runtime history without file-backed Git logs; retain the locator'
    );
    [$heads, $atCreation] = runtimeHistoryLog($gitDirectory.'/logs/HEAD', $since, $revision, 'registered worktree HEAD log');
    $branch = $selection['entry']['branch'];
    if ($branch !== '') {
        $ref = 'refs/heads/'.$branch;
        Native::require(
            Native::text([...$git, 'symbolic-ref', '--no-recurse', 'HEAD'], $checkout) === $ref
            && runtimeGit($checkout, $ref) === $revision,
            'Runtime branch or HEAD changed during history verification; retain the locator'
        );
        // The ref log records owning advances even while this checkout is on another branch.
        // HEAD proves the original checkout history, but its other tips may belong to another ref.
        [$heads, $branchAtCreation] = runtimeHistoryLog($selection['common'].'/logs/'.$ref, $since, $revision, 'recorded runtime branch log');
        $atCreation = array_intersect_key($atCreation, $branchAtCreation);
    }
    Native::require(
        $anchor === null ? $atCreation !== [] : isset($atCreation[$anchor]),
        'Cannot match the recorded checkout and branch history at locator creation; retain the locator'
    );

    return count($heads) === 1 || Native::text([...$git, 'merge-base', '--independent', ...array_keys($heads)], $checkout) === $revision;
}

function runtimeHistoryLog(string $path, int $since, string $revision, string $label): array
{
    $log = runtimeDirectory(dirname($path)).'/'.basename($path);
    $info = runtimeStat($log);
    $unverified = 'Cannot verify the '.$label.' back to locator creation; retain the locator';
    Native::require($info !== null && ($info['mode'] & 0170000) === 0100000 && $info['nlink'] === 1, $unverified);
    $raw = Native::read($log);
    Native::require(str_ends_with($raw, "\n"), $unverified);
    $zero = str_repeat('0', strlen($revision));
    $expected = $revision;
    $heads = [];
    $atCreation = [];
    $latest = PHP_INT_MAX;
    // Log times have second precision: include the entire creation second and the preceding tip.
    $rows = explode("\n", substr($raw, 0, -1));
    for ($index = count($rows) - 1; $index >= 0; $index--) {
        Native::require(
            preg_match('/^([a-f0-9]+) ([a-f0-9]+) [^\t]+ ([1-9]\d*) [+-]\d{4}(?:\t|$)/D', $rows[$index], $match) === 1
            && $match[2] === $expected && $expected !== $zero && strlen($match[1]) === strlen($revision)
            && ($match[1] !== $zero || $index === 0) && (int) $match[3] <= $latest,
            $unverified
        );
        [, $expected, $head, $timestamp] = $match;
        $latest = (int) $timestamp;
        $heads[$head] = true;
        if ($latest <= $since) {
            $atCreation[$head] = true;
        }
        if ($latest < $since || ($latest === $since && $expected === $zero)) {
            return [$heads, $atCreation];
        }
    }

    throw new RuntimeException($unverified);
}

function runtimePendingBuild(array $selection, bool $verifySubject = false): bool
{
    require_once __DIR__.'/build-inputs.php';
    require_once __DIR__.'/build-policy.php';
    [$evidenceRoot, $evidenceDir, $control] = buildDirectories($selection);
    $pointer = buildPointer($control.'/build.json');
    if (! isset($pointer['managed_pending'])) {
        return false;
    }
    if ($verifySubject) {
        buildRequirePending($pointer, $evidenceRoot, $evidenceDir, $control, buildSubject($selection));
        Native::require(
            $selection['pin'] === null || buildSame((object) $selection['pin']['tooling'], $pointer['managed_pending']),
            'Interrupted build and runtime tooling pins differ; retain both records'
        );
    }

    return true;
}

function runtimeNonempty(string $path): bool
{
    return runtimeStat($path) !== null && new FilesystemIterator($path)->valid();
}

function runtimeSelection(string $root, ?string $selector, bool $removed = false, bool $defaultMain = false): array
{
    $entries = Native::registrations($root);
    $main = runtimeDirectory(CheckoutSelection::main($root, $entries[0]['path']));
    $common = runtimeDirectory(runtimeGit($root, '--git-common-dir'));
    $selector ??= $defaultMain ? $main : runtimeGit($root, '--show-toplevel');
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
    $gitDirectory = $live ? runtimeGit($checkout, '--git-dir') : null;
    $checkoutIdentity = $live ? runtimePhysicalPaths($common, $gitDirectory, $checkout) : null;
    $pin = $locator['managed_runtime'] ?? null;
    $binding = $locator['checkout_binding'] ?? null;
    $retiring = $locator['retirement_oid'] ?? null;
    $pending = $locator['docker_retirement'] ?? null;
    $since = $binding['since'] ?? null;
    if ($live && $locator !== null && ($isolated || $pin !== null)) {
        Native::require($entry['branch'] === $locator['branch'], 'Recorded runtime branch changed; restore the original branch');
        if ($binding !== null) {
            Native::require($binding['paths'] === $checkoutIdentity, 'Physical checkout or Git registration changed; retain the locator');
        } elseif ($pending === null) {
            $birth = runtimeLegacyBirth($checkout, $state.'/locator.json');
            Native::require(
                runtimeLegacyBirth($checkout, $checkout) < $birth && runtimeLegacyBirth($checkout, $gitDirectory) < $birth,
                'Legacy runtime predates the physical checkout or Git registration; retain the locator'
            );
            $since = $birth[0];
        }
    }
    if ($retiring !== null || (! $live && $pin !== null)) {
        Native::require(
            $pin !== null && ($binding !== null || $retiring === $pin['revision']) && (! $live || $retiring === $revision),
            'Recorded finish revision changed or is unverified; restore the original finish identity'
        );
    }
    if ($pending !== null) {
        Native::require(
            $isolated && $live && $entry['branch'] === $locator['branch'] && $revision === $pending['revision']
            && ($pin === null || $pending['tooling'] == $pin['tooling'])
            && ($retiring === null || $retiring === $revision)
            && (! isset($pending['finish']) || ($pin !== null && $retiring === $revision))
            && $pending['paths'] === runtimeRetirementPaths(compact('checkoutIdentity', 'state')),
            'Docker retirement identity changed; restore the original checkout and retain the locator'
        );
    }

    $selection = compact(
        'main',
        'common',
        'checkout',
        'entry',
        'live',
        'isolated',
        'project',
        'state',
        'scratch',
        'current',
        'final',
        'locator',
        'checkoutIdentity',
        'revision',
        'pin',
        'retiring',
        'pending'
    );
    if ($live && $retiring === null && $pending === null && $since !== null) {
        $anchor = $binding['revision'] ?? $pin['revision'] ?? null;
        Native::require(
            runtimeForwardHistory($selection, $gitDirectory, $since, $anchor) || runtimePendingBuild($selection, verifySubject: true),
            'Runtime HEAD rewound or diverged from an observed runtime commit; restore the forward history'
        );
    }

    return $selection;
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
    $action = null;
    $values = [];
    $forward = [];
    $options = ['--worktree', '--task', '--mailpit-inbox', '--horizon-ui', '--outcome', '--published-oid', '--pr',
        '--build-only', '--retire', '--help'];
    for ($index = 0; $index < count($arguments); $index++) {
        $argument = $arguments[$index];
        if ($argument === '--') {
            if ($action === null) {
                $action = $arguments[++$index] ?? null;
                $index++;
            }
            array_push($forward, ...array_slice($arguments, $index));
            break;
        }
        [$key, $value] = array_pad(explode('=', $argument, 2), 2, null);
        $candidates = str_starts_with($key, '--') ? array_values(array_filter(
            $options,
            static fn (string $option): bool => str_starts_with($option, $key)
        )) : [];
        if ($argument === '-h' || $candidates === ['--help']) {
            return ['help', [], []];
        }
        if ($candidates === []) {
            if ($action === null && ! str_starts_with($argument, '-')) {
                $action = $argument;
            } else {
                $forward[] = $argument;
            }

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
    runtimeArgument($action !== null, 'an action is required');
    runtimeArgument(in_array($action, ['up', 'down', 'docker', 'inspect', 'exec', 'finish', 'image-name'], true), 'unknown action: '.$action);
    Native::require(
        (! isset($values['--mailpit-inbox']) && ! isset($values['--horizon-ui']))
        || ($action === 'up' && ! isset($values['--build-only'])),
        'Browser tools can only be offered during full startup'
    );
    Native::require(in_array($action, ['down', 'image-name'], true) || ! isset($values['--retire']), '--retire is only supported by down');

    return [$action, $values, $forward];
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
    $recorded = $selection['pending']['tooling'] ?? $selection['pin']['tooling'] ?? null;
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
    $ids = static fn (): array => Native::lines(Native::text(['docker', 'ps', '-aq', '--no-trunc'], $main));
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $listed = $ids();
        try {
            $inventory = $listed === [] ? [] : Native::query(['docker', 'container', 'inspect', ...$listed], $main);
        } catch (RuntimeException) {
            $current = $ids();
            Native::require(
                array_diff($listed, $current) !== [] || array_diff($current, $listed) !== [],
                'Docker container inventory unavailable'
            );

            continue;
        }
        $inspected = array_column($inventory, 'Id');
        Native::require(
            array_all($listed, runtimeDigest(...)) && count($listed) === count($inventory)
            && count($listed) === count(array_unique($inspected)) && array_diff($listed, $inspected) === [],
            'Incomplete Docker container inventory; retain resources'
        );

        return $inventory;
    }
    throw new RuntimeException('Docker container inventory changed repeatedly; retry after concurrent jobs finish');
}

function runtimeGuard(array $selection, bool $exact = false, ?array $imageTags = null): array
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
    $native = ['containers' => array_combine($owned, $owned), 'volumes' => [], 'networks' => []];
    if ($imageTags !== null) {
        $volumes = Native::lines(Native::text(['docker', 'volume', 'ls', '-q'], $main));
        $originals = $selection['pending']['resources']['volumes'] ?? [];
        foreach ($volumes as $volume) {
            Native::require(
                (! str_starts_with($volume, $project.'_') && ! array_key_exists($volume, $originals))
                    || in_array($volume, $resources['volumes'], true),
                'Unowned named project volume; retain project storage'
            );
        }
    }
    foreach (['volumes', 'networks'] as $kind) {
        foreach ($resources[$kind] as $id) {
            [$resource] = Native::query(['docker', substr($kind, 0, -1), 'inspect', $id], $main);
            $labels = $resource['Labels'] ?? [];
            Native::require(
                ($labels['com.docker.compose.project'] ?? null) === $project
                && ($kind === 'volumes' ? $resource['Name'] === $id : str_starts_with($resource['Id'], $id)),
                'Docker resource identity changed; retain it'
            );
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
            if ($kind === 'volumes') {
                $identity = $resource['Name'];
                if ($imageTags !== null) {
                    Native::require(
                        $resource['Driver'] === 'local' && ($resource['Scope'] ?? null) === 'local'
                        && ! array_key_exists('com.docker.volume.anonymous', $labels)
                        && empty($resource['Options']) && is_string($resource['CreatedAt'] ?? null)
                        && $resource['CreatedAt'] !== '' && is_string($resource['Mountpoint'] ?? null),
                        'Custom or unknown volume device; retain project storage'
                    );
                    $identity = hash('sha256', Native::json([$resource['CreatedAt'], $resource['Mountpoint'], $labels]));
                }
                $native[$kind][$resource['Name']] = $identity;
            } else {
                $native[$kind][$resource['Id']] = $resource['Id'];
            }
            foreach ($inventory as $container) {
                if (in_array($container['Id'], $owned, true)) {
                    continue;
                }
                Native::require(
                    is_array($container['Mounts'] ?? null) && is_array($container['NetworkSettings'] ?? null),
                    'Cannot qualify Docker container mount or network inventory'
                );
                $foreign = $kind === 'volumes' ? array_any($container['Mounts'], static fn (array $mount): bool => ($mount['Name'] ?? null) === $resource['Name']) : array_any(
                    $container['NetworkSettings']['Networks'] ?? [],
                    static fn (array $network): bool => ($network['NetworkID'] ?? null) === $resource['Id']
                );
                Native::require(! $foreign, 'Resource has a foreign/stopped consumer: '.$kind);
            }
        }
    }

    if ($imageTags !== null) {
        $listed = Native::lines(Native::text(['docker', 'image', 'ls', '--format', '{{.Repository}}:{{.Tag}}'], $main));
        $native['images'] = [];
        foreach (array_intersect($imageTags, $listed) as $tag) {
            [$image] = Native::query(['docker', 'image', 'inspect', $tag], $main);
            Native::require(($image['Config']['Labels']['io.fight.checkout'] ?? null) === $checkout
                && in_array($tag, $image['RepoTags'] ?? [], true), 'Unqualified task image; retain tag');
            foreach ($inventory as $container) {
                Native::require(
                    is_string($container['Image'] ?? null)
                    && ($container['Image'] !== $image['Id'] || in_array($container['Id'], $owned, true)),
                    'Task image has a foreign or stopped consumer; retain tag'
                );
            }
            $native['images'][$tag] = $image['Id'];
        }
    }

    return $exact ? $native : $resources;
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

function runtimePin(array $selection, ?array $tooling, ?string $retirement = null): void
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
        $current === null || $current['branch'] === $entry['branch']
        || (! $selection['isolated'] && $tooling === null && isset($current['identity'])),
        'Unpinned runtime locator branch does not match Git'
    );
    Native::require($current !== null || ! runtimeNonempty($state), 'Existing runtime has no ownership locator; retain it');
    if ($state === $main.'/var/worktrees/'.$project) {
        // Only var is shared with the app. Keep worktrees and its runtime state private.
        runtimeAppDirectory($main.'/var');
    }
    Native::mkdir($state);
    runtimeDirectory($state);
    $physical = runtimeStat($state);
    $record = $entry + [
        'project'  => $project,
        'runtime'  => $state,
        'main'     => $main,
        'identity' => [$physical['dev'], $physical['ino']]
    ];
    if (isset($current['managed_runtime']) || $tooling !== null) {
        $record['managed_runtime'] = $current['managed_runtime'] ?? ['tooling' => $tooling, 'revision' => $revision];
    }
    if (isset($current['checkout_binding'])) {
        $record['checkout_binding'] = $current['checkout_binding'];
    } elseif ($selection['isolated'] && ($current === null || $retirement !== null)) {
        $record['checkout_binding'] = runtimeCheckoutBinding($selection);
    }
    if ($retirement !== null) {
        Native::require($tooling !== null && $revision === $retirement, 'Finish requires its exact managed source revision');
        $record['retirement_oid'] = $retirement;
    }
    Native::require(
        runtimeSelection($main, $checkout) === $selection,
        'Runtime locator or checkout changed before pinning; retain the runtime state'
    );
    if ($record != $current) {
        runtimeWrite($state.'/locator.json', Native::json($record)."\n");
    }
    Native::require(
        runtimeLocator($state.'/locator.json', $state, $main, $checkout, $project) == $record,
        'Managed runtime locator could not be verified after pinning'
    );
}

function runtimeLock(string $checkout, bool $verifyOnlyOnConflict = false): mixed
{
    $gitDirectory = runtimeDirectory(runtimeGit($checkout, '--git-dir'));
    $lock = @fopen($gitDirectory, 'r');
    Native::require(is_resource($lock), 'Cannot open the exact Git worktree directory');
    if (! flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        Native::require($verifyOnlyOnConflict, 'Cannot lock the exact Git worktree directory');

        return null;
    }
    $held = fstat($lock);
    $actual = runtimeStat(runtimeDirectory(runtimeGit($checkout, '--git-dir')));
    Native::require(
        $held !== false && $actual !== null && $held['dev'] === $actual['dev'] && $held['ino'] === $actual['ino'],
        'Git worktree changed during lock acquisition; retain the locator'
    );

    return $lock;
}

function nativeRuntime(string $root, string $launcher, string $requested, string $phase, array $arguments): int
{
    if (($arguments[0] ?? null) === 'ingress') {
        require_once __DIR__.'/native-lifecycle.php';
        require_once __DIR__.'/native-ingress.php';

        return nativeIngress($root, $launcher, $requested, $phase, array_slice($arguments, 1));
    }
    [$action, $options, $forward] = runtimeArguments($arguments);
    if ($action === 'help') {
        echo <<<'HELP'
Usage: runtime ACTION [--worktree SELECTOR]
  up [--build-only] [--task TASK] [--mailpit-inbox URL] [--horizon-ui URL]
  down [--retire]                  Retire data only for an explicit worktree
  inspect                           Show selected project and recovery locator
  image-name ROLE                   Print the selected checkout's image name
  docker COMMAND [ARGS...]          Forward Docker; scope ps, run and compose
  exec COMMAND [ARGS...]            Run in a one-off application container
  finish --worktree PATH --outcome FILE --published-oid OID --pr URL

HELP;

        return 0;
    }
    if ($action === 'finish') {
        require_once __DIR__.'/native-lifecycle.php';
        require_once __DIR__.'/native-finish.php';

        return runtimeFinish($root, $launcher, $requested, $phase, $arguments, $options, $forward);
    }
    $subcommand = $action === 'docker' ? ($forward[0] ?? null) : null;
    if ($action === 'docker' && ! in_array($subcommand, ['ps', 'run', 'compose'], true)) {
        Provider::require(1, RUNTIME_CAPABILITIES);

        return Native::process(['docker', ...$forward], $root, timeout: null)[0];
    }
    $selector = $options['--worktree'] ?? null;
    $removed = in_array($action, ['inspect', 'down'], true);
    $defaultMain = in_array($action, ['up', 'down'], true);
    $selection = runtimeSelection($root, $selector, $removed, $defaultMain);
    $retire = $action === 'down' && isset($options['--retire']);
    Native::require(! $retire || ($selector !== null && $selection['isolated']), 'Only an explicitly selected worktree can be retired');
    Native::require(! $retire || $selection['retiring'] === null, 'Finish is pending; resume the original runtime finish command');
    Native::require(
        ! $retire || ! $selection['live'] || $selection['pending'] !== null || ! runtimePendingBuild($selection),
        'A build is pending; resume the original build before Docker retirement'
    );
    if (isset($selection['pending']['finish'])) {
        Native::require(in_array($action, ['inspect', 'image-name'], true), 'Finish teardown is pending; resume with the original runtime finish command');
    } else {
        Native::require(
            $selection['pending'] === null || $retire || in_array($action, ['inspect', 'image-name'], true),
            'Docker retirement is pending; resume with down --worktree PATH --retire'
        );
    }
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
    Native::require(! in_array($action, ['inspect', 'up', 'down'], true) || $forward === [], 'Unexpected '.$action.' arguments');
    Native::require(
        in_array($action, ['inspect', 'down'], true) || ($live && $retiring === null),
        'Managed runtime is retiring; retain the recovery state'
    );
    $supplier = null;
    if ($action === 'up') {
        require_once __DIR__.'/native-ingress.php';
        Native::require(! isset($options['--horizon-ui']) || ! $selection['isolated'], 'Horizon HTTPS is for main only');
        if (! empty(runtimeConfig($checkout)['https_preview'])) {
            $supplier = runtimeIngressSupplier();
        }
        Native::require(
            $supplier !== null || (! isset($options['--mailpit-inbox']) && ! isset($options['--horizon-ui'])),
            'Enroll the exact checkout through the configured supplier before offering browser tools'
        );
    }
    require_once __DIR__.'/native-lifecycle.php';
    $lock = null;
    if ($live && ($pin !== null || $subcommand !== 'ps')) {
        // The guarded Worktrunk hook may run under its parent's lock, but only after Docker teardown.
        $lock = runtimeLock($checkout, $action === 'down' && ! $retire && $retiring !== null);
        if ($lock === null) {
            return runtimeDown($root, $selection, null, allowEffects: false);
        }
    }
    try {
        Native::require(
            runtimeSelection($root, $selector, $removed, $defaultMain) === $selection,
            'Runtime identity changed during admission; retain the locator'
        );
        if ($action === 'down') {
            return runtimeDown($root, $selection, $lock, retirementTooling: $retire ? $tooling : null);
        }
        $resources = runtimeGuard($selection);
        if ($subcommand === 'ps') {
            return runtimeForward(['docker', 'ps', '--filter', 'label=com.docker.compose.project='.$project,
                ...array_slice($forward, 1)], $root, $lock);
        }
        if ($live && $retiring === null && $selection['pending'] === null) {
            $hasRuntime = array_filter($resources) !== [];
            $managed = $pin !== null || getenv('FIGHT_MANAGED_RUNTIME') === '1'
                || ($selection['isolated'] && ! $hasRuntime && $action !== 'docker'
                    && ($action !== 'inspect' || $locator === null));
            Native::require(! $hasRuntime || $locator !== null, 'Native runtime remains without an exact locator; retain it');
            if ($subcommand === 'run') {
                $command = ['docker', 'run', '--label', 'com.docker.compose.project='.$project, '--label', 'io.fight.checkout='.$checkout];
                if ((runtimeConfig($root)['mount_git'] ?? true) && is_file($checkout.'/.git')) {
                    $common = $selection['common'];
                    $command = [...$command, '--mount', 'type=bind,source='.$common.',target='.$common.',readonly'];
                }
                Native::require(! $managed || $pin !== null || ! $hasRuntime, 'Unpinned Docker runtime or data exists; retain it');
                runtimePin($selection, $managed ? $tooling : null);

                return runtimeForward([...$command, ...array_slice($forward, 1)], $root, $lock);
            }
            require_once __DIR__.'/native-compose.php';
            [$command, $environment, $override] = runtimeCompose($root, $selection);
            Native::require(
                runtimeSelection($root, $selector, $removed, $defaultMain) === $selection,
                'Runtime identity changed before writing configuration; retain the locator'
            );
            $hasRuntime = array_filter(runtimeGuard($selection)) !== [];
            Native::require(! $hasRuntime || $locator !== null, 'Native runtime remains without an exact locator; retain it');
            Native::require(! $managed || $pin !== null || ! $hasRuntime, 'Unpinned Docker runtime or data exists; retain it');
            runtimePin($selection, $managed ? $tooling : null);
            runtimeWrite($state.'/override.yaml', $override);
            $command = [...$command, '--file', $state.'/override.yaml'];
            if ($subcommand === 'compose') {
                return runtimeForward([...$command, ...array_slice($forward, 1)], $checkout, $lock, $environment);
            }
            if ($action === 'up') {
                $admitted = runtimeSelection($root, $checkout);
                Native::require(
                    $admitted['entry'] === $selection['entry'] && $admitted['revision'] === $selection['revision'],
                    'Runtime Git identity changed during startup admission'
                );
                $check = static function () use ($root, $checkout, $admitted): void {
                    Native::require(runtimeSelection($root, $checkout) === $admitted, 'Runtime identity changed before startup');
                    runtimeGuard($admitted);
                };

                return $supplier === null ? runtimeUp(runtimeConfig($root), $selection, $command, $environment, isset($options['--build-only']), $lock, $check) : runtimeEnrolledUp(runtimeConfig($root), $supplier, $selection, $options, $command, $environment, $lock, $check);
            }
            if ($action === 'exec') {
                foreach (['var/cache/laravel', 'var/cache/phpunit'] as $directory) {
                    runtimeAppDirectory($checkout.'/'.$directory);
                }

                return runtimeForward([...$command, 'run', '--rm', '-T', 'api', ...$forward], $checkout, $lock, $environment);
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

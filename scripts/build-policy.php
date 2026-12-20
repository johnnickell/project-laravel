<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\Provider;

const BUILD_SCHEMA = 9;
const BUILD_CAPABILITIES = ['planning', 'build', 'build-workflow', 'runtime', 'runtime-workflow'];
const BUILD_PREPARE_TIMEOUT = 1800;

function buildRegular(string $path): ?array
{
    $info = runtimeStat($path);
    Native::require(
        $info === null || (($info['mode'] & 0170000) === 0100000 && $info['nlink'] === 1),
        'Refusing non-regular or aliased build record: '.$path
    );

    return $info;
}

function buildRecord(string $path): array
{
    try {
        Native::require(buildRegular($path) !== null, 'Build record missing');
        $document = runtimeUniqueJson(Native::read($path), false, 'Duplicate build record fields');
        Native::require($document instanceof stdClass, 'Invalid build record');

        return (array) $document;
    } catch (RuntimeException | JsonException) {
        throw new RuntimeException('Cannot read build record '.$path.'; retain the build evidence');
    }
}

function buildPointer(string $path): array
{
    Native::require(runtimeStat($path.'.tmp') === null, 'Interrupted build pointer write; retain the build evidence');
    if (buildRegular($path) === null) {
        return [];
    }
    $pointer = buildRecord($path);
    $error = 'Unknown or partial build pointer '.$path.'; retain the build evidence';
    Native::require(is_int($pointer['schema'] ?? null) && is_string($pointer['receipt'] ?? null) && $pointer['receipt'] !== '', $error);
    if (array_key_exists('managed_pending', $pointer)) {
        Native::require(runtimeFields($pointer, ['schema', 'receipt', 'managed_pending', 'subject']) && $pointer['schema'] === BUILD_SCHEMA
            && $pointer['managed_pending'] instanceof stdClass && runtimeTooling((array) $pointer['managed_pending']), $error);
    } else {
        Native::require(runtimeFields($pointer, ['schema', 'receipt', 'receipt_sha256']) && runtimeDigest($pointer['receipt_sha256']), $error);
    }

    return $pointer;
}

function buildOriginal(array $pointer, string $evidenceRoot, string $evidenceDir): string
{
    $path = $evidenceRoot.'/'.$pointer['receipt'];
    Native::require(dirname($path, 2) === $evidenceDir && basename($path) === 'receipt.json'
        && buildReal($path) === $path && buildRegular($path) !== null, 'Invalid receipt path; retain the build evidence');

    return $path;
}

function buildSame(mixed $left, mixed $right): bool
{
    return buildFingerprintJson($left) === buildFingerprintJson($right);
}

function buildSave(string $path, array $record): void
{
    $original = buildRegular($path);
    $bytes = Native::json($record, JSON_PRETTY_PRINT)."\n";
    $temporary = $path.'.tmp';
    $stream = @fopen($temporary, 'xb');
    Native::require(is_resource($stream), 'Interrupted or unavailable build write; retain '.$temporary);
    try {
        Native::require(chmod($temporary, 0600) && fwrite($stream, $bytes) === strlen($bytes) && fflush($stream)
            && $original === buildRegular($path) && @rename($temporary, $path), 'Cannot save build record; retain '.$temporary);
    } finally {
        fclose($stream);
    }
}

function buildClearPointer(string $path): void
{
    Native::require(buildRegular($path) === null || @unlink($path), 'Cannot clear build pointer; retain the build evidence');
}

function buildLock(string $path)
{
    buildRegular($path);
    $stream = @fopen($path, 'c+e');
    Native::require(is_resource($stream) && flock($stream, LOCK_EX | LOCK_NB), 'Cannot lock the selected build');
    $held = fstat($stream);
    $actual = buildRegular($path);
    Native::require(
        $held !== false && $actual !== null && [$held['dev'], $held['ino']] === [$actual['dev'], $actual['ino']],
        'Build lock changed during acquisition'
    );

    return $stream;
}

function buildReuse(
    array $pointer,
    string $evidenceRoot,
    string $evidenceDir,
    stdClass $tooling,
    stdClass $inputs,
    string $root,
    array $config,
    string $planning
): string {
    Native::require(! isset($pointer['managed_pending']), 'Interrupted managed build; running again on the recorded pair');
    $receipt = buildOriginal($pointer, $evidenceRoot, $evidenceDir);
    $record = buildRecord($receipt);
    Native::require(buildSame($record['tooling'] ?? null, $tooling), 'Build tooling changed');
    Native::require(
        $pointer['schema'] === BUILD_SCHEMA && ($record['schema'] ?? null) === BUILD_SCHEMA
        && ($record['exit'] ?? null) === 0 && ($record['verification_exit'] ?? null) === 0 && ($record['cacheable'] ?? null) === true,
        'Invalid original receipt'
    );
    Native::require($pointer['receipt_sha256'] === buildTree($receipt), 'Original receipt changed');
    Native::require(buildSame($record['inputs'] ?? null, $inputs), 'Source, installed dependencies or local build inputs changed');
    Native::require(buildSame($record['working_caches'] ?? null, buildWorkingCaches($root)), 'Working cache inputs changed or missing');
    Native::require(buildSame($record['outputs'] ?? null, buildArtifacts($root, $config)), 'Generated artifacts changed or missing');
    Native::require(($record['log_sha256'] ?? null) === buildTree(dirname($receipt).'/build.log'), 'Original evidence changed');
    Native::require(buildSame($inputs, buildInputs($root, $config)), 'Inputs changed during reuse checks');
    Native::require(buildSame($record['working_caches'], buildWorkingCaches($root)), 'Working caches changed during reuse checks');
    Native::require($planning === buildTree($root.'/planning'), 'Planning changed during reuse checks');

    return $receipt;
}

function buildSubject(array $selection): stdClass
{
    return (object) [
        'checkout' => $selection['checkout'],
        'project'  => $selection['project'],
        'branch'   => $selection['entry']['branch'],
        'revision' => $selection['revision'],
        'paths'    => $selection['checkoutIdentity']
    ];
}

function buildDirectories(array $selection): array
{
    $sibling = $selection['isolated'] && $selection['scratch'] === null;
    $evidenceRoot = $sibling ? $selection['state'] : $selection['checkout'];
    $evidenceDir = runtimeDirectory($evidenceRoot.($sibling ? '/build' : '/.runs/build'));
    $control = $sibling ? $evidenceDir : runtimeDirectory($evidenceRoot.'/var');

    return [$evidenceRoot, $evidenceDir, $control, $sibling];
}

function buildMatchesPendingSubject(mixed $original, stdClass $subject, string $pointer): bool
{
    if (buildSame($original, $subject)) {
        return true;
    }
    $legacy = clone $subject;
    unset($legacy->paths);
    if (! buildSame($original, $legacy)) {
        return false;
    }
    $checkout = $subject->checkout;
    $birth = runtimeLegacyBirth($checkout, $pointer);

    return runtimeLegacyBirth($checkout, $checkout) < $birth
        && runtimeLegacyBirth($checkout, runtimeGit($checkout, '--git-dir')) < $birth;
}

function buildRequirePending(array $pointer, string $evidenceRoot, string $evidenceDir, string $control, stdClass $subject): void
{
    $original = buildRecord(buildOriginal($pointer, $evidenceRoot, $evidenceDir));
    Native::require(
        buildMatchesPendingSubject($pointer['subject'], $subject, $control.'/build.json') && ($original['schema'] ?? null) === BUILD_SCHEMA
        && buildSame($original['tooling'] ?? null, $pointer['managed_pending']) && buildSame($original['subject'] ?? null, $pointer['subject']),
        'Interrupted managed build identity or receipt changed; retain the build evidence'
    );
}

function buildRunPhase(string $name, string $log, array $command, $lock, int $timeout = 0): int
{
    try {
        return buildPhase($name, $log, $command, $lock, $timeout);
    } catch (Throwable $error) {
        fwrite(STDERR, 'Build phase incomplete: '.$error->getMessage()."\n");

        return 125;
    }
}

function buildRun(
    string $root,
    array $config,
    string $evidenceRoot,
    string $evidenceDir,
    string $cache,
    $lock,
    array $pointer,
    stdClass $tooling,
    stdClass $subject,
    Closure $checkSubject,
    bool $force
): int {
    $checkSubject();
    if ($force && ! isset($pointer['managed_pending'])) {
        buildClearPointer($cache);
    }
    $planning = buildTree($root.'/planning');
    Native::run([$root.'/bin/planning-check'], $root);
    Native::require($planning === buildTree($root.'/planning'), 'Planning changed during validation');
    $source = $inputs = null;
    try {
        $source = buildSource($root, $config);
        $inputs = buildInputs($root, $config, $source);
    } catch (RuntimeException | JsonException $error) {
        echo 'Build cache unavailable: '.$error->getMessage()."; executing full gate\n";
    }
    $reason = $force ? 'Explicit --force' : 'No qualifying successful receipt';
    if ($pointer !== [] && ! $force && $inputs !== null) {
        try {
            $original = buildReuse($pointer, $evidenceRoot, $evidenceDir, $tooling, $inputs, $root, $config, $planning);
            $checkSubject();
            echo 'Planning validated freshly. Application gate reused: '.$original."\n";

            return 0;
        } catch (RuntimeException | JsonException $error) {
            $reason = $error->getMessage();
        }
    }
    $checkSubject();
    echo 'Build cache miss: '.$reason."\n";
    $run = $evidenceDir.'/'.gmdate('Ymd\THis\Z').'-'.getmypid();
    Native::mkdir($evidenceDir);
    Native::require(@mkdir($run, 0700), 'Cannot allocate exclusive build receipt directory');
    $receipt = $run.'/receipt.json';
    $record = [
        'schema'     => BUILD_SCHEMA,
        'command'    => $config['gate'],
        'started'    => microtime(true),
        'exit'       => null,
        'cache_miss' => $reason,
        'tooling'    => $tooling,
        'subject'    => $subject
    ];
    buildSave($receipt, $record);
    buildSave($cache, [
        'schema'          => BUILD_SCHEMA,
        'receipt'         => substr($receipt, strlen($evidenceRoot) + 1),
        'managed_pending' => $tooling,
        'subject'         => $subject
    ]);
    $prepare = $config['build_prepare'] ?? [];
    if ($prepare !== []) {
        $status = buildRunPhase('Build preparation', $run.'/prepare.log', $prepare, $lock, BUILD_PREPARE_TIMEOUT);
        if ($status !== 0) {
            buildSave($receipt, $record + ['prepare_exit' => $status, 'verification_exit' => 1, 'finished' => microtime(true), 'cacheable' => false]);
            fwrite(STDERR, 'Build preparation failed (exit '.$status.'). Build receipt: '.$receipt."\n");

            return 1;
        }
        try {
            $inputs = $source === null ? null : buildInputs($root, $config, $source);
        } catch (RuntimeException | JsonException $error) {
            $inputs = null;
            echo 'Build cache unavailable after preparation: '.$error->getMessage()."\n";
        }
    }
    $working = null;
    if ($inputs !== null) {
        try {
            $working = buildWorkingCaches($root);
        } catch (RuntimeException) {
            // The stable inputs are still checked after the gate.
        }
    }
    $checkSubject();
    $status = buildRunPhase('Laravel application gate', $run.'/build.log', $config['gate'], $lock);
    $record['exit'] = $status;
    $record['finished'] = microtime(true);
    $cacheable = false;
    if ($status === 0) {
        try {
            $checkSubject();
            Native::require(
                $source !== null && $source === buildSource($root, $config),
                'Build source changed or could not be verified; no cache published'
            );
            Native::require($planning === buildTree($root.'/planning'), 'Planning changed during execution; no cache published');
            if ($inputs !== null) {
                $after = buildInputs($root, $config, $source);
                $changed = [];
                foreach ($inputs as $key => $value) {
                    if (! buildSame($value, $after->$key)) {
                        $changed[] = $key;
                    }
                }
                Native::require($changed === [], 'Build inputs changed during execution ('.implode(', ', $changed).'); no cache published');
                $outputs = buildArtifacts($root, $config);
                try {
                    Native::require($working !== null, 'Working caches could not be measured before the gate');
                    Native::require(buildSame($working, buildWorkingCaches($root)), 'Working caches changed during execution');
                } catch (RuntimeException $error) {
                    $record['cache_unavailable'] = $error->getMessage();
                    echo 'Build passed without reusable evidence: '.$record['cache_unavailable']."\n";
                }
                if (! isset($record['cache_unavailable'])) {
                    $record += ['inputs' => $inputs, 'working_caches' => $working, 'outputs' => $outputs, 'log_sha256' => buildTree($run.'/build.log')];
                    $cacheable = true;
                }
            }
        } catch (RuntimeException | JsonException $error) {
            $record['verification_error'] = $error->getMessage();
            fwrite(STDERR, 'Build verification incomplete: '.$error->getMessage()."\n");
            $status = 1;
        }
    }
    buildSave($receipt, $record + ['verification_exit' => $status, 'cacheable' => $cacheable]);
    if ($cacheable) {
        buildSave($cache, [
            'schema'         => BUILD_SCHEMA,
            'receipt'        => substr($receipt, strlen($evidenceRoot) + 1),
            'receipt_sha256' => buildTree($receipt)
        ]);
    } elseif ($status === 0) {
        buildClearPointer($cache);
    }
    echo 'Build receipt: '.$receipt."\n";

    return $status;
}

function nativeBuild(string $root, string $launcher, string $requested, string $phase, array $arguments): int
{
    $config = runtimeConfig($root);
    $base = getenv('FIGHT_VERIFY_BASE');
    $head = getenv('FIGHT_VERIFY_HEAD');
    $full = in_array('--full', $arguments, true) || in_array('--force', $arguments, true);
    Native::require(
        array_all($arguments, static fn ($arg): bool => in_array($arg, ['--full', '--force', ...($config['build_options'] ?? [])], true)),
        'Usage: ./bin/build [--full | --force]'
    );
    $selection = runtimeSelection($root, null);
    Native::require(
        $selection['checkout'] === $root && $selection['pending'] === null && $selection['retiring'] === null,
        'Build needs the exact live checkout with no pending retirement'
    );
    $subject = buildSubject($selection);
    [$evidenceRoot, $evidenceDir, $control, $sibling] = buildDirectories($selection);
    $production = runtimeDirectory($evidenceRoot.($sibling ? '/production' : '/.runs/production'));
    $cache = $control.'/build.json';
    $pointer = buildPointer($cache);
    $pending = $pointer['managed_pending'] ?? null;
    $boot = getenv('FIGHT_TOOLING_PAIR');
    $runtime = isset($selection['pin']['tooling']) ? (object) $selection['pin']['tooling'] : null;
    $recorded = $pending ?? $runtime;
    $pair = $recorded->pair ?? $boot;
    Native::require($requested === '' || $requested === $pair, 'Build needs its exact recorded tooling pair; restore the original pair');
    Native::require($runtime === null || buildSame($runtime, $recorded), 'Build and runtime tooling pins differ; retain both records');
    $initial = in_array($phase, ['bootstrap', 'recovery-reader'], true);
    Native::require($recorded !== null || $phase === 'bootstrap', 'No verified active Fight PHP tooling pair; run the verified managed setup command');
    $checkpoint = buildDigest([$recorded, $subject, (object) $pointer]);
    if ($pair !== $boot) {
        Native::require($initial, 'Build pair changed during admission; retain the build evidence');

        return Native::process([$launcher, 'run', $pair, '1', '-', __DIR__.'/native-build.php',
            $launcher, $requested, $checkpoint, ...$arguments], $root, timeout: null)[0];
    }
    Native::require($initial || $checkpoint === $phase, 'Build recovery state changed during admission');
    $advertised = runtimeUniqueJson(
        Native::run([$launcher, 'discover', $pair, '1', '-'], $root, capture: true),
        true,
        'Duplicate Fight tooling identity fields'
    );
    Native::require(is_array($advertised), 'Invalid Fight tooling identity');
    $tooling = array_intersect_key($advertised, array_flip([...TOOLING_DIGESTS, 'api', 'platform', 'php']));
    Native::require(
        runtimeTooling($tooling) && $tooling['pair'] === $pair && ($recorded === null || buildSame((object) $tooling, $recorded)),
        'Recorded provider or CLI identity changed; restore the original pair'
    );
    putenv('FIGHT_TOOLING_LAUNCHER='.$launcher);

    // A runtime pin chooses the tooling; an interrupted build must resume the application path.
    if (
        ! $full && $pending === null
        && buildPlanningOnly($root, $base === false ? 'refs/remotes/origin/develop' : $base, $head === false ? null : $head)
    ) {
        Native::require(
            $selection === runtimeSelection($root, null) && buildSame((object) $pointer, (object) buildPointer($cache)),
            'Runtime or build evidence changed during planning verification; retry from the exact checkout'
        );
        echo "Planning and whitespace passed. Application gate unaffected (not run).\n";

        return 0;
    }
    Provider::require(1, BUILD_CAPABILITIES);
    if ($sibling && $selection['current'] === null) {
        runtimePin($selection, null);
    }
    if ($sibling) {
        Native::mkdir($control);
    } else {
        runtimeAppDirectory($control);
    }
    $lock = buildLock($control.'/build.lock');
    try {
        $current = runtimeSelection($root, null);
        Native::require(
            buildSame($subject, buildSubject($current)) && $selection['pin'] === $current['pin']
            && $current['pending'] === null && $current['retiring'] === null
            && buildSame((object) $pointer, (object) buildPointer($cache)),
            'Runtime or build evidence changed during admission; retry from the exact checkout'
        );
        if ($pending !== null) {
            buildRequirePending($pointer, $evidenceRoot, $evidenceDir, $control, $subject);
        }
        $checkSubject = static function () use ($root, $subject, $current): void {
            $actual = runtimeSelection($root, null);
            Native::require(
                buildSame($subject, buildSubject($actual)) && $actual['pin'] === $current['pin']
                && $actual['pending'] === null && $actual['retiring'] === null,
                'Git or runtime identity changed during the build; retain the build evidence'
            );
        };
        putenv('FIGHT_GATE_PRODUCTION='.$production);

        return buildRun(
            $root,
            $config,
            $evidenceRoot,
            $evidenceDir,
            $cache,
            $lock,
            $pointer,
            (object) $tooling,
            $subject,
            $checkSubject,
            in_array('--force', $arguments, true)
        );
    } finally {
        if (is_resource($lock)) {
            fclose($lock);
        }
    }
}

<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\MountGuard;
use Fight\Tooling\Provider;

const FINISH_DOWN_HOOK = '{{ primary_worktree_path }}/bin/down --worktree {{ worktree_path }}';

function runtimeFinishProtect(string $main, string $path): void
{
    $parent = runtimeStat(dirname($path));
    $uid = Native::text(['id', '-u'], $main);
    [$exit, $inventory, $errors] = Native::process(['find', '-x', $path, '-print0'], $main, capture: true, timeout: 120);
    Native::require($parent !== null && $exit === 0 && $errors === '' && str_ends_with($inventory, "\0"), 'Cannot inspect filesystem protections');
    [$exit, $acls, $errors] = Native::process(['find', '-x', $path, '-acl', '-print0'], $main, capture: true, timeout: 120);
    Native::require($exit === 0 && $acls === '' && $errors === '', 'Filesystem ACL protection or unreadable path; retain it');
    $entries = explode("\0", substr($inventory, 0, -1));
    foreach ($entries as $entry) {
        $stat = runtimeStat($entry);
        Native::require($stat !== null && $stat['dev'] === $parent['dev'] && (string) $stat['uid'] === $uid
            && ($stat['mode'] & 0170000) !== 0140000, 'Nested filesystem, socket or foreign file owner; retain source and recovery state');
        Native::require(basename($entry) !== '.git' || $entry === $path.'/.git', 'Nested Git checkout retained');
    }
    foreach (array_chunk($entries, 64) as $batch) {
        $flags = Native::lines(Native::text(['stat', '-f', '%f', ...$batch], $main));
        Native::require($flags === array_fill(0, count($batch), '0'), 'Filesystem flags or unknown file protection; retain source and recovery state');
    }
}

function runtimeFinishHooks(string $main, string $context): void
{
    foreach (array_unique([$main, $context]) as $directory) {
        foreach (['pre-remove', 'post-remove'] as $phase) {
            $hooks = Native::query(['wt', 'hook', 'show', $phase, '--format=json'], $directory);
            Native::require(array_is_list($hooks) && array_all($hooks, static fn (mixed $hook): bool => is_array($hook) && $phase === 'pre-remove' && ($hook['type'] ?? null) === $phase
                && ($hook['source'] ?? null) === 'project' && ($hook['name'] ?? null) === 'runtime'
                && ($hook['template'] ?? null) === FINISH_DOWN_HOOK), 'Unqualified Worktrunk '.$phase.' hook; source retained');
        }
    }
}

function runtimeFinishIdentity(string $path, mixed $lock = null): array
{
    $info = runtimeStat($path);
    $held = $lock === null ? $info : fstat($lock);
    Native::require(
        $info !== null && $held !== false && $info['dev'] === $held['dev'] && $info['ino'] === $held['ino'],
        'Physical finish path changed: '.$path
    );

    return [$info['dev'], $info['ino']];
}

function runtimeFinishLock(string $path): mixed
{
    $lock = @fopen($path, 'rbe');
    Native::require(is_resource($lock) && flock($lock, LOCK_EX | LOCK_NB), 'Finish is already in use or cannot lock its exact path: '.$path);
    runtimeFinishIdentity($path, $lock);

    return $lock;
}

function runtimeFinishWorktrunk(string $main, string $target, string $branch, bool $live, mixed $gitLock, mixed $fileLock): string
{
    $output = tmpfile();
    Native::require(is_resource($output), 'Cannot record the native removal result');
    $descriptors = [['file', '/dev/null', 'r'], $output, STDERR, $fileLock];
    if ($gitLock !== null) {
        $descriptors[] = $gitLock;
    }
    // If this process is interrupted, the native remover keeps both locks until it exits.
    $process = proc_open(['wt', 'remove', '--foreground', '--format=json', '--yes', '--', $target], $descriptors, $pipes, $main);
    Native::require(is_resource($process), 'Cannot start the native Worktrunk remover');
    $deadline = hrtime(true) + 120_000_000_000;
    while (($status = proc_get_status($process))['running'] && hrtime(true) < $deadline) {
        usleep(10_000);
    }
    if ($status['running']) {
        proc_terminate($process, 9);
    }
    $exit = proc_close($process);
    Native::require(
        ! $status['running'] && ($status['exitcode'] === 0 || ($status['exitcode'] === -1 && $exit === 0)),
        'Worktrunk removal failed or timed out; inspect partial effects without force'
    );
    rewind($output);
    $results = json_decode(stream_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
    fclose($output);
    $actual = $results[0] ?? null;
    Native::require(
        is_array($actual) && is_array($results) && array_is_list($results) && count($results) === 1
        && ($actual['kind'] ?? null) === ($live ? 'worktree' : 'branch_only') && ($actual['branch'] ?? null) === $branch
        && array_key_exists('branch_checked_out_at', $actual) && $actual['branch_checked_out_at'] === null
        && ($live ? ($actual['path'] ?? null) === $target : (array_key_exists('detached_worktree', $actual)
        && $actual['detached_worktree'] === null && is_bool($actual['pruned'] ?? null)))
        && in_array($actual['branch_outcome'] ?? null, ['deleted', 'retained_unmerged'], true),
        'Unqualified Worktrunk removal result; inspect the actual source, ref and registration'
    );

    return $actual['branch_outcome'];
}

function runtimeFinishClear(string $directory, int $device, bool $keepLocator = false): void
{
    Native::require((runtimeStat(runtimeDirectory($directory))['dev'] ?? null) === $device, 'Generated directory changed during removal');
    foreach (new FilesystemIterator($directory) as $entry) {
        if ($keepLocator && $entry->getFilename() === 'locator.json') {
            continue;
        }
        $path = $entry->getPathname();
        $info = runtimeStat($path);
        Native::require($info !== null && $info['dev'] === $device, 'Generated path changed during removal; retain recovery state');
        if (($info['mode'] & 0170000) === 0040000) {
            runtimeFinishClear($path, $device);
        } else {
            Native::require(@unlink($path), 'Cannot remove generated file; retain recovery state');
        }
    }
    Native::require($keepLocator || @rmdir($directory), 'Cannot remove generated directory; retain recovery state');
}

function runtimeFinishRemove(string $root, array $selection, array $tooling, string $oid, string $pr, string $outcome, string $socket, string $daemon): int|string
{
    ['main' => $main, 'checkout' => $checkout, 'state' => $state, 'scratch' => $scratch, 'live' => $live] = $selection;
    $resumeFinal = $selection['final'] !== null;
    $branch = $selection['entry']['branch'] ?? $selection['locator']['branch'] ?? '';
    Native::require($branch !== '' && (! $live || ($selection['revision'] === $oid
        && ($selection['locator']['branch'] ?? $branch) === $branch)), 'Finish branch or revision changed; retain source and runtime');
    $file = $state.($resumeFinal ? '.retiring.json' : '/locator.json');
    $final = $state.'.retiring.json';
    $gitDir = $live ? runtimeDirectory(runtimeGit($checkout, '--git-dir')) : null;
    Native::require($gitDir === null || ! Native::beneath($outcome, $gitDir), 'Outcome must survive Git registration removal');
    $gitLock = $live ? runtimeFinishLock($gitDir) : null;
    $fileLock = null;
    try {
        $sourceIdentity = $live ? runtimeFinishIdentity($checkout) : null;
        $ref = 'refs/heads/'.$branch;
        $sourceCheck = static function (bool $clean = false) use ($root, $checkout, $oid, $ref, $gitDir, $gitLock, $sourceIdentity, $socket, $daemon, $main): void {
            Native::require(runtimeGit($checkout, '--git-dir') === $gitDir && runtimeFinishIdentity($checkout) === $sourceIdentity
                && runtimeGit($checkout, 'HEAD') === $oid && runtimeGit($root, $ref) === $oid, 'Source or exact ref changed before finish');
            runtimeFinishIdentity($gitDir, $gitLock);
            Native::require(MountGuard::socket($main) === $socket && runtimeDockerId($main) === $daemon, 'Docker endpoint changed; restore the original endpoint');
            Native::require(! $clean || Native::text(['git', 'status', '--porcelain', '--untracked-files=all'], $checkout) === '', 'Dirty/unique source retained');
        };
        $publication = static fn () => runtimeFinishPublication($main, $branch, $oid, $pr, $outcome, $selection);
        $publication();
        Native::require(runtimeSelection($root, $checkout, true) === $selection, 'Finish identity changed during publication proof');
        if ($live) {
            $sourceCheck();
            if ($selection['locator'] === null) {
                Native::require(
                    array_filter(runtimeGuard($selection, exact: true, imageTags: runtimeRetirementTags($root, $selection))) === [],
                    'Native runtime remains without an exact locator; retain it'
                );
            }
            if ($selection['retiring'] === null) {
                $sourceCheck();
                runtimePin($selection, $tooling, $oid);
                $selection = runtimeSelection($root, $checkout);
            }
            $exit = runtimeDown($root, $selection, $gitLock, retirementTooling: $tooling, finishCheck: $sourceCheck);
            if ($exit !== 0) {
                return $exit;
            }
            $selection = runtimeSelection($root, $checkout);
        }
        // Older installed pairs may still finish selected Docker effects, but not host removal.
        Provider::require(1, FINISH_CAPABILITIES);
        $fileLock = runtimeFinishLock($file);
        $locatorIdentity = runtimeFinishIdentity($file, $fileLock);
        $record = $selection['locator'];
        $paths = [];
        foreach (array_filter([$live ? $checkout : null, $scratch, $state, $file]) as $path) {
            $paths[$path] = runtimeStat($path) === null ? null : runtimeFinishIdentity($path);
        }
        $pathCheck = static function () use ($paths): void {
            foreach ($paths as $path => $identity) {
                Native::require(
                    (runtimeStat($path) === null ? null : runtimeFinishIdentity($path)) === $identity,
                    'Protected source or runtime path changed; retain recovery state'
                );
            }
        };
        $absent = static function () use ($root, $checkout, $main, $socket, $daemon, $fileLock, $locatorIdentity, &$file, $record): array {
            $actual = runtimeSelection($root, $checkout, true);
            Native::require($actual['locator'] === $record && runtimeFinishIdentity($file, $fileLock) === $locatorIdentity
                && MountGuard::socket($main) === $socket && runtimeDockerId($main) === $daemon, 'Finish identity or Docker endpoint changed; retain recovery state');
            Native::require(
                array_filter(runtimeGuard($actual, exact: true, imageTags: runtimeRetirementTags($root, $actual))) === [],
                'Selected Docker resources reappeared; retain recovery state for separate teardown'
            );

            return $actual;
        };
        $guard = static function (array $protected, Closure $check) use ($main): void {
            MountGuard::check($main, array_values($protected), static function () use ($main, $protected, $check): void {
                $uid = (int) Native::text(['id', '-u'], $main);
                foreach ($protected as $path) {
                    runtimeFinishProtect($main, $path);
                    runtimeFinishReaders($main, $path, $uid);
                }
                $check();
            });
        };
        $branchOutcome = $live ? null : runtimeFinishBranch($main, $branch, $oid);
        if ($live || (! $resumeFinal && $branchOutcome === 'retained_unmerged')) {
            $verifySource = static function () use ($live, $sourceCheck, $absent, $selection, $pathCheck, $branch, $oid, $main): void {
                Native::require($absent() === $selection, 'Finish subject changed before Worktrunk removal');
                $pathCheck();
                if ($live) {
                    $sourceCheck(true);
                } else {
                    Native::require(runtimeFinishBranch($main, $branch, $oid) === 'retained_unmerged', 'Exact surviving ref changed');
                }
            };
            $help = Native::text(['wt', 'remove', '--help'], $main);
            Native::require(
                array_all(['--foreground', '--format', '--yes'], static fn (string $flag): bool => str_contains($help, $flag)),
                'Installed Worktrunk lacks qualified noninteractive removal support'
            );
            $publication();
            $verifySource();
            $guard(array_keys(array_filter($paths)), static function () use ($verifySource, $main, $live, $checkout): void {
                runtimeFinishHooks($main, $live ? $checkout : $main);
                $verifySource();
            });
            Native::require(runtimeSelection($root, $checkout, true) === $selection, 'Finish subject changed at Worktrunk removal');
            $pathCheck();
            if ($live) {
                $sourceCheck(true);
            } else {
                Native::require(runtimeFinishBranch($main, $branch, $oid) === 'retained_unmerged', 'Exact surviving ref changed');
            }
            $branchOutcome = runtimeFinishWorktrunk($main, $live ? $checkout : $branch, $branch, $live, $gitLock, $fileLock);
        }
        $post = static function () use ($absent, $main, $branch, $oid, $branchOutcome): void {
            Native::require(
                ! $absent()['live'] && runtimeFinishBranch($main, $branch, $oid) === ($branchOutcome === 'retained_unmerged' ? 'retained_unmerged' : 'already_absent'),
                'Worktrunk source, registration or ref postcondition changed; retain recovery state'
            );
        };
        $post();
        $publication();
        foreach (array_filter([$scratch, $state]) as $directory) {
            $info = runtimeStat($directory);
            Native::require(
                ($info === null ? null : [$info['dev'], $info['ino']]) === $paths[$directory],
                'Generated directory changed after Git removal; retain recovery state'
            );
            if ($info === null) {
                continue;
            }
            $guard([$directory, $file], $post);
            Native::require(runtimeFinishIdentity($directory) === [$info['dev'], $info['ino']], 'Generated directory changed before removal');
            if ($directory === $scratch) {
                runtimeFinishClear($directory, $info['dev']);

                continue;
            }
            if (! $resumeFinal) {
                runtimeFinishClear($state, $info['dev'], keepLocator: true);
                $post();
                Native::require(runtimeStat($final) === null, 'Final recovery file already exists; retain both paths');
                Native::run(['mv', '-n', $file, $final], $main, capture: true);
                Native::require(
                    runtimeStat($file) === null && runtimeFinishIdentity($final, $fileLock) === $locatorIdentity,
                    'Final recovery move incomplete; inspect both paths'
                );
                $file = $final;
                $guard([$state, $file], $post);
            }
            Native::require(
                runtimeFinishIdentity($state) === [$info['dev'], $info['ino']] && @rmdir($state),
                'Cannot remove the exact empty runtime directory; retain the final locator'
            );
        }
        $post();
    } finally {
        if (is_resource($fileLock)) {
            fclose($fileLock);
        }
        if (is_resource($gitLock)) {
            fclose($gitLock);
        }
    }

    return $branchOutcome;
}

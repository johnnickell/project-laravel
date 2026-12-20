<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\MountGuard;
use Fight\Tooling\Provider;

const FINISH_CAPABILITIES = ['retirement', 'consumer-recheck', 'configured-mounts', 'protected-files'];

function runtimeFinishRequireHost(): void
{
    Native::require(
        in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true),
        'Guarded host removal requires macOS or Linux; retain source, Git and recovery state'
    );
}

function runtimeFinishPublication(string $main, string $branch, string $oid, string $pr, string $outcome, array $selection): void
{
    $info = runtimeStat($outcome);
    $disposable = array_filter([$selection['checkout'], $selection['state'], $selection['scratch'], $selection['state'].'.retiring.json']);
    Native::require(
        $info !== null && ($info['mode'] & 0170000) === 0100000 && realpath($outcome) === $outcome
        && ! array_any($disposable, static fn (string $path): bool => Native::beneath($outcome, $path)),
        'Use an exact durable outcome outside disposable source and runtime'
    );
    $origin = Native::text(['git', 'remote', 'get-url', 'origin'], $main);
    Native::require(
        preg_match('~^(?:git@github\.com:|https://github\.com/)([a-zA-Z0-9_.-]+/[a-zA-Z0-9_.-]+?)(?:\.git)?$~D', $origin, $match) === 1
        && preg_match('~^https://github\.com/'.preg_quote($match[1], '~').'/pull/[1-9][0-9]*$~D', $pr) === 1,
        'Exact origin-owned GitHub PR required'
    );
    $proof = Native::query(['gh', 'pr', 'view', $pr, '--json',
        'url,state,isDraft,isCrossRepository,headRefName,headRefOid,baseRefName,mergedAt,mergeCommit'], $main);
    Native::require(
        ($proof['url'] ?? null) === $pr && ($proof['headRefOid'] ?? null) === $oid
        && ($proof['headRefName'] ?? null) === $branch && ($proof['baseRefName'] ?? null) === 'develop'
        && ($proof['isCrossRepository'] ?? null) === false && ($proof['isDraft'] ?? null) === false,
        'Live PR repository/base/head or ready state mismatch'
    );
    if (($proof['state'] ?? null) === 'OPEN') {
        $ref = 'refs/heads/'.$branch;
        Native::require(
            Native::text(['git', 'ls-remote', '--exit-code', 'origin', $ref], $main) === $oid."\t".$ref,
            'Published source unavailable or changed'
        );

        return;
    }
    $merge = $proof['mergeCommit']['oid'] ?? null;
    Native::require(
        ($proof['state'] ?? null) === 'MERGED' && is_string($proof['mergedAt'] ?? null) && $proof['mergedAt'] !== '' && runtimeOid($merge),
        'PR not delivered; preserve recovery state'
    );
    Native::run(['git', 'merge-base', '--is-ancestor', $merge, 'refs/remotes/origin/develop'], $main, capture: true);
}

function runtimeFinishReaders(string $main, string $path, int $uid): void
{
    $linux = PHP_OS_FAMILY === 'Linux';
    if ($linux) {
        runtimeFinishLinuxReaders($main, $path);
    }
    // Exclude this process's read-only locator lock, not other host readers.
    [$exit, $output, $errors] = Native::process(
        ['lsof', '-nP', '-Fpuaftn', '-a', '-p', '^'.getmypid(), ...(is_dir($path) ? ['+D', $path] : ['--', $path])],
        $main,
        capture: true,
        timeout: 60
    );
    Native::require(in_array($exit, [0, 1], true) && trim($errors) === '', 'Host reader visibility unavailable; retain source and recovery state');
    if (trim($output) === '') {
        return;
    }
    Native::require(! $linux, 'Active or unknown Linux host reader; retain source and recovery state');
    $process = [];
    $records = [];
    $index = null;
    foreach (Native::lines(trim($output)) as $line) {
        $key = $line[0] ?? '';
        $value = substr($line, 1);
        if ($key === 'p') {
            $process = ['pid' => $value];
            $index = null;
        } elseif ($key === 'u') {
            $process['uid'] = $value;
        } elseif ($key === 'f') {
            $index = count($records);
            $records[] = $process + ['fd' => $value];
        } elseif ($index !== null && in_array($key, ['a', 't'], true)) {
            $records[$index][$key] = $value;
        }
    }
    Native::require($records !== [], 'Host reader visibility unavailable; retain source and recovery state');
    $qualified = [];
    foreach ($records as $record) {
        $pid = $record['pid'] ?? '';
        Native::require(ctype_digit($pid) && ($record['uid'] ?? null) === (string) $uid
            && ctype_digit(ltrim($record['fd'], '*')) && ($record['a'] ?? null) === 'r'
            && in_array($record['t'] ?? null, ['REG', 'DIR'], true), 'Active or unknown host reader; retain source and recovery state');
        if (! isset($qualified[$pid])) {
            $disk = getenv('HOME').'/Library/Containers/com.docker.docker/Data/vms/0/data/Docker.raw';
            $vm = '/System/Library/Frameworks/Virtualization.framework/Versions/A/XPCServices/com.apple.Virtualization.VirtualMachine.xpc/Contents/MacOS/com.apple.Virtualization.VirtualMachine';
            Native::require(
                Native::text(['ps', '-p', $pid, '-o', 'comm='], $main) === $vm && is_file($disk)
                && in_array('n'.$disk, Native::lines(Native::text(['lsof', '-nP', '-p', $pid, '-Fn'], $main)), true),
                'Host reader is not qualified Docker file sharing'
            );
            $qualified[$pid] = true;
        }
    }
}

function runtimeFinishBranch(string $main, string $branch, string $oid): string
{
    Native::require(
        ! array_any(Native::registrations($main), static fn (array $entry): bool => $entry['branch'] === $branch),
        'Surviving ref is checked out elsewhere; retain recovery state'
    );
    $ref = 'refs/heads/'.$branch;
    foreach (Native::lines(Native::text(['git', 'for-each-ref', '--format=%(refname) %(objectname)', $ref], $main)) as $row) {
        [$name, $revision] = explode(' ', $row, 2);
        if ($name === $ref) {
            Native::require($revision === $oid, 'Exact surviving ref changed; retain recovery state');

            return 'retained_unmerged';
        }
    }

    return 'already_absent';
}

function runtimeFinish(string $root, string $launcher, string $requested, string $phase, array $arguments, array $options, array $forward): int
{
    $checkout = $options['--worktree'] ?? '';
    $oid = $options['--published-oid'] ?? '';
    $outcome = $options['--outcome'] ?? '';
    $pr = $options['--pr'] ?? '';
    Native::require(
        $forward === [] && str_starts_with($checkout, '/') && runtimeOid($oid) && str_starts_with($outcome, '/') && $pr !== '',
        'finish requires the absolute --worktree and --outcome paths, full --published-oid and --pr'
    );
    $selection = runtimeSelection($root, $checkout, true);
    ['main' => $main, 'state' => $state, 'project' => $project, 'final' => $final, 'locator' => $locator] = $selection;
    Native::require(
        $root === $main && $selection['checkout'] === $checkout && $selection['isolated'] && ! Native::beneath($main, $checkout),
        'Run finish from the canonical Git checkout with the exact disposable absolute path'
    );
    Native::require(
        $selection['pending'] === null || isset($selection['pending']['finish']),
        'Docker-only retirement is pending; resume with down --worktree PATH --retire'
    );
    Native::require(
        $selection['retiring'] === null || ($selection['pin'] !== null && $selection['retiring'] === $oid),
        'Finish receipt lacks the original managed pair or revision; retain recovery state'
    );
    Native::require(
        ! $selection['live'] || $selection['revision'] === $oid,
        'Published revision does not match the current checkout HEAD; retain source and runtime'
    );
    $branchEffect = null;
    $started = $locator !== null || $selection['live'];
    $tooling = $started ? runtimeLease($root, $launcher, $requested, $phase, $selection, $arguments) : null;
    Provider::require(1, RUNTIME_CAPABILITIES);
    $socket = MountGuard::socket($main);
    $daemon = runtimeDockerId($main);
    if ($started) {
        require_once __DIR__.'/native-finish-removal.php';
        if ($selection['live'] || runtimeStat($state) !== null) {
            $branchEffect = runtimeFinishRemove($root, $selection, $tooling, $oid, $pr, $outcome, $socket, $daemon);
            if (is_int($branchEffect)) {
                return $branchEffect;
            }
            $selection = runtimeSelection($root, $checkout, true);
            $final = $selection['final'];
            Native::require($final !== null, 'Final recovery file missing after removal; inspect the partial effects');
        }
    }
    if ($final !== null) {
        Native::require(
            $selection['pin'] !== null && $selection['retiring'] === $oid && $final['branch'] !== '',
            'Final locator lacks the original managed pair, branch or finish revision; retain recovery state'
        );
        runtimeFinishRequireHost();
        Provider::require(1, FINISH_CAPABILITIES);
    }
    $check = static function () use ($root, $main, $checkout, $state, $selection, $socket, $daemon): void {
        Native::require(
            array_filter(runtimeGuard($selection, exact: true, imageTags: runtimeRetirementTags($root, $selection))) === [],
            'Selected Docker resources remain; retain recovery state for separate teardown'
        );
        Native::require(
            MountGuard::socket($main) === $socket && runtimeDockerId($main) === $daemon
            && runtimeSelection($root, $checkout, true) === $selection && runtimeStat($state) === null,
            'Docker endpoint or finish identity changed; retain recovery state'
        );
    };
    $check();
    $result = [
        'project'             => $project,
        'eligible_closeout'   => $locator !== null,
        'source_absent'       => true,
        'registration_absent' => true,
        'runtime_absent'      => true,
        'config_absent'       => true
    ];
    if ($final === null) {
        echo Native::json($result + ['already_absent' => true, 'branch_outcome' => 'not_observed']), "\n";

        return 0;
    }

    $file = $state.'.retiring.json';
    $original = runtimeStat($file);
    Native::require($original !== null && ($original['mode'] & 0170000) === 0100000, 'Final locator changed before locking');
    $lock = @fopen($file, 'rbe');
    Native::require(is_resource($lock), 'Cannot open the exact final locator');
    try {
        Native::require(flock($lock, LOCK_EX | LOCK_NB), 'Final locator is already in use; retry after the owner exits');
        $same = static function () use ($file, $lock, $original, $final, $state, $main, $checkout, $project): void {
            $actual = runtimeStat($file);
            $held = fstat($lock);
            $identity = ['dev', 'ino', 'uid', 'gid', 'mode', 'nlink', 'size', 'ctime', 'mtime'];
            Native::require(
                $held !== false && $actual !== null
                && array_all($identity, static fn (string $key): bool => $original[$key] === $actual[$key] && $actual[$key] === $held[$key])
                && runtimeLocator($file, $state, $main, $checkout, $project, true) === $final,
                'Final locator changed; retain recovery state'
            );
        };
        $same();
        $branch = $final['branch'];
        $branchOutcome = runtimeFinishBranch($main, $branch, $oid);
        runtimeFinishPublication($main, $branch, $oid, $pr, $outcome, $selection);
        MountGuard::check($main, [$file], static function () use ($main, $file, $original, $check): void {
            runtimeFinishProtect($main, $file);
            runtimeFinishReaders($main, $file, $original['uid']);
            $check();
        });
        Native::require(
            runtimeStat($state) === null && runtimeFinishBranch($main, $branch, $oid) === $branchOutcome,
            'Runtime directory or surviving ref changed; retain recovery state'
        );
        $same();
        Native::require(
            $original['nlink'] === 1 && @unlink($file) && runtimeStat($file) === null,
            'Cannot remove the exact single-link final locator; inspect recovery state'
        );
    } finally {
        fclose($lock);
    }
    echo Native::json($result + [
        'ref'            => 'refs/heads/'.$branch,
        'branch_outcome' => $branchEffect ?? $branchOutcome,
        'retained_oid'   => $branchOutcome === 'retained_unmerged' ? $oid : null
    ]), "\n";

    return 0;
}

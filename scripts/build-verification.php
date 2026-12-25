<?php

declare(strict_types=1);

use Fight\Tooling\Provider;
use Fight\Tooling\VerificationSelection;

require getenv('FIGHT_PHP_TOOLING').'/bootstrap.php';

$planningIndex = [
    'planning/README.md', 'planning/ROADMAP.md', 'planning/tasks/BOARD.md',
    'planning/tasks/README.md', 'planning/tickets/README.md', 'planning/epics/README.md',
    'planning/specs/README.md', 'planning/wayfinder/README.md'
];
$planningRecord = <<<'REGEX'
    ~\Aplanning/(?:
        tasks/(?:archive/)?[0-9]{5}-TASK | tickets/(?:archive/)?[0-9]{5}-TICKET |
        epics/(?:archive/)?[0-9]{5}-EPIC | specs/(?:archive/)?[0-9]{5}-PRD |
        wayfinder/tickets/(?:archive/)?WF-[0-9]{3}-[a-z0-9-]+
    )\.md\z~x
    REGEX;
$planningPath = static fn (string $path): bool => in_array($path, $planningIndex, true)
    || preg_match($planningRecord, $path) === 1;

try {
    Provider::require(1, ['verification-selection']);
    $arguments = array_slice($argv, 1);
    if ($arguments !== [] && $arguments !== ['--full']) {
        fwrite(STDERR, "Usage: ./bin/build [--full]\n");
        exit(2);
    }
    $base = getenv('FIGHT_VERIFY_BASE') ?: 'refs/remotes/origin/develop';
    $head = getenv('FIGHT_VERIFY_HEAD');
    $head = $head === false ? null : $head;
    if (getenv('GITHUB_ACTIONS') === 'true' && $head === null) {
        throw new RuntimeException('Hosted verification requires FIGHT_VERIFY_HEAD.');
    }
    $exactHead = $head === null || (
        preg_match('/\A[0-9a-f]{40}\z/', $head) === 1 && VerificationSelection::commit('HEAD') === $head
        && VerificationSelection::git(['status', '--porcelain=v1', '--untracked-files=all']) === ''
    );
    if (! $exactHead) {
        throw new RuntimeException('Hosted verification requires the exact clean candidate.');
    }
    $report = VerificationSelection::report(
        $base,
        $head,
        ['planning', 'application'],
        static fn (string $path): array => $planningPath($path) ? ['planning'] : ['planning', 'application'],
        $planningPath
    );
    $comparison = $report['comparison_base'];
    $candidate = $report['candidate'];
    if ($comparison !== null && $candidate !== null) {
        fwrite(STDOUT, 'Verification comparison: '.$comparison.'..'.$candidate."\n");
        if (! VerificationSelection::whitespace($comparison, $candidate, pending: $head === null)) {
            throw new RuntimeException('Verification whitespace check failed.');
        }
    } else {
        fwrite(STDOUT, 'Unproved comparison; selecting the application gate. '.($report['fallback'] ?? '')."\n");
    }
    passthru('./bin/planning-check', $status);
    if ($status !== 0) {
        exit($status);
    }
    if ($arguments === [] && $report['planning_only']) {
        echo "Planning and whitespace passed. Application gate unaffected (not run).\n";
        exit(0);
    }
    echo "Running the Laravel application gate fresh.\n";
    passthru('sh scripts/run-application-gate', $status);
    exit($status);
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}

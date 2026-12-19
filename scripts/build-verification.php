<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\Provider;
use Fight\Tooling\VerificationSelection;

function buildPlanningPath(string $path): bool
{
    return in_array($path, [
        'planning/README.md', 'planning/ROADMAP.md', 'planning/tasks/BOARD.md',
        'planning/tasks/README.md', 'planning/tickets/README.md', 'planning/epics/README.md',
        'planning/specs/README.md', 'planning/wayfinder/README.md'
    ], true) || preg_match(<<<'REGEX'
        ~\Aplanning/(?:
            tasks/(?:archive/)?[0-9]{5}-TASK | tickets/(?:archive/)?[0-9]{5}-TICKET |
            epics/(?:archive/)?[0-9]{5}-EPIC | specs/(?:archive/)?[0-9]{5}-PRD |
            wayfinder/tickets/(?:archive/)?WF-[0-9]{3}-[a-z0-9-]+
        )\.md\z~x
        REGEX, $path) === 1;
}

function buildPlanningOnly(string $root, string $base, ?string $head): bool
{
    try {
        Provider::require(1, ['verification-selection']);
    } catch (RuntimeException) {
        echo "Verification: installed tooling has no verification-selection capability; selecting the application gate\n";

        return false;
    }
    if ($head !== null) {
        Native::require(
            preg_match('/\A[0-9a-f]{40}\z/', $head) === 1 && VerificationSelection::commit('HEAD') === $head
            && VerificationSelection::git(['status', '--porcelain=v1', '--untracked-files=all']) === '',
            'Hosted verification requires the exact clean candidate'
        );
    }
    $report = VerificationSelection::report(
        $base,
        $head,
        ['planning', 'application'],
        static fn (string $path, bool $mayDisappear): array => buildPlanningPath($path) ? ['planning'] : ['planning', 'application'],
        buildPlanningPath(...)
    );
    if ($report['planning_only'] !== true) {
        echo 'Verification: selecting the application gate. '.($report['fallback'] ?? 'No planning-only comparison.')."\n";

        return false;
    }
    $comparison = $report['comparison_base'];
    $candidate = $report['candidate'];
    echo 'Verification comparison: '.$comparison.'..'.$candidate."\n";
    Native::require(VerificationSelection::whitespace($comparison, $candidate, pending: $head === null), 'Planning whitespace check failed');
    $planning = buildTree($root.'/planning');
    Native::run([$root.'/bin/planning-check'], $root);
    Native::require(
        $planning === buildTree($root.'/planning') && VerificationSelection::commit('HEAD') === $candidate,
        'Planning or candidate changed during validation'
    );
    echo "Planning and whitespace passed. Application gate unaffected (not run).\n";

    return true;
}

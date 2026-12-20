<?php

declare(strict_types=1);

namespace LaravelTooling;

use Fight\Runtime\Native;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Validates Laravel planning records and maintains their generated Markdown views
 */
final readonly class PlanningPortfolio
{
    public const array KINDS = ['epics' => 'EPIC', 'tickets' => 'TICKET', 'tasks' => 'TASK', 'specs' => 'PRD'];
    public const array TERMINAL = ['done', 'wontfix'];

    private const array ACCEPTED = ['ready-for-agent', 'in-progress'];
    private const array SECTIONS = [
        'in-progress'     => 'Active Work',
        'needs-info'      => 'Needs Info',
        'ready-for-human' => 'Human Action',
        'needs-triage'    => 'Needs Triage',
        'done'            => 'Recently Done',
        'wontfix'         => 'Recently Done'
    ];

    /**
     * Constructs PlanningPortfolio
     */
    public function __construct(private string $root)
    {
    }

    /**
     * Lists Markdown paths in stable order beneath a directory
     *
     * @return list<string>
     */
    public static function markdown(string $directory): array
    {
        $paths = [];
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            if ($entry->isFile() && str_ends_with($entry->getFilename(), '.md')) {
                $paths[] = $entry->getPathname();
            }
        }
        sort($paths, SORT_STRING);

        return $paths;
    }

    /**
     * Reads Markdown with normalized line endings
     */
    public static function read(string $path): string
    {
        return str_replace(["\r\n", "\r"], "\n", Native::read($path));
    }

    /**
     * Resolves a link target relative to its containing directory
     */
    public static function relative(string $path, string $directory): string
    {
        $target = explode('/', trim($path, '/'));
        $base = explode('/', trim($directory, '/'));
        $length = min(count($target), count($base));
        for ($offset = 0; $offset < $length && $target[$offset] === $base[$offset]; $offset++) {
        }
        $suffix = implode('/', array_slice($target, $offset));

        $relative = rtrim(str_repeat('../', count($base) - $offset).$suffix, '/');

        return $relative === '' ? '.' : $relative;
    }

    /**
     * Rewrites an existing Markdown file after checking it is not aliased
     */
    public static function write(string $path, string $text, string $root): void
    {
        clearstatcache(true);
        Native::require(
            Native::beneath($path, $root) && realpath($path) === $path && is_file($path)
            && (@stat($path)['nlink'] ?? 0) === 1,
            'Cannot write aliased or missing Markdown: '.$path
        );
        Native::require(@file_put_contents($path, $text) === strlen($text), 'Cannot write '.$path);
    }

    /**
     * Loads planning records by ID and collects record errors
     *
     * @return array<string, array{string, array<string, string>}>
     */
    public function records(array &$errors): array
    {
        $records = [];
        foreach (self::KINDS as $directory => $kind) {
            foreach (self::markdown($this->root.'/planning/'.$directory) as $path) {
                if (str_starts_with(basename($path), '_') || ! str_ends_with($path, '-'.$kind.'.md')) {
                    continue;
                }
                $label = self::relative($path, $this->root);
                try {
                    $fields = self::frontmatter(self::read($path));
                } catch (RuntimeException $error) {
                    $errors[] = "$label: ".$error->getMessage();

                    continue;
                }
                $id = $fields['id'] ?? '';
                if (! preg_match('~^'.$kind.'-\d{5}$~D', $id)) {
                    $errors[] = "$label: invalid id '$id'";

                    continue;
                }
                if (basename($path) !== substr($id, strlen($kind) + 1)."-$kind.md") {
                    $errors[] = "$label: filename does not match $id";
                }
                if (isset($records[$id])) {
                    $errors[] = "duplicate id: $id";

                    continue;
                }
                foreach (['title', 'status'] as $required) {
                    if (($fields[$required] ?? '') === '') {
                        $errors[] = "$label: missing $required";
                    }
                }
                $status = $fields['status'] ?? '';
                if ($status !== 'ready-for-agent' && ! isset(self::SECTIONS[$status])) {
                    $errors[] = "$label: invalid status '$status'";
                }
                if ($kind === 'EPIC' && ($fields['target'] ?? '') === '') {
                    $errors[] = "$label: missing target (use TBD until selected)";
                }
                $records[$id] = [$path, $fields];
            }
        }

        return $records;
    }

    /**
     * Checks planning offline and refreshes generated views only when requested
     */
    public function run(bool $write): int
    {
        $errors = [];
        $records = $this->records($errors);
        $this->validateRecords($records, $errors);
        $this->validateLinks($errors);
        [$ignoreStatus] = Native::process(
            ['git', '-c', 'safe.directory='.$this->root, 'check-ignore', '-q', '.runs/planning-check'],
            $this->root,
            capture: true
        );
        if ($ignoreStatus !== 0) {
            $errors[] = '.runs/ must be gitignored';
        }
        if ($errors === []) {
            foreach ($records as $id => [, $fields]) {
                if (str_starts_with($id, 'TASK-') && $fields['status'] === 'in-progress' && ($waiting = self::waiting($fields, $records)) !== []) {
                    $errors[] = "$id: active TASK has unmet prerequisites: ".implode(', ', $waiting);
                }
            }
        }
        if ($errors === []) {
            $this->refresh($records, $write, $errors);
        }
        if ($errors !== []) {
            echo "Planning validation failed:\n- ".implode("\n- ", $errors)."\n";

            return 1;
        }
        $active = count(array_filter($records, static fn (array $record): bool => ! in_array($record[1]['status'], self::TERMINAL, true)));
        printf("Local planning validation passed (offline): %d records, %d active\n", count($records), $active);

        return 0;
    }

    /** @return array<string, string> */
    private static function frontmatter(string $text): array
    {
        if (! preg_match('~\A---\n(.*?)\n---(?:\n|$)~s', $text, $match)) {
            throw new RuntimeException('missing or unclosed frontmatter');
        }
        $fields = [];
        foreach (explode("\n", $match[1]) as $line) {
            $parts = explode(':', $line, 2);
            $key = trim($parts[0]);
            if (count($parts) !== 2 || ! preg_match('~^[a-z_]+$~D', $key) || isset($fields[$key])) {
                throw new RuntimeException('invalid or duplicate frontmatter field: '.$line);
            }
            $fields[$key] = trim($parts[1]);
        }

        return $fields;
    }

    private static function blockers(array $fields): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $fields['blocked_by'] ?? '')), static fn (string $id): bool => $id !== ''));
    }

    private static function parents(array $fields): array
    {
        return array_intersect_key($fields, array_flip(['epic', 'ticket', 'prd']));
    }

    private static function openBlockers(array $fields, array $records): array
    {
        return array_values(array_filter(self::blockers($fields), static fn (string $id): bool => ! in_array($records[$id][1]['status'], self::TERMINAL, true)));
    }

    private static function waiting(array $fields, array $records): array
    {
        $reasons = self::openBlockers($fields, $records);
        $ticket = $fields['ticket'] ?? '';
        if ($ticket === '') {
            return $reasons;
        }
        foreach ([$ticket, $records[$ticket][1]['epic']] as $parent) {
            $status = $records[$parent][1]['status'];
            if (! in_array($status, self::ACCEPTED, true)) {
                $reasons[] = "$parent ($status)";
            }
        }

        return [...$reasons, ...self::openBlockers($records[$ticket][1], $records)];
    }

    private static function cell(string $value): string
    {
        return $value === '' ? '—' : str_replace(['|', "\n"], ['\\|', ' '], $value);
    }

    private static function link(string $id, string $view, array $records): string
    {
        return "[$id](".self::relative($records[$id][0], dirname($view)).')';
    }

    private static function row(array $cells): string
    {
        return '| '.implode(' | ', $cells).' |';
    }

    private static function table(array $ids, string $view, array $records): string
    {
        if ($ids === []) {
            return 'None.';
        }
        $link = static fn (string $id): string => self::link($id, $view, $records);
        $lines = ['| ID | Title | Status | Parent | Blocked by |', '| --- | --- | --- | --- | --- |'];
        foreach ($ids as $id) {
            $fields = $records[$id][1];
            $parentIds = array_filter([$fields['epic'] ?? '', $fields['ticket'] ?? '', $fields['prd'] ?? '']);
            $lines[] = self::row([
                $link($id), self::cell($fields['title']), $fields['status'], self::cell(implode(', ', array_map($link, $parentIds))),
                self::cell(implode(', ', array_map($link, self::blockers($fields))))
            ]);
        }

        return implode("\n", $lines);
    }

    private static function routing(string $view, array $records, array $groups): string
    {
        $selected = ['Human Action' => $groups['Human Action'], 'Needs Info' => $groups['Needs Info']];
        if ($groups['Active Work'] !== []) {
            $selected['Active Work'] = $groups['Active Work'];
        } elseif ($groups['Ready Frontier'] !== []) {
            $selected['Ready Frontier'] = array_slice($groups['Ready Frontier'], 0, 1);
        } else {
            foreach (['Needs Triage', 'Waiting'] as $section) {
                $selected[$section] = array_slice($groups[$section], 0, 1);
            }
        }
        $lines = ['| Route | TASK | Title | Status | Readiness |', '| --- | --- | --- | --- | --- |'];
        foreach ($selected as $section => $ids) {
            foreach ($ids as $id) {
                $fields = $records[$id][1];
                $lines[] = self::row([$section, self::link($id, $view, $records), self::cell($fields['title']), $fields['status'], self::cell(implode(', ', self::waiting($fields, $records)))]);
            }
        }
        if (count($lines) === 2) {
            $lines[] = '| None | — | — | — | — |';
        }
        if ($groups['Active Work'] === [] && $groups['Ready Frontier'] === []) {
            $lines[] = '';
            $lines[] = 'No TASK is currently executable; unresolved planning or human decisions may remain.';
        }

        return implode("\n", $lines);
    }

    private static function board(string $view, array $records, array $groups): string
    {
        $sections = [];
        foreach ($groups as $section => $ids) {
            $lines = ["## $section", ''];
            if ($ids === []) {
                $lines[] = 'No TASKs.';
            } else {
                $lines[] = '| Order | TASK | Title | Parent TICKET | Status | Blocked by / readiness | PR |';
                $lines[] = '| --- | --- | --- | --- | --- | --- | --- |';
            }
            foreach ($ids as $id) {
                $fields = $records[$id][1];
                $dependencies = implode(', ', array_map(static fn (string $blocker): string => self::link($blocker, $view, $records), self::blockers($fields)));
                $waiting = in_array($fields['status'], self::TERMINAL, true) ? [] : self::waiting($fields, $records);
                $parent = ($fields['ticket'] ?? '') === '' ? '—' : self::link($fields['ticket'], $view, $records);
                $readiness = implode('; ', array_filter([$dependencies, implode(', ', $waiting)]));
                $lines[] = self::row([
                    self::cell($fields['order'] ?? ''), self::link($id, $view, $records), self::cell($fields['title']), $parent,
                    $fields['status'], self::cell($readiness), self::cell($fields['pr'] ?? '')
                ]);
            }
            $sections[] = implode("\n", $lines);
        }

        return implode("\n\n", $sections);
    }

    private static function children(array $records, string $parent, string $field, string $kind): array
    {
        return array_keys(array_filter($records, static fn (array $record, string $id): bool => str_starts_with($id, $kind.'-') && ($record[1][$field] ?? '') === $parent, ARRAY_FILTER_USE_BOTH));
    }

    private function isLive(string $path): bool
    {
        return ! in_array('archive', explode('/', substr($path, strlen($this->root) + 1)), true);
    }

    private function validateRecords(array $records, array &$errors): void
    {
        foreach ($records as $id => [$path, $fields]) {
            $label = self::relative($path, $this->root);
            $prefix = explode('-', $id)[0];
            $kind = $fields['kind'] ?? 'feature';
            $requiredParent = match (true) {
                $prefix === 'TICKET'                => 'epic',
                $prefix === 'TASK' && $kind !== 'bug' => 'ticket',
                default                             => ''
            };
            $allowedParents = match ($prefix) {
                'TASK'   => ['ticket'],
                'TICKET' => ['epic', 'prd'],
                'PRD'    => ['epic'],
                default  => []
            };
            if ($prefix === 'TASK') {
                if (! in_array($kind, ['feature', 'bug'], true)) {
                    $errors[] = "$label: kind must be feature or bug";
                }
                if ($kind === 'bug' && ! isset($fields['ticket'])) {
                    $errors[] = "$label: standalone bug requires an explicit empty ticket field";
                }
                $order = $fields['order'] ?? '';
                if ($order !== '' && ! preg_match('~^[1-9]\d*$~D', $order)) {
                    $errors[] = "$label: order must be a positive integer";
                }
                $url = $fields['pr'] ?? '';
                if ($url !== '') {
                    $parts = parse_url($url);
                    if (
                        ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === ''
                        || trim($parts['path'] ?? '', '/') === ''
                    ) {
                        $errors[] = "$label: pr must be a full URL";
                    }
                }
            }
            if ($requiredParent !== '' && ($fields[$requiredParent] ?? '') === '') {
                $errors[] = "$label: missing $requiredParent parent";
            }
            foreach (['epic', 'ticket', 'prd'] as $field) {
                $parent = $fields[$field] ?? '';
                if ($parent === '') {
                    continue;
                }
                if (! in_array($field, $allowedParents, true)) {
                    $errors[] = "$label: $field is not a parent at this level";
                }
                if (! isset($records[$parent]) || ! str_starts_with($parent, strtoupper($field).'-')) {
                    $errors[] = "$label: invalid $field parent $parent";
                }
            }
            $terminal = in_array($fields['status'] ?? '', self::TERMINAL, true);
            $blockers = self::blockers($fields);
            if (count(array_unique($blockers)) !== count($blockers)) {
                $errors[] = "$label: duplicate blocker";
            }
            foreach ($blockers as $blocker) {
                if (! in_array($prefix, ['TASK', 'TICKET'], true) || ! preg_match('~^'.$prefix.'-\d{5}$~D', $blocker)) {
                    $errors[] = "$label: blocker must be a same-level TICKET or TASK: $blocker";
                } elseif (! isset($records[$blocker])) {
                    $errors[] = "$label: unknown blocker $blocker";
                } elseif (($fields['status'] ?? '') === 'done' && ! in_array($records[$blocker][1]['status'] ?? '', self::TERMINAL, true)) {
                    $errors[] = "$label: done record has unfinished blocker $blocker";
                }
            }
            if ($terminal) {
                $unfinished = [];
                foreach ($records as $child => [, $childFields]) {
                    if (in_array($id, self::parents($childFields), true) && ! in_array($childFields['status'] ?? '', self::TERMINAL, true)) {
                        $unfinished[] = $child;
                    }
                }
                if ($unfinished !== []) {
                    $errors[] = "$label: terminal parent has unfinished children: ".implode(', ', $unfinished);
                }
            }
        }
        $visiting = $visited = [];
        $visit = function (string $id) use (&$visit, &$visiting, &$visited, &$errors, $records): void {
            if (isset($visiting[$id])) {
                $errors[] = "dependency cycle at $id";
            } elseif (! isset($visited[$id]) && isset($records[$id])) {
                $visiting[$id] = true;
                foreach (self::blockers($records[$id][1]) as $blocker) {
                    $visit($blocker);
                }
                unset($visiting[$id]);
                $visited[$id] = true;
            }
        };
        foreach (array_keys($records) as $id) {
            $visit($id);
        }
    }

    private function validateLinks(array &$errors): void
    {
        foreach (self::markdown($this->root.'/planning') as $path) {
            if (str_starts_with(basename($path), '_')) {
                continue;
            }
            preg_match_all('~!?\[[^\]]*\]\(([^\s)]+)~u', self::read($path), $matches);
            foreach ($matches[1] as $target) {
                $destination = explode('#', $target, 2)[0];
                if (
                    str_ends_with($destination, '.md') && ! preg_match('~^(?:/|https?:|mailto:)~', $destination)
                    && ! is_file(dirname($path).'/'.$destination)
                ) {
                    $errors[] = self::relative($path, $this->root).": broken local Markdown link $target";
                }
            }
        }
    }

    private function groups(array $records): array
    {
        $groups = array_fill_keys(['Active Work', 'Ready Frontier', 'Waiting', 'Needs Info', 'Human Action', 'Needs Triage', 'Recently Done'], []);
        $ids = array_keys(array_filter($records, fn (array $record, string $id): bool => str_starts_with($id, 'TASK-') && $this->isLive($record[0]), ARRAY_FILTER_USE_BOTH));
        usort($ids, static function (string $a, string $b) use ($records): int {
            $orderA = $records[$a][1]['order'] ?? '';
            $orderB = $records[$b][1]['order'] ?? '';

            return [$orderA === '', (int) $orderA, $a] <=> [$orderB === '', (int) $orderB, $b];
        });
        foreach ($ids as $id) {
            $fields = $records[$id][1];
            $section = self::SECTIONS[$fields['status']] ?? (self::waiting($fields, $records) === [] ? 'Ready Frontier' : 'Waiting');
            $groups[$section][] = $id;
        }

        return $groups;
    }

    private function views(array $records): iterable
    {
        $planning = $this->root.'/planning';
        $groups = $this->groups($records);
        ksort($records, SORT_STRING);
        foreach (self::KINDS as $directory => $prefix) {
            $view = "$planning/$directory/README.md";
            $ids = array_filter(array_keys($records), static fn (string $id): bool => str_starts_with($id, $prefix.'-'));
            yield [$view, 'index', self::table($ids, $view, $records)];
        }
        $board = "$planning/tasks/BOARD.md";
        $roadmap = "$planning/ROADMAP.md";
        yield [$board, 'tasks', self::board($board, $records, $groups)];
        yield [$board, 'next', self::routing($board, $records, $groups)];
        yield [$roadmap, 'execution', self::routing($roadmap, $records, $groups)];
        $frontier = ['| Record | Status | Next planning action |', '| --- | --- | --- |'];
        $epics = [];
        foreach ($records as $id => [$path, $fields]) {
            $prefix = explode('-', $id)[0];
            if (! $this->isLive($path) || ! in_array($prefix, ['EPIC', 'TICKET'], true)) {
                continue;
            }
            $epic = $prefix === 'EPIC';
            $children = self::children($records, $id, strtolower($prefix), $epic ? 'TICKET' : 'TASK');
            yield [$path, 'children', self::table($children, $path, $records)];
            if (in_array($fields['status'], self::TERMINAL, true)) {
                continue;
            }
            if ($epic) {
                $epics[] = $id;
            }
            if ($children !== []) {
                continue;
            }
            $action = match (true) {
                ! in_array($fields['status'], self::ACCEPTED, true) => "Resolve the record's named decisions before decomposition.",
                self::openBlockers($fields, $records) !== []      => 'Resolve requirement prerequisites before TASK readiness.',
                $epic                                           => 'Decompose into requirements TICKETs.',
                default                                         => 'Decompose accepted requirements into TASKs.'
            };
            $frontier[] = self::row([self::link($id, $roadmap, $records), $fields['status'], $action]);
        }
        yield [$roadmap, 'epics', self::table($epics, $roadmap, $records)];
        yield [$roadmap, 'frontier', count($frontier) > 2 ? implode("\n", $frontier) : 'No decomposition frontier.'];
    }

    private function parentChanges(array &$records): array
    {
        $changes = [];
        foreach (['TICKET' => 'TASK', 'EPIC' => 'TICKET'] as $prefix => $childKind) {
            foreach ($records as $id => [$path, $fields]) {
                if (! str_starts_with($id, $prefix.'-') || ! $this->isLive($path) || in_array($fields['status'], self::TERMINAL, true)) {
                    continue;
                }
                $children = self::children($records, $id, strtolower($prefix), $childKind);
                $statuses = array_map(static fn (string $child): string => $records[$child][1]['status'], $children);
                if ($statuses === [] || array_diff($statuses, self::TERMINAL) !== []) {
                    continue;
                }
                $status = in_array('done', $statuses, true) ? 'done' : 'wontfix';
                $text = self::read($path);
                [$header, $body] = explode("\n---\n", substr($text, 4), 2);
                $changes[$path] = "---\n".preg_replace('~^status:[^\n]*$~m', 'status: '.$status, $header, 1)."\n---\n".$body;
                $records[$id][1]['status'] = $status;
            }
        }

        return $changes;
    }

    private function refresh(array &$records, bool $write, array &$errors): void
    {
        $changes = $this->parentChanges($records);
        $stale = array_fill_keys(array_keys($changes), true);
        foreach ($this->views($records) as [$path, $name, $content]) {
            $label = self::relative($path, $this->root);
            if (! is_file($path)) {
                $errors[] = "$label: missing generated view host";

                continue;
            }
            $text = $changes[$path] ?? self::read($path);
            $start = "<!-- planning:$name -->";
            $end = "<!-- /planning:$name -->";
            if (substr_count($text, $start) !== 1 || substr_count($text, $end) !== 1 || strpos($text, $start) >= strpos($text, $end)) {
                $errors[] = "$label: missing or ambiguous $name markers";

                continue;
            }
            [$before, $rest] = explode($start, $text, 2);
            [, $after] = explode($end, $rest, 2);
            $updated = "$before$start\n$content\n$end$after";
            if ($updated !== $text) {
                $stale[$path] = true;
            }
            $changes[$path] = $updated;
        }
        if ($errors !== []) {
            return;
        }
        ksort($stale, SORT_STRING);
        foreach (array_keys($stale) as $path) {
            $label = self::relative($path, $this->root);
            if ($write) {
                self::write($path, $changes[$path], $this->root);
                echo "Refreshed $label\n";
            } else {
                $errors[] = "$label: stale generated view; run ./bin/planning-check --write";
            }
        }
    }
}

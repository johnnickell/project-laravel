<?php

declare(strict_types=1);

namespace LaravelTooling;

use Fight\Runtime\Native;
use Fight\Tooling\PlanningCommand;
use InvalidArgumentException;

/**
 * Archives selected planning records and rewrites their links
 */
final readonly class PlanningArchive
{
    private const string LINK = '~(!?\[[^\]]*\]\()([^\s)]+)(\))~u';

    /**
     * Constructs PlanningArchive
     */
    public function __construct(private string $root, private PlanningPortfolio $portfolio)
    {
    }

    /**
     * Previews or applies a selected archive and refreshes the planning views after an apply
     */
    public function run(string $kind, array $identifiers, bool $apply): int
    {
        $moves = match (true) {
            isset(PlanningPortfolio::KINDS[$kind]) => $this->records($kind, $identifiers),
            $kind === 'wayfinder'                  => $this->wayfinder($identifiers),
            default                               => throw new InvalidArgumentException('unknown archive kind: '.$kind)
        };
        $rewrites = [];

        return PlanningCommand::moves($this->root, $moves, $apply, function () use ($moves, &$rewrites): int {
            $rewrites = $this->rewrites($moves);

            return 0;
        }, function () use (&$rewrites): int {
            foreach ($rewrites as $path => [$original, $updated]) {
                Native::require(Native::read($path) === $original, 'Markdown changed during archive: '.$path);
                PlanningPortfolio::write($path, $updated, $this->root);
            }
            $exit = $this->portfolio->run(true);

            return $exit === 0 ? $this->portfolio->run(false) : $exit;
        });
    }

    private static function closed(string $text): bool
    {
        return preg_match('~^\*\*Status:\*\*\s*(.+?)\s*$~m', $text, $match) === 1 && strcasecmp(trim($match[1]), 'closed') === 0;
    }

    private function records(string $kind, array $identifiers): array
    {
        $errors = [];
        $records = $this->portfolio->records($errors);
        if ($errors !== []) {
            throw new InvalidArgumentException(implode("\n- ", $errors));
        }
        $directory = $this->root.'/planning/'.$kind;
        $moves = [];
        $pending = $identifiers;
        foreach ($identifiers as $id) {
            $path = $records[$id][0] ?? '';
            if (dirname($path) !== $directory) {
                throw new InvalidArgumentException("'$id'");
            }
            $moves[$path] = $directory.'/archive/'.basename($path);
        }
        $visited = [];
        while (($id = array_pop($pending)) !== null) {
            if (isset($visited[$id])) {
                continue;
            }
            $visited[$id] = true;
            [$path, $fields] = $records[$id];
            if (! in_array($fields['status'], PlanningPortfolio::TERMINAL, true)) {
                throw new InvalidArgumentException(PlanningPortfolio::relative($path, $this->root).' is not terminal');
            }
            foreach ($records as $child => [, $childFields]) {
                if (in_array($id, [$childFields['epic'] ?? '', $childFields['ticket'] ?? '', $childFields['prd'] ?? ''], true)) {
                    $pending[] = $child;
                }
            }
        }

        return $moves;
    }

    private function wayfinder(array $identifiers): array
    {
        if (count($identifiers) !== 1) {
            throw new InvalidArgumentException('archive wayfinder accepts exactly one map name');
        }
        [$name] = $identifiers;
        $directory = $this->root.'/planning/wayfinder';
        $path = $directory.'/'.$name.(str_ends_with($name, '.md') ? '' : '.md');
        if ($name !== basename($name) || realpath($path) !== $path || ! is_file($path)) {
            throw new InvalidArgumentException('unknown Wayfinder map: '.$name);
        }
        $text = PlanningPortfolio::read($path);
        $label = PlanningPortfolio::relative($path, $this->root);
        if (! self::closed($text)) {
            throw new InvalidArgumentException("$label is not Closed");
        }
        if (! preg_match('~^## Frontier\s*\n+None\.~m', $text)) {
            throw new InvalidArgumentException("$label still has a Wayfinder frontier");
        }
        preg_match_all('~\]\(tickets/(WF-\d{3}[^/)#]+\.md)\)~', $text, $matches);
        if ($matches[1] === []) {
            throw new InvalidArgumentException("$label has no linked decision tickets");
        }
        if (! preg_match('~\]\(\.\./(?:epics|specs|tickets|tasks)/~', $text)) {
            throw new InvalidArgumentException("$label lacks a linked implementation handoff");
        }
        $moves = [$path => $directory.'/archive/maps/'.basename($path)];
        foreach ($matches[1] as $ticket) {
            $source = "$directory/tickets/$ticket";
            if (realpath($source) !== $source || ! is_file($source) || ! self::closed(PlanningPortfolio::read($source))) {
                throw new InvalidArgumentException("$label has unresolved decision tickets");
            }
            $moves[$source] = "$directory/tickets/archive/$ticket";
            $research = basename($ticket, '.md').'-research.md';
            if (Native::exists("$directory/research/$research")) {
                $moves["$directory/research/$research"] = "$directory/research/archive/$research";
            }
        }

        return $moves;
    }

    private function rewrites(array $moves): array
    {
        $git = ['git', '-c', 'safe.directory='.$this->root];
        Native::require(Native::text([...$git, 'rev-parse', '--show-toplevel'], $this->root) === $this->root, 'Cannot verify archive checkout');
        [$exit, $paths] = Native::process([...$git, 'ls-files', '--cached', '--others', '--exclude-standard', '-z'], $this->root, capture: true);
        Native::require($exit === 0 && ($paths === '' || str_ends_with($paths, "\0")), 'Cannot list checkout Markdown');
        $documents = array_fill_keys(array_keys($moves), true);
        foreach (explode("\0", $paths) as $name) {
            $path = $this->root.'/'.$name;
            if (str_ends_with($name, '.md') && Native::exists($path)) {
                $documents[$path] = true;
            }
        }
        $rewrites = [];
        foreach (array_keys($documents) as $path) {
            clearstatcache(true);
            Native::require(realpath($path) === $path && is_file($path), 'Cannot qualify archive Markdown: '.$path);
            $original = Native::read($path);
            $destination = $moves[$path] ?? $path;
            $updated = preg_replace_callback(self::LINK, static function (array $match) use ($path, $destination, $moves): string {
                $parts = explode('#', $match[2], 2);
                $target = $parts[0];
                if ($target === '' || preg_match('~^(?:/|[a-z][a-z0-9+.-]*:)~i', $target)) {
                    return $match[0];
                }
                $oldTarget = Native::canonical(dirname($path).'/'.$target);
                $newTarget = $moves[$oldTarget] ?? $oldTarget;
                if ($path === $destination && $oldTarget === $newTarget) {
                    return $match[0];
                }
                $anchor = isset($parts[1]) ? '#'.$parts[1] : '';

                return $match[1].PlanningPortfolio::relative($newTarget, dirname($destination)).$anchor.$match[3];
            }, $original);
            Native::require($updated !== null, 'Cannot parse archive Markdown: '.$path);
            if ($updated !== $original) {
                Native::require((@stat($path)['nlink'] ?? 0) === 1 && is_writable($path), 'Cannot qualify Markdown rewrite: '.$path);
                $rewrites[$destination] = [$original, $updated];
            }
        }

        return $rewrites;
    }
}

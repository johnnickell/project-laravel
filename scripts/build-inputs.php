<?php

declare(strict_types=1);

use Fight\Runtime\Native;

const BUILD_VITE_DOTENV = ['.env', '.env.local', '.env.production', '.env.production.local'];
const BUILD_COMPOSER_HOME = 'var/cache/composer';
const BUILD_WORKING_CACHES = ['var/cache/laravel/data', 'var/cache/laravel/views', 'var/cache/phpstan',
    'var/cache/phpunit/code-coverage', 'var/cache/phpunit/test-results', 'client/node_modules/.cache'];

// Preserve the schema 9 sorted, ASCII JSON encoding (including separators and empty objects).
function buildFingerprintJson(mixed $value): string
{
    if ($value instanceof stdClass) {
        $fields = (array) $value;
        ksort($fields, SORT_STRING);
        $pairs = [];
        foreach ($fields as $key => $item) {
            $pairs[] = buildFingerprintJson((string) $key).': '.buildFingerprintJson($item);
        }

        return '{'.implode(', ', $pairs).'}';
    }
    if (is_array($value)) {
        return '['.implode(', ', array_map(buildFingerprintJson(...), $value)).']';
    }

    return str_replace("\x7f", '\\u007f', Native::json($value));
}

function buildDigest(mixed $value): string
{
    return hash('sha256', buildFingerprintJson($value));
}

function buildWithin(string $path, string $directory): bool
{
    return $path === $directory || str_starts_with($path, $directory.'/');
}

function buildTree(string $path, ?Closure $exclude = null, array $seen = []): ?string
{
    if ($exclude !== null && $exclude($path)) {
        return null;
    }
    // Ordinary tree paths are unique by construction. Only track ancestors for a followed link.
    Native::require(! isset($seen[$path]), 'Cyclic input link');
    $seen[$path] = true;
    clearstatcache(true, $path);
    $info = @lstat($path);
    Native::require($info !== false, 'Cannot read build input metadata');
    $mode = $info['mode'] & 07777;
    $type = $info['mode'] & 0170000;
    if ($type === 0120000) {
        clearstatcache(true);
        $target = realpath($path);
        $link = @readlink($path);
        Native::require(is_string($target) && is_string($link), 'Unresolved input link');

        return buildDigest(['link', $mode, $link, buildTree($target, seen: $seen)]);
    }
    if ($type === 0040000) {
        $entries = @scandir($path, SCANDIR_SORT_NONE);
        Native::require(is_array($entries), 'Cannot list build inputs');
        sort($entries, SORT_STRING);
        $children = [];
        foreach ($entries as $name) {
            $child = $path.'/'.$name;
            if ($name !== '.' && $name !== '..' && ($exclude === null || ! $exclude($child))) {
                $children[] = [$name, buildTree($child, $exclude, $seen)];
            }
        }

        return buildDigest(['directory', $mode, $children]);
    }
    Native::require($type === 0100000, 'Special input file disables caching');
    $bytes = @hash_file('sha256', $path);
    Native::require(is_string($bytes), 'Cannot read build input bytes');

    return buildDigest(['file', $mode, $bytes]);
}

function buildGitPaths(string $root, string ...$options): array
{
    [$exit, $output, $error] = Native::process(['git', 'ls-files', '-z', ...$options], $root, capture: true);
    Native::require($exit === 0 && $error === '' && ($output === '' || str_ends_with($output, "\0")), 'Git source discovery failed');

    return $output === '' ? [] : explode("\0", substr($output, 0, -1));
}

function buildReal(string $path): string|false
{
    clearstatcache(true);

    return realpath($path);
}

function buildSource(string $root, array $config): string
{
    $separate = ['vendor', 'client/node_modules', ...($config['outputs'] ?? [])];
    $local = ['.git', '.runs', 'var', '.idea', '.vscode', 'graphify-out', '.phpcs-cache', '.phpunit.cache', '.phpunit.result.cache'];
    $untracked = array_filter(buildGitPaths($root, '--others', '--exclude-standard'), static function (string $path) use ($local, $separate): bool {
        $parts = explode('/', $path);

        return ! in_array($parts[0], $local, true) && array_intersect(['.DS_Store', '__pycache__'], $parts) === []
            && ! array_any($separate, static fn (string $directory): bool => buildWithin($path, $directory));
    });
    $paths = array_fill_keys([...buildGitPaths($root, '--cached'), ...$untracked], true);
    $contents = [];
    foreach ($paths as $relative => $unused) {
        $relative = (string) $relative;
        $path = $root.'/'.$relative;
        $parts = explode('/', $relative);
        $name = basename($relative);
        $info = runtimeStat($path);
        $type = $info === null ? null : ($info['mode'] & 0170000);
        if (
            $parts[0] === 'planning' && str_ends_with($name, '.md') && $name !== '.md'
            && ! in_array($name, ['CONVENTIONS.md', 'AGENTS.md', 'CLAUDE.md', 'SKILL.md'], true)
            && ! str_ends_with($name, '_TEMPLATE.md') && array_intersect(['agents', 'adr'], $parts) === [] && $type !== 0120000
        ) {
            unset($paths[$relative]);
        }
    }
    foreach ($paths as $relative => $unused) {
        $path = $root.'/'.$relative;
        $parent = dirname($path);
        // A removed tracked directory is allowed, but an existing ancestor may not be aliased.
        runtimeDirectory($parent);
        $info = runtimeStat($path);
        if ($info === null) {
            $contents[$relative] = null;

            continue;
        }
        $type = $info['mode'] & 0170000;
        Native::require($type !== 0040000, 'Git directory entry disables caching');
        if ($type === 0120000) {
            $target = buildReal($path);
            Native::require(is_string($target) && str_starts_with($target, $root.'/')
                && isset($paths[substr($target, strlen($root) + 1)]) && is_file($target), 'Unqualified source link disables caching');
        }
        $contents[$relative] = buildTree($path);
    }

    return buildDigest((object) $contents);
}

function buildOptionalRegular(string $path, string $message): ?string
{
    $info = runtimeStat($path);
    if ($info === null) {
        return null;
    }
    Native::require(($info['mode'] & 0170000) === 0100000, $message);

    return buildTree($path);
}

function buildLocalTree(string $path, ?Closure $exclude = null): ?string
{
    runtimeDirectory(dirname($path));
    if (runtimeStat($path) === null) {
        return null;
    }

    return buildTree($path, static function (string $item) use ($exclude): bool {
        clearstatcache(true, $item);
        Native::require(! is_link($item), 'Aliased local build input');

        return $exclude !== null && $exclude($item);
    });
}

function buildComposerHome(string $root): ?string
{
    $home = $root.'/'.BUILD_COMPOSER_HOME;
    $digest = buildLocalTree($home, static function (string $path) use ($home): bool {
        if ($path !== $home.'/cache') {
            return false;
        }
        Native::require(is_dir($path), 'Composer download cache is not a directory');

        return true;
    });
    foreach ([$root.'/composer.json', $home.'/config.json', $home.'/composer.json'] as $path) {
        if (runtimeStat($path) === null) {
            continue;
        }
        $document = json_decode(Native::read($path), flags: JSON_THROW_ON_ERROR);
        Native::require($document instanceof stdClass, 'Composer input configuration cannot be qualified');
        $settings = property_exists($document, 'config') ? $document->config : new stdClass();
        Native::require($settings instanceof stdClass, 'Composer input configuration cannot be qualified');
        $repositories = $document->repositories ?? null;
        Native::require(! (is_object($repositories) ? (array) $repositories : $repositories) && ! array_any(
            array_keys((array) $settings),
            static fn ($key): bool => str_ends_with((string) $key, '-dir') || str_ends_with((string) $key, '-file')
                || in_array($key, ['cafile', 'capath', 'use-parent-dir'], true)
        ), 'Custom Composer input locations cannot be qualified');
    }

    return $digest;
}

function buildIgnoredInputs(string $root, array $config): string
{
    $separate = ['.runs', 'vendor', 'client/node_modules', ...($config['outputs'] ?? []), BUILD_COMPOSER_HOME, ...BUILD_WORKING_CACHES,
        'var/build.json', 'var/build.lock', 'var/cache/laravel/config.php', 'var/cache/npm/_cacache', 'var/cache/npm/_logs',
        'var/cache/npm/_update-notifier-last-checked', 'var/cache/vite'];
    if (is_dir($root.'/.git')) {
        $separate[] = 'var/worktrees';
    }
    $dotenv = ['.env', ...array_map(static fn (string $name): string => 'client/'.$name, BUILD_VITE_DOTENV)];
    $inputs = [];
    foreach (buildGitPaths($root, '--others', '--ignored', '--exclude-standard') as $relative) {
        $path = $root.'/'.$relative;
        clearstatcache(true, $path);
        if (str_starts_with($relative, 'var/') && is_link($path)) {
            $target = buildReal($path);
            Native::require(is_string($target) && buildWithin($target, $root), 'Mutable-tree alias escapes the checkout or cannot be resolved');
        }
        if (in_array($relative, $dotenv, true) || array_any($separate, static fn (string $base): bool => buildWithin($relative, $base))) {
            continue;
        }
        $runtimePayload = preg_match('~^(?:storage/logs/laravel(?:-\d{4}-\d{2}(?:-\d{2})?)?\.log|storage/framework/sessions/[a-zA-Z0-9]{40})$~D', $relative) === 1;
        $info = runtimeStat($path);
        Native::require(
            $info === null ? $runtimePayload : (($info['mode'] & 0170000) === 0100000 && buildReal(dirname($path)) === dirname($path)),
            'Ignored build input cannot be qualified'
        );
        if (! $runtimePayload) {
            $inputs[$relative] = buildTree($path);
        }
    }
    [$exit, $output, $error] = Native::process(['git', 'rev-parse', '--path-format=absolute', '--git-path', 'info/exclude'], $root, capture: true);
    Native::require($exit === 0 && $output !== "\n" && str_ends_with($output, "\n") && $error === '', 'Git exclude discovery failed');

    return buildDigest([(object) $inputs, buildOptionalRegular(substr($output, 0, -1), 'Git excludes cannot be qualified')]);
}

function buildInputs(string $root, array $config, ?string $source = null): stdClass
{
    $source ??= buildSource($root, $config);
    Native::require(is_file($root.'/vendor/autoload.php') && is_file($root.'/client/node_modules/.package-lock.json'), 'Installed dependencies are missing');
    $generated = [...($config['outputs'] ?? []), 'client/node_modules/.cache', 'client/node_modules/.vite-temp'];
    $excluded = array_fill_keys(array_map(static fn (string $path): string => $root.'/'.$path, $generated), true);
    runtimeDirectory($root.'/client');
    $vite = [];
    foreach (BUILD_VITE_DOTENV as $name) {
        $vite[$name] = buildOptionalRegular($root.'/client/'.$name, 'Client dotenv input cannot be qualified');
    }

    return (object) [
        'source'         => $source,
        'composer_home'  => buildComposerHome($root),
        'ignored_inputs' => buildIgnoredInputs($root, $config),
        'dependencies'   => (object) [
            'vendor'              => buildTree($root.'/vendor', static fn (string $path): bool => isset($excluded[$path])),
            'client/node_modules' => buildTree($root.'/client/node_modules', static fn (string $path): bool => isset($excluded[$path]))
        ],
        'dotenv'         => buildOptionalRegular($root.'/.env', 'Local dotenv input cannot be qualified'),
        'vite_dotenv'    => (object) $vite
    ];
}

function buildWorkingCaches(string $root): stdClass
{
    $caches = [];
    foreach (BUILD_WORKING_CACHES as $path) {
        $caches[$path] = buildLocalTree($root.'/'.$path);
    }

    return (object) $caches;
}

function buildArtifacts(string $root, array $config): stdClass
{
    $artifacts = [];
    foreach ($config['outputs'] ?? [] as $path) {
        $artifacts[$path] = buildTree($root.'/'.$path);
    }

    return (object) $artifacts;
}

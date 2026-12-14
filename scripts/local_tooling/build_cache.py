"""Reuse a successful local gate only after fresh planning and exact input/evidence checks."""
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import time

from .preparation import canonical_directory, pin_locator, runtime_paths, sibling_root
from .resources import Hold, regular_file, require, run, write_private
from .runtime import configuration, selected


SCHEMA = 9
VITE_DOTENV = ('.env', '.env.local', '.env.production', '.env.production.local')
COMPOSER_HOME = Path('var/cache/composer')
# Check the font and Laravel working inputs, plus host analysis/coverage scratch separately.
# The configured gate mounts private PHPStan/PHPUnit scratch instead of using the host copies.
WORKING_CACHES = tuple(map(Path, (
    'var/cache/laravel/data', 'var/cache/laravel/views', 'var/cache/phpstan',
    'var/cache/phpunit/code-coverage', 'var/cache/phpunit/test-results', 'client/node_modules/.cache',
)))


def digest(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True).encode()).hexdigest()


def tree(path, exclude=None, seen=None):
    """Hash bytes, modes and resolved symlink contents; reject unreadable/special inputs."""
    exclude = exclude or (lambda value: False)
    seen = set() if seen is None else seen
    if exclude(path):
        return None
    info = path.lstat()
    require(path not in seen, 'Cyclic input link')
    seen = seen | {path}
    mode = stat.S_IMODE(info.st_mode)
    if path.is_symlink():
        target = path.resolve(strict=True)
        return digest(['link', mode, os.readlink(path), tree(target, seen=seen)])
    if path.is_dir():
        return digest(['directory', mode, [(child.name, tree(child, exclude, seen))
                      for child in sorted(path.iterdir()) if not exclude(child)]])
    require(stat.S_ISREG(info.st_mode), 'Special input file disables caching')
    return digest(['file', mode, hashlib.sha256(path.read_bytes()).hexdigest()])


def git_paths(root, *options):
    result = subprocess.run(['git', 'ls-files', '-z', *options], cwd=root, capture_output=True)
    require(result.returncode == 0 and not result.stderr, 'Git source discovery failed')
    return {Path(os.fsdecode(name)) for name in result.stdout.split(b'\0') if name}


def source(root, config):
    tracked = git_paths(root, '--cached')
    untracked = git_paths(root, '--others', '--exclude-standard')
    separate = {Path(value) for value in ('vendor', 'client/node_modules', *config.get('outputs', []))}
    local = {'.git', '.runs', 'var', '.idea', '.vscode', 'graphify-out', '.phpcs-cache',
             '.phpunit.cache', '.phpunit.result.cache'}
    paths = tracked | {path for path in untracked if path.parts[0] not in local
                       and not {'.DS_Store', '__pycache__'}.intersection(path.parts)
                       and not any(path.is_relative_to(directory) for directory in separate)}
    # Ordinary planning Markdown has its own fresh check; executable policy still belongs to the gate.
    paths = {path for path in paths if not (
        path.parts[0] == 'planning' and path.suffix == '.md'
        and path.name not in ('CONVENTIONS.md', 'AGENTS.md', 'CLAUDE.md', 'SKILL.md')
        and not path.name.endswith('_TEMPLATE.md') and not {'agents', 'adr'}.intersection(path.parts)
        and not (root / path).is_symlink())}
    contents = {}
    for relative in paths:
        path = root / relative
        require(path.parent.resolve() == path.parent, 'Aliased source directory disables caching')
        try:
            mode = path.lstat().st_mode
        except FileNotFoundError:
            contents[relative.as_posix()] = None
            continue
        require(not stat.S_ISDIR(mode), 'Git directory entry disables caching')
        if stat.S_ISLNK(mode):
            target = path.resolve(strict=True)
            require(target.is_relative_to(root) and target.relative_to(root) in paths and target.is_file(),
                    'Unqualified source link disables caching')
        contents[relative.as_posix()] = tree(path)
    return digest(contents)


def vite_dotenv(root):
    # bin/.build-full runs `npm --prefix client run build`, with Vite's default production mode and envDir.
    base = root / 'client'
    require(base.resolve() == base, 'Aliased client directory disables caching')
    inputs = {}
    for name in VITE_DOTENV:
        path = base / name
        try:
            mode = path.lstat().st_mode
        except FileNotFoundError:
            inputs[name] = None
        else:
            # A link can resolve differently inside the build container; a FIFO has no stable contents.
            require(stat.S_ISREG(mode), 'Client dotenv input cannot be qualified')
            inputs[name] = tree(path)
    return inputs


def tailwind_sources(root):
    # Vite's CSS entry explicitly scans these globs even when Git ignores the files.
    base = root / 'client/src/css'
    sources = (
        'vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        'storage/framework/views/*.php',
    )
    css = base / 'app.css'
    require(base.resolve() == base and stat.S_ISREG(css.lstat().st_mode),
            'Tailwind stylesheet cannot be qualified')
    directives = re.findall(r'@(?:import|source|reference|plugin|config)\b[^;]*', css.read_text())
    require(sorted(value.strip() for value in directives) == sorted([
        "@import 'tailwindcss'", *(f"@source '../../../{source}'" for source in sources),
    ]), 'Tailwind source declarations need updated cache proof')

    inputs = {}
    for source in sources:
        relative = Path(source).parts
        directory = root
        for name in relative[:-1]:
            directory /= name
            try:
                mode = directory.lstat().st_mode
            except FileNotFoundError:
                break  # The source glob has no matches until this directory exists.
            require(stat.S_ISDIR(mode), 'Tailwind source directory cannot be qualified')
        else:
            for path in directory.iterdir():
                if path.match(relative[-1]):
                    require(stat.S_ISREG(path.lstat().st_mode), 'Tailwind source file cannot be qualified')
                    inputs[path.relative_to(root).as_posix()] = tree(path)
    return inputs


def local_tree(root, relative, exclude=None):
    """Measure an optional bind-mounted tree without following host aliases."""
    path = root / relative
    require(path.parent.resolve() == path.parent, 'Aliased local build input directory')
    try:
        path.lstat()
    except FileNotFoundError:
        return None

    def skip(item):
        require(not item.is_symlink(), 'Aliased local build input')
        return exclude is not None and exclude(item)

    return tree(path, skip)


def composer_home(root):
    # Both Composer commands use this home. Only download caches, not configuration,
    # auth, manifests, or the installed global packages, are outside this proof.
    download_cache = root / COMPOSER_HOME / 'cache'

    def skip_downloads(path):
        if path != download_cache:
            return False
        require(path.is_dir(), 'Composer download cache is not a directory')
        return True

    home_digest = local_tree(root, COMPOSER_HOME, skip_downloads)
    for relative in (Path('composer.json'), COMPOSER_HOME / 'config.json', COMPOSER_HOME / 'composer.json'):
        try:
            document = json.loads((root / relative).read_text())
            settings = document.get('config', {})
            # Don't guess where a customized Composer layout or repository reads from.
            require(not document.get('repositories') and not any(
                key.endswith(('-dir', '-file')) or key in {'cafile', 'capath', 'use-parent-dir'}
                for key in settings
            ), 'Custom Composer input locations cannot be qualified')
        except FileNotFoundError:
            continue
        except (ValueError, AttributeError, TypeError):
            raise Hold('Composer input configuration cannot be qualified') from None
    return home_digest


def ignored_inputs(root, config):
    # Git's ignore decision does not bind Laravel, Tailwind or the quality tools.
    separate = {Path(value) for value in ('.runs', 'vendor', 'client/node_modules', *config.get('outputs', []))}
    separate.update((COMPOSER_HOME, *WORKING_CACHES))
    # Exact build scratch, regenerated Compose state, and npm's download cache/logs.
    separate.update(Path(value) for value in (
        'var/build.json', 'var/build.lock', 'var/cache/laravel/config.php',
        'var/cache/npm/_cacache', 'var/cache/npm/_logs', 'var/cache/npm/_update-notifier-last-checked',
    ))
    # Only canonical main has legacy generated configuration under its source root.
    if (root / '.git').is_dir():
        separate.add(Path('var/worktrees'))
    dotenv = {Path('.env'), *(Path('client') / name for name in VITE_DOTENV)}
    inputs = {}
    for relative in git_paths(root, '--others', '--ignored', '--exclude-standard'):
        path = root / relative
        # Compose validates checkout ownership even for links inside mutable scratch and caches.
        if relative.parts[0] == 'var' and path.is_symlink():
            try:
                require(path.resolve().is_relative_to(root), 'Mutable-tree alias escapes the checkout')
            except RuntimeError:
                raise Hold('Mutable-tree alias cannot be resolved') from None
        if relative in dotenv or any(relative.is_relative_to(base) for base in separate):
            continue
        # The gate does not read the application's normal log or session payloads.
        runtime_payload = (
            relative.parent == Path('storage/logs')
            and re.fullmatch(r'laravel(?:-\d{4}-\d{2}(?:-\d{2})?)?\.log', relative.name)
        ) or (
            relative.parent == Path('storage/framework/sessions')
            and re.fullmatch(r'[a-zA-Z0-9]{40}', relative.name)
        )
        try:
            mode = path.lstat().st_mode
            require(path.parent.resolve() == path.parent and stat.S_ISREG(mode),
                    'Ignored build input cannot be qualified')
            if not runtime_payload:
                inputs[relative.as_posix()] = tree(path)
        except FileNotFoundError:
            require(runtime_payload, 'Ignored build input disappeared during verification')
        except OSError:
            raise Hold('Ignored build input cannot be read') from None

    # A scanner may honor repository-local excludes even when host Git already excluded the same paths.
    result = subprocess.run(['git', 'rev-parse', '--path-format=absolute', '--git-path', 'info/exclude'],
                            cwd=root, capture_output=True)
    require(result.returncode == 0 and result.stdout and not result.stderr, 'Git exclude discovery failed')
    exclude = Path(os.fsdecode(result.stdout.removesuffix(b'\n')))
    try:
        mode = exclude.lstat().st_mode
    except FileNotFoundError:
        exclude_digest = None
    else:
        require(stat.S_ISREG(mode), 'Git excludes cannot be qualified')
        exclude_digest = tree(exclude)
    return digest([inputs, exclude_digest])


def build_inputs(root, config, source_digest=None):
    if source_digest is None:
        source_digest = source(root, config)
    require((root / 'vendor/autoload.php').is_file() and (root / 'client/node_modules/.package-lock.json').is_file(),
            'Installed dependencies are missing')
    generated = {root / value for value in config.get('outputs', [])}
    generated.update(root / 'client/node_modules' / value for value in ('.cache', '.vite-temp'))
    dotenv = root / '.env'
    try:
        mode = dotenv.lstat().st_mode
    except FileNotFoundError:
        dotenv_digest = None
    else:
        require(stat.S_ISREG(mode), 'Local dotenv input cannot be qualified')
        dotenv_digest = tree(dotenv)
    return {
        'source': source_digest,
        'composer_home': composer_home(root),
        'ignored_inputs': ignored_inputs(root, config),
        'dependencies': {name: tree(root / name, generated.__contains__) for name in ('vendor', 'client/node_modules')},
        # The gate can load local dotenv settings; record only digests or absence in its private receipt.
        'dotenv': dotenv_digest,
        'vite_dotenv': vite_dotenv(root),
        'tailwind_sources': tailwind_sources(root),
    }


def working_caches(root):
    return {path.as_posix(): local_tree(root, path) for path in WORKING_CACHES}


def artifacts(root, config):
    return {value: tree(root / value) for value in config.get('outputs', [])}


def main(root):
    config = configuration(root)
    require(all(arg in ['--force', *config.get('build_options', [])] for arg in sys.argv[1:]),
            'Usage: ./bin/build [--force]')
    safe, checkout, project, entry, _ = selected(root)
    evidence_root = root
    evidence_dir = canonical_directory(root / '.runs/build')
    production = canonical_directory(root / '.runs/production')
    control = canonical_directory(root / 'var')
    if checkout.parent == sibling_root(safe) / 'source':
        state, _ = runtime_paths(safe, checkout, project)
        pin_locator(state, entry, project)
        evidence_root = state
        evidence_dir = control = canonical_directory(state / 'build')
        production = canonical_directory(state / 'production')
    cache = control / 'build.json'
    lock_path = control / 'build.lock'
    control.mkdir(parents=True, exist_ok=True, mode=0o700)
    regular_file(lock_path)
    regular_file(cache)
    with lock_path.open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        force = '--force' in sys.argv[1:]
        if force:
            cache.unlink(missing_ok=True)
        # Planning failures preserve the old application success but fail this invocation.
        planning = tree(root / 'planning')
        run([root / 'bin/planning-check'], root)
        require(planning == tree(root / 'planning'), 'Planning changed during validation')
        source_digest = inputs = None
        try:
            source_digest = source(root, config)
            inputs = build_inputs(root, config, source_digest)
        except (Hold, OSError, ValueError, KeyError) as error:
            print('Build cache unavailable: ' + str(error) + '; executing full gate', flush=True)
        reason = 'Explicit --force' if force else 'No qualifying successful receipt'
        if cache.is_file() and not force and inputs is not None:
            try:
                pointer = json.loads(cache.read_text())
                receipt = evidence_root / pointer['receipt']
                require(receipt.parent.parent == evidence_dir and receipt.name == 'receipt.json'
                        and receipt.resolve() == receipt and regular_file(receipt), 'Invalid receipt path')
                evidence = json.loads(receipt.read_text())
                require(pointer['schema'] == SCHEMA and evidence['schema'] == SCHEMA
                        and evidence['exit'] == 0 and evidence['verification_exit'] == 0
                        and evidence['cacheable'] is True, 'Invalid original receipt')
                require(pointer['receipt_sha256'] == tree(receipt), 'Original receipt changed')
                require(evidence['inputs'] == inputs, 'Source, installed dependencies or local build inputs changed')
                require(evidence['working_caches'] == working_caches(root), 'Working cache inputs changed or missing')
                require(evidence['outputs'] == artifacts(root, config), 'Generated artifacts changed or missing')
                require(evidence['log_sha256'] == tree(receipt.parent / 'build.log'), 'Original evidence changed')
                require(inputs == build_inputs(root, config), 'Inputs changed during reuse checks')
                require(evidence['working_caches'] == working_caches(root), 'Working caches changed during reuse checks')
                require(planning == tree(root / 'planning'), 'Planning changed during reuse checks')
                print('Planning validated freshly. Application gate reused: ' + str(receipt), flush=True)
                return 0
            except (Hold, OSError, ValueError, KeyError, TypeError) as error:
                reason = str(error)
        cache.unlink(missing_ok=True)
        print('Build cache miss: ' + reason, flush=True)
        # Dependency resolution belongs only to a miss. Capture its resulting
        # inputs before running the gate so later builds can reuse that result.
        prepare = config.get('build_prepare', [])
        if prepare:
            run(prepare, root)
            try:
                inputs = build_inputs(root, config, source_digest) if source_digest is not None else None
            except (Hold, OSError, ValueError, KeyError) as error:
                inputs = None
                print('Build cache unavailable after preparation: ' + str(error), flush=True)
        working_before = None
        if inputs is not None:
            try:
                working_before = working_caches(root)
            except (Hold, OSError):
                pass  # Still verify the stable inputs after the gate.
        run_dir = evidence_dir / (time.strftime('%Y%m%dT%H%M%SZ', time.gmtime()) + '-' + str(os.getpid()))
        run_dir.mkdir(parents=True, exist_ok=False, mode=0o700)
        started = time.time()
        receipt = {'schema': SCHEMA, 'command': config['gate'], 'started': started, 'exit': None, 'cache_miss': reason}
        write_private(run_dir / 'receipt.json', json.dumps(receipt, indent=2) + '\n')
        with (run_dir / 'build.log').open('w') as log:
            process = subprocess.Popen(config['gate'], cwd=root, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                                       env={**os.environ, 'FIGHT_GATE_PRODUCTION': str(production)})
            for line in iter(process.stdout.readline, b''):
                sys.stdout.buffer.write(line)
                sys.stdout.buffer.flush()
                log.write(line.decode(errors='replace'))
                log.flush()
            status = process.wait()
        receipt.update(exit=status, finished=time.time())
        cacheable = False
        if status == 0:
            try:
                require(source_digest is not None and source_digest == source(root, config),
                        'Build source changed or could not be verified; no cache published')
                require(planning == tree(root / 'planning'), 'Planning changed during execution; no cache published')
                if inputs is not None:
                    require(inputs == build_inputs(root, config, source_digest),
                            'Build inputs changed during execution; no cache published')
                    outputs = artifacts(root, config)
                    # These caches can change legitimately, but final bytes alone cannot prove what was read.
                    try:
                        require(working_before is not None, 'Working caches could not be measured before the gate')
                        require(working_before == working_caches(root), 'Working caches changed during execution')
                    except (Hold, OSError) as error:
                        reason = str(error) if isinstance(error, Hold) else 'Working caches could not be rechecked'
                        receipt['cache_unavailable'] = reason
                        print('Build passed without reusable evidence: ' + reason, flush=True)
                    else:
                        receipt.update(inputs=inputs, working_caches=working_before, outputs=outputs,
                                       log_sha256=tree(run_dir / 'build.log'))
                        cacheable = True
            except (Hold, OSError, ValueError, KeyError) as error:
                receipt['verification_error'] = str(error)
                print('Build verification incomplete: ' + str(error), file=sys.stderr, flush=True)
                status = 1
        receipt['verification_exit'] = status
        receipt['cacheable'] = cacheable
        write_private(run_dir / 'receipt.json', json.dumps(receipt, indent=2) + '\n')
        if cacheable:
            write_private(cache, json.dumps({'schema': SCHEMA, 'receipt': str((run_dir / 'receipt.json').relative_to(evidence_root)),
                                            'receipt_sha256': tree(run_dir / 'receipt.json')}) + '\n')
        print('Build receipt: ' + str(run_dir / 'receipt.json'), flush=True)
        return status


if __name__ == '__main__':
    try:
        sys.exit(main(Path.cwd().resolve()))
    except (Hold, OSError, ValueError, KeyError, subprocess.SubprocessError) as error:
        print('Build incomplete: ' + str(error), file=sys.stderr)
        sys.exit(1)

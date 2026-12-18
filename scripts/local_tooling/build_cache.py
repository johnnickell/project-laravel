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

from .managed_runtime import DIGESTS, valid_tooling
from .preparation import canonical_directory, pin_locator, runtime_paths, sibling_root, unique_fields
from .resources import COMMAND_TIMEOUT, Hold, regular_file, require, run, text, write_private
from .runtime import configuration, selected


SCHEMA = 9
MANAGED_CAPABILITIES = 'planning,build,build-workflow'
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
    # Git's ignore decision does not bind Laravel, Vite or the quality tools.
    separate = {Path(value) for value in ('.runs', 'vendor', 'client/node_modules', *config.get('outputs', []))}
    separate.update((COMPOSER_HOME, *WORKING_CACHES))
    # Exact build scratch, regenerated Compose state, and npm's download cache/logs.
    separate.update(Path(value) for value in (
        'var/build.json', 'var/build.lock', 'var/cache/laravel/config.php',
        'var/cache/npm/_cacache', 'var/cache/npm/_logs', 'var/cache/npm/_update-notifier-last-checked',
        'var/cache/vite',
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
    }


def working_caches(root):
    return {path.as_posix(): local_tree(root, path) for path in WORKING_CACHES}


def artifacts(root, config):
    return {value: tree(root / value) for value in config.get('outputs', [])}


def build_record(path):
    try:
        record = json.loads(path.read_text(), object_pairs_hook=unique_fields)
    except (Hold, OSError, ValueError, RecursionError):
        raise Hold(f'Cannot read build record {path}; retain the build evidence') from None
    require(isinstance(record, dict), f'Invalid build record {path}; retain the build evidence')
    return record


def build_pointer(cache):
    if not regular_file(cache):
        return {}
    pointer = build_record(cache)
    # A broken pointer may carry an interrupted build's pin, even in legacy or --force mode.
    error = f'Unknown or partial build pointer {cache}; retain the build evidence'
    require(type(pointer.get('schema')) is int and isinstance(pointer.get('receipt'), str) and pointer['receipt'], error)
    if 'managed_pending' in pointer:
        require(pointer.keys() == {'schema', 'receipt', 'managed_pending', 'subject'}
                and pointer['schema'] == SCHEMA and valid_tooling(pointer['managed_pending']), error)
    else:
        proof = pointer.get('receipt_sha256')
        require(pointer.keys() == {'schema', 'receipt', 'receipt_sha256'}
                and isinstance(proof, str) and re.fullmatch('[a-f0-9]{64}', proof), error)
    return pointer


def original_receipt(pointer, evidence_root, evidence_dir):
    receipt = evidence_root / pointer['receipt']
    require(receipt.parent.parent == evidence_dir and receipt.name == 'receipt.json'
            and receipt.resolve() == receipt and regular_file(receipt), 'Invalid receipt path; retain the build evidence')
    return receipt


def managed_tooling(root, pointer, evidence_root, evidence_dir, subject):
    pending = pointer.get('managed_pending')
    if 'managed_pending' in pointer:
        require(pointer['subject'] == subject, 'Interrupted managed build identity changed; retain the build evidence')
        original = build_record(original_receipt(pointer, evidence_root, evidence_dir))
        require(type(original.get('schema')) is int and original['schema'] == SCHEMA
                and valid_tooling(original.get('tooling')) and original['tooling'] == pending
                and original.get('subject') == subject,
                'Interrupted managed build receipt changed; retain the build evidence')
        require(os.environ.get('FIGHT_MANAGED_BUILD') == '1',
                'Resume the interrupted build with FIGHT_MANAGED_BUILD=1 and its original tooling pair')
    elif os.environ.get('FIGHT_MANAGED_BUILD') != '1':
        return None, None

    launcher = Path(os.environ.get('FIGHT_TOOLING_LAUNCHER') or Path.home() / '.fight-php-tooling/fight-tooling')
    require(launcher.is_absolute() and launcher.is_file() and os.access(launcher, os.X_OK),
            'Managed build needs the installed Agent OS fight-tooling launcher; use the verified supplier kit')
    requested = os.environ.get('FIGHT_TOOLING_PAIR') or None
    if pending is not None:
        require(requested in (None, pending['pair']), 'An interrupted build needs its exact recorded tooling pair')
        requested = pending['pair']
    result = subprocess.run([str(launcher), 'discover', requested or 'active', '1', MANAGED_CAPABILITIES],
                            cwd=root, stdout=subprocess.PIPE, check=True)
    advertised = json.loads(result.stdout, object_pairs_hook=unique_fields)
    require(isinstance(advertised, dict), 'Invalid identity from Agent OS fight-tooling; restore a verified pair')
    tooling = {key: advertised.get(key) for key in (*DIGESTS, 'api', 'platform', 'php')}
    require(valid_tooling(tooling) and requested in (None, tooling['pair']),
            'Invalid managed tooling identity; restore a verified API 1 pair')
    require(pending is None or pending == tooling, 'Recorded provider or CLI identity changed; restore the original pair')
    return launcher, tooling


def managed_phase(root, env, launcher, lock, name, log, command, timeout=0):
    status = subprocess.run([str(launcher), 'run', env['FIGHT_TOOLING_PAIR'], '1', MANAGED_CAPABILITIES,
                             str(root / 'scripts/build-phase.php'), name, str(log), str(timeout), *command],
                            cwd=root, env=env, pass_fds=(lock.fileno(),)).returncode
    return status if status >= 0 else 128 - status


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
        pin_locator(state, safe, checkout, entry, project)
        evidence_root = state
        evidence_dir = control = canonical_directory(state / 'build')
        production = canonical_directory(state / 'production')
    cache = control / 'build.json'
    lock_path = control / 'build.lock'
    control.mkdir(parents=True, exist_ok=True, mode=0o700)
    regular_file(lock_path)
    with lock_path.open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        force = '--force' in sys.argv[1:]
        pointer = build_pointer(cache)
        subject = None
        if os.environ.get('FIGHT_MANAGED_BUILD') == '1' or 'managed_pending' in pointer:
            subject = {'checkout': str(checkout), 'project': project, 'branch': entry['branch'],
                       'revision': text(['git', 'rev-parse', 'HEAD'], checkout)}
        launcher, tooling = managed_tooling(root, pointer, evidence_root, evidence_dir, subject)
        phase_env = {**os.environ, 'FIGHT_GATE_PRODUCTION': str(production)}
        if tooling is not None:
            phase_env.update(FIGHT_MANAGED_PLANNING='1', FIGHT_TOOLING_LAUNCHER=str(launcher),
                             FIGHT_TOOLING_PAIR=tooling['pair'])
        if force and 'managed_pending' not in pointer:
            cache.unlink(missing_ok=True)
        # Planning failures preserve the old application success but fail this invocation.
        planning = tree(root / 'planning')
        run([root / 'bin/planning-check'], root, env=phase_env if tooling is not None else None)
        require(planning == tree(root / 'planning'), 'Planning changed during validation')
        source_digest = inputs = None
        try:
            source_digest = source(root, config)
            inputs = build_inputs(root, config, source_digest)
        except (Hold, OSError, ValueError, KeyError) as error:
            print('Build cache unavailable: ' + str(error) + '; executing full gate', flush=True)
        reason = 'Explicit --force' if force else 'No qualifying successful receipt'
        if pointer and not force and inputs is not None:
            try:
                require('managed_pending' not in pointer, 'Interrupted managed build; running again on the recorded pair')
                receipt = original_receipt(pointer, evidence_root, evidence_dir)
                evidence = json.loads(receipt.read_text())
                require(evidence.get('tooling') == tooling, 'Build tooling changed')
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
        if tooling is None:
            cache.unlink(missing_ok=True)
        print('Build cache miss: ' + reason, flush=True)
        run_dir = evidence_dir / (time.strftime('%Y%m%dT%H%M%SZ', time.gmtime()) + '-' + str(os.getpid()))
        receipt_path = run_dir / 'receipt.json'
        receipt_relative = str(receipt_path.relative_to(evidence_root))
        receipt = {'schema': SCHEMA, 'command': config['gate'], 'started': time.time(), 'exit': None, 'cache_miss': reason}
        if tooling is not None:
            # Save exact identity before touching dependencies or Docker. A killed process cannot advance it to success.
            run_dir.mkdir(parents=True, exist_ok=False, mode=0o700)
            receipt.update(tooling=tooling, subject=subject)
            write_private(receipt_path, json.dumps(receipt, indent=2) + '\n')
            write_private(cache, json.dumps({'schema': SCHEMA, 'receipt': receipt_relative,
                                             'managed_pending': tooling, 'subject': subject}) + '\n')
        # Dependency resolution belongs only to a miss. Capture its resulting
        # inputs before running the gate so later builds can reuse that result.
        prepare = config.get('build_prepare', [])
        if prepare:
            if tooling is None:
                run(prepare, root)
            else:
                status = managed_phase(root, phase_env, launcher, lock, 'Build preparation',
                                       run_dir / 'prepare.log', prepare, timeout=COMMAND_TIMEOUT)
                if status:
                    receipt.update(prepare_exit=status, verification_exit=1, finished=time.time(), cacheable=False)
                    write_private(receipt_path, json.dumps(receipt, indent=2) + '\n')
                    print('Build preparation failed (exit ' + str(status) + '). Build receipt: ' + str(receipt_path),
                          file=sys.stderr, flush=True)
                    return 1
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
        if tooling is None:
            run_dir.mkdir(parents=True, exist_ok=False, mode=0o700)
            write_private(receipt_path, json.dumps(receipt, indent=2) + '\n')
            with (run_dir / 'build.log').open('w') as log:
                process = subprocess.Popen(config['gate'], cwd=root, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                                           env=phase_env)
                for line in iter(process.stdout.readline, b''):
                    sys.stdout.buffer.write(line)
                    sys.stdout.buffer.flush()
                    log.write(line.decode(errors='replace'))
                    log.flush()
                status = process.wait()
        else:
            status = managed_phase(root, phase_env, launcher, lock, 'Laravel application gate', run_dir / 'build.log',
                                   config['gate'])
        receipt.update(exit=status, finished=time.time())
        cacheable = False
        if status == 0:
            try:
                require(source_digest is not None and source_digest == source(root, config),
                        'Build source changed or could not be verified; no cache published')
                require(planning == tree(root / 'planning'), 'Planning changed during execution; no cache published')
                if inputs is not None:
                    after = build_inputs(root, config, source_digest)
                    changed = [name for name in inputs if inputs[name] != after[name]]
                    require(not changed, f'Build inputs changed during execution ({", ".join(changed)}); no cache published')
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
        write_private(receipt_path, json.dumps(receipt, indent=2) + '\n')
        if cacheable:
            write_private(cache, json.dumps({'schema': SCHEMA, 'receipt': receipt_relative,
                                            'receipt_sha256': tree(receipt_path)}) + '\n')
        elif tooling is not None and status == 0:
            cache.unlink()
        print('Build receipt: ' + str(receipt_path), flush=True)
        return status


if __name__ == '__main__':
    try:
        sys.exit(main(Path.cwd().resolve()))
    except (Hold, OSError, ValueError, KeyError, TypeError, AttributeError, subprocess.SubprocessError) as error:
        print('Build incomplete: ' + str(error), file=sys.stderr)
        sys.exit(1)

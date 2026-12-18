"""Resolve native Git registrations and their pinned runtime locations."""
import hashlib
import json
from pathlib import Path
import re
import stat

from .resources import registrations, regular_file, require, text, write_private


def identity(safe, checkout):
    return 'fight-wt-' + hashlib.sha256((str(safe) + '\0' + str(checkout)).encode()).hexdigest()[:12]


def canonical_directory(path):
    require(path.is_absolute(), 'Expected an absolute worktree/runtime path: ' + str(path))
    for part in (*reversed(path.parents), path):
        try:
            part.lstat()
        except FileNotFoundError:
            continue
        require(not part.is_symlink() and part.is_dir(), 'Aliased or non-directory worktree/runtime path: ' + str(part))
    require(path.resolve() == path, 'Aliased worktree/runtime path: ' + str(path))
    return path


def sibling_root(safe):
    return safe.parent / '.worktrees' / safe.name


def retiring_locator(state):
    return state.with_suffix('.retiring.json')


def runtime_paths(safe, checkout, project):
    legacy = canonical_directory(safe / 'var/worktrees' / project)
    if checkout == safe:
        return legacy, None
    scratch = canonical_directory(safe / '.runs/compose' / project)
    external = canonical_directory(sibling_root(safe) / 'runtime' / project)
    sibling = checkout.parent == sibling_root(safe) / 'source'
    require(sibling or not checkout.is_relative_to(safe.parent / '.worktrees'), 'Foreign sibling source slot')
    competing = (legacy, scratch, retiring_locator(legacy)) if sibling else (external, retiring_locator(external))
    require(not any(path.exists() or path.is_symlink() for path in competing),
            'Competing worktree runtime layout; preserve existing state')
    return (external, None) if sibling else (legacy, scratch)


def state_identity(state):
    info = state.lstat()
    require(stat.S_ISDIR(info.st_mode), 'Expected a real runtime directory: ' + str(state))
    return [info.st_dev, info.st_ino]


def unique_fields(pairs):
    fields = dict(pairs)
    require(len(fields) == len(pairs), 'Duplicate locator fields; retain locator and runtime')
    return fields


def valid_oid(value):
    return isinstance(value, str) and re.fullmatch(r'[0-9a-f]{40}|[0-9a-f]{64}', value) is not None


def locator_record(state, safe, checkout, project, *, retiring=False):
    locator = retiring_locator(state) if retiring else state / 'locator.json'
    if retiring:
        # Admit the physical file to the managed mount guard even if a peer
        # has made a hard-link alias. Unlink still requires a single link.
        try:
            require(stat.S_ISREG(locator.lstat().st_mode), 'Final locator must be a regular file')
        except FileNotFoundError:
            return None
    elif not regular_file(locator):
        return None
    entry = json.loads(locator.read_text(), object_pairs_hook=unique_fields)
    require(isinstance(entry, dict) and entry.get('path') == str(checkout) and entry.get('project') == project
            and isinstance(entry.get('branch'), str)
            and entry.get('runtime', str(safe / 'var/worktrees' / project)) == str(state), 'Locator identity mismatch')
    fields = entry.keys() - {'retirement_oid', 'managed_runtime'}
    if 'managed_runtime' in entry:
        from .managed_runtime import valid_tooling

        managed = entry['managed_runtime']
        require(isinstance(managed, dict) and managed.keys() == {'tooling', 'revision'}
                and valid_tooling(managed['tooling']) and valid_oid(managed['revision']),
                'Invalid managed runtime identity; retain the locator')
    core = {'path', 'branch', 'project'}
    pinned = core | {'runtime', 'main', 'identity'}
    legacy = state == safe / 'var/worktrees' / project
    require(fields in (core | {'runtime'}, pinned) or (legacy and fields == core),
            'Unknown or partial locator fields; retain locator and runtime')
    require('managed_runtime' not in entry or fields == pinned, 'Managed runtime locator lacks a directory identity')
    if fields == pinned:
        owner = entry['identity']
        require(entry['main'] == str(safe) and isinstance(owner, list) and len(owner) == 2
                and all(type(value) is int for value in owner)
                and ((retiring and not state.exists() and not state.is_symlink()) or owner == state_identity(state)),
                'Runtime locator ownership mismatch; retain locator and runtime')
    if entry['branch']:
        text(['git', 'check-ref-format', 'refs/heads/' + entry['branch']], safe)
    require('retirement_oid' not in entry or valid_oid(entry['retirement_oid']), 'Invalid locator retirement revision')
    return entry


def locator_entry(state, safe, checkout, project, *, retiring=False, retirement_oid=None):
    entry = locator_record(state, safe, checkout, project, retiring=retiring)
    if entry is None:
        return None
    if retirement_oid is not None:
        require(entry.get('retirement_oid') == retirement_oid, 'Retirement revision missing or changed; retain locator and runtime')
    return {key: entry[key] for key in ('path', 'branch')}


def pin_locator(state, safe, checkout, entry, project, *, retirement_oid=None, managed_runtime=None):
    require(runtime_paths(safe, checkout, project)[0] == state, 'Unexpected runtime path; retain locator and runtime')
    current = locator_record(state, safe, checkout, project)
    record = {**entry, 'project': project, 'runtime': str(state)}
    if checkout.parent == sibling_root(safe) / 'source':
        retained_identity = state_identity(state) if current is not None else None
        require(resolve(safe, str(checkout)) == (safe, checkout, project, entry),
                'Runtime locator requires the exact live Git registration')
        if current and 'identity' not in current:
            require(current['branch'] == entry['branch'], 'Unpinned runtime locator branch does not match Git')
            require('retirement_oid' not in current or current['retirement_oid'] == text(['git', 'rev-parse', 'HEAD'], checkout),
                    'Unpinned runtime locator retirement revision does not match Git')
        require(current or not state.exists() or not any(state.iterdir()),
                'Existing runtime has no ownership locator; retain it')
        state.mkdir(parents=True, exist_ok=True, mode=0o700)
        canonical_directory(state)
        record.update(main=str(safe), identity=state_identity(state))
        require(retained_identity is None or retained_identity == record['identity'],
                'Runtime directory changed before pinning; retain locator and runtime')
    elif current is not None and 'identity' in current:
        record.update(main=current['main'], identity=current['identity'])
    previous_managed = current.get('managed_runtime') if current is not None else None
    if previous_managed is not None:
        require(managed_runtime in (None, previous_managed) and current['branch'] == entry['branch']
                and text(['git', 'rev-parse', 'HEAD'], checkout) == previous_managed['revision'],
                'Managed runtime pin changed; retain locator and runtime')
        managed_runtime = previous_managed
    if managed_runtime is not None:
        require(resolve(safe, str(checkout)) == (safe, checkout, safe.name if checkout == safe else project, entry)
                and text(['git', 'rev-parse', 'HEAD'], checkout) == managed_runtime['revision'],
                'Managed runtime requires its exact live Git registration and revision')
        record['managed_runtime'] = managed_runtime
        if 'identity' not in record:
            state.mkdir(parents=True, exist_ok=True, mode=0o700)
            canonical_directory(state)
            record.update(main=str(safe), identity=state_identity(state))
    previous_oid = current.get('retirement_oid') if current is not None else None
    if previous_oid is not None:
        # An ordinary runtime write (including the down hook) must not erase the pin.
        require(current['branch'] == entry['branch'] and retirement_oid in (None, previous_oid),
                'Runtime retirement pin changed; retain locator and runtime')
        retirement_oid = previous_oid
    if retirement_oid is not None:
        require(valid_oid(retirement_oid), 'Invalid locator retirement revision')
        record['retirement_oid'] = retirement_oid
    if current != record:
        require(locator_record(state, safe, checkout, project) == current,
                'Runtime locator changed before pinning; retain locator and runtime')
        write_private(state / 'locator.json', json.dumps(record) + '\n')


def git_path(root, option):
    return Path(text(['git', 'rev-parse', '--path-format=absolute', option], root))


def resolve(root, selector=None, removed=False):
    entries = registrations(root)
    safe = canonical_directory(Path(entries[0]['path']))
    common = git_path(root, '--git-common-dir')
    require(common.resolve() == common == git_path(safe, '--git-common-dir')
            and git_path(safe, '--show-toplevel') == safe, 'Canonical Git checkout identity mismatch')
    if selector is None:
        return safe, safe, safe.name, entries[0]
    found = [entry for entry in entries if selector in
             (entry['path'], entry['branch'], Path(entry['path']).name)]
    require(len(found) <= 1, 'Ambiguous worktree; use the exact registered path')
    require(found or (removed and Path(selector).is_absolute() and str(Path(selector)) == selector),
            'Expected a registered worktree or exact retired absolute path')
    checkout = canonical_directory(Path(found[0]['path'] if found else selector))
    if found:
        require(checkout.is_dir() and git_path(checkout, '--show-toplevel') == checkout
                and git_path(checkout, '--git-common-dir') == common, 'Registered Git checkout identity mismatch')
    else:
        require(not checkout.exists(), 'Unregistered source exists; retain it')
    if checkout == safe:
        return safe, safe, safe.name, entries[0]
    project = identity(safe, checkout)
    state, scratch = runtime_paths(safe, checkout, project)
    locator = locator_entry(state, safe, checkout, project)
    retiring = locator_entry(state, safe, checkout, project, retiring=True)
    if retiring is not None:
        require(not found and locator is None and not (scratch and scratch.exists()),
                'Retirement locator conflicts with live source or runtime state')
        require(not state.exists() or not any(state.iterdir()), 'Retiring runtime is not empty; retain it')
        locator = retiring
    if not found and locator is None:
        require(not state.exists() and not (scratch and scratch.exists()),
                'Unregistered path lacks exact runtime locator')
    return safe, checkout, project, found[0] if found else locator

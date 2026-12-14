"""Resolve native Git registrations and their pinned runtime locations."""
import hashlib
import json
from pathlib import Path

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


def locator_entry(state, safe, checkout, project, *, retiring=False, retirement_oid=None):
    locator = retiring_locator(state) if retiring else state / 'locator.json'
    if not regular_file(locator):
        return None
    entry = json.loads(locator.read_text())
    require(isinstance(entry, dict) and entry.get('path') == str(checkout) and entry.get('project') == project
            and isinstance(entry.get('branch'), str)
            and entry.get('runtime', str(safe / 'var/worktrees' / project)) == str(state), 'Locator identity mismatch')
    if entry['branch']:
        text(['git', 'check-ref-format', 'refs/heads/' + entry['branch']], safe)
    if retirement_oid is not None:
        require(entry.get('retirement_oid') == retirement_oid, 'Retirement revision missing or changed; retain locator and runtime')
    return {key: entry[key] for key in ('path', 'branch')}


def pin_locator(state, entry, project, *, retirement_oid=None):
    locator = state / 'locator.json'
    record = {**entry, 'project': project, 'runtime': str(state)}
    if retirement_oid is not None:
        record['retirement_oid'] = retirement_oid
    if regular_file(locator):
        current = json.loads(locator.read_text())
        # An ordinary runtime write (including the down hook) must not erase the pin.
        if all(current.get(key) == value for key, value in record.items()):
            return
    write_private(locator, json.dumps(record) + '\n')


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

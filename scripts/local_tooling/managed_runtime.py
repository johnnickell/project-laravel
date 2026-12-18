"""Temporary bridge from Laravel's runtime policy to the managed host provider."""
import fcntl
import json
import os
from pathlib import Path
import re
import subprocess

from .preparation import (git_path, locator_record, pin_locator, resolve, retiring_locator,
                          runtime_paths, unique_fields)
from .resources import native_ids, require, text


RUNTIME = 'runtime,runtime-workflow'
INGRESS = 'ingress,ingress-workflow'
DIGESTS = ('pair', 'provider_sha256', 'cli_archive_sha256', 'cli_sha256')


def valid_tooling(value):
    return (isinstance(value, dict) and value.keys() == {*DIGESTS, 'api', 'platform', 'php'}
            and type(value['api']) is int and value['api'] == 1
            and all(isinstance(value[key], str) and re.fullmatch('[a-f0-9]{64}', value[key]) for key in DIGESTS)
            and all(isinstance(value[key], str) and value[key] for key in ('platform', 'php')))


class ManagedRuntime:
    def __init__(self, root, checkout, capabilities, recorded):
        self.root = root
        self.lock = None
        self.launcher = Path(os.environ.get('FIGHT_TOOLING_LAUNCHER') or Path.home() / '.fight-php-tooling/fight-tooling')
        require(self.launcher.is_absolute() and self.launcher.is_file() and os.access(self.launcher, os.X_OK),
                'Managed runtime needs the installed Agent OS fight-tooling launcher; restore the verified supplier kit')
        requested = os.environ.get('FIGHT_TOOLING_PAIR') or None
        if recorded is not None:
            require(valid_tooling(recorded) and requested in (None, recorded['pair']),
                    'Managed runtime needs its exact recorded tooling pair; retain the locator')
            requested = recorded['pair']
        output = subprocess.check_output([self.launcher, 'discover', requested or 'active', '1', capabilities], cwd=root)
        advertised = json.loads(output, object_pairs_hook=unique_fields)
        require(isinstance(advertised, dict), 'Invalid identity from Agent OS fight-tooling; restore a verified pair')
        self.tooling = {key: advertised.get(key) for key in (*DIGESTS, 'api', 'platform', 'php')}
        require(valid_tooling(self.tooling) and requested in (None, self.tooling['pair'])
                and (recorded is None or self.tooling == recorded),
                'Runtime provider or CLI identity changed; restore the recorded pair')
        # Lock the already existing Git worktree directory, not a disposable runtime path.
        self.lock = os.open(git_path(checkout, '--git-dir'), os.O_RDONLY | os.O_DIRECTORY)
        try:
            fcntl.flock(self.lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            self.close()
            raise

    def close(self):
        if self.lock is not None:
            os.close(self.lock)
            self.lock = None

    def __del__(self):
        self.close()

    @property
    def descriptors(self):
        return (self.lock,)

    def call(self, action, *arguments):
        capabilities = INGRESS if action == 'supplier' else RUNTIME
        output = subprocess.check_output([self.launcher, 'run', self.tooling['pair'], '1', capabilities,
                                          self.root / 'scripts/runtime-provider.php', action, *arguments],
                                         cwd=self.root, pass_fds=self.descriptors)
        return json.loads(output)

    def supplier(self, source):
        require(self.call('supplier', source) == str(source), 'Use the exact canonical ingress supplier checkout')
        return source  # Do not substitute code from a different supplier checkout.


def admit(root, selection, selector=None, *, ingress=False, retirement=False):
    safe, checkout, project, entry, isolated = selection
    state, _ = runtime_paths(safe, checkout, project)
    current = locator_record(state, safe, checkout, project)
    opted_in = os.environ.get('FIGHT_MANAGED_RUNTIME') == '1'
    final = locator_record(state, safe, checkout, project, retiring=True) if isolated else None
    recorded = (current or final or {}).get('managed_runtime')
    require(current is not None or final is not None or not state.exists() or not any(state.iterdir()),
            'Runtime locator is missing; retain the runtime state')
    if not opted_in and recorded is None:
        return None
    require(not retirement, 'Managed source and Docker data retirement are not qualified; use ordinary down to stop Docker')
    require(final is None and entry is not None and checkout.is_dir() and not (current and current.get('retirement_oid')),
            'Managed runtime needs an exact live registration without a retirement pin; retain the recovery state')
    revision = text(['git', 'rev-parse', 'HEAD'], checkout)
    require(recorded is None or (current['branch'] == entry['branch'] and recorded['revision'] == revision),
            'Recorded managed runtime branch or revision changed; restore the original identity')
    managed = ManagedRuntime(root, checkout, RUNTIME + (',' + INGRESS if ingress else ''),
                             recorded['tooling'] if recorded is not None else None)
    selection_proof = managed.call('select', selector or str(checkout), checkout)
    require(selection_proof['main'] == str(safe) and selection_proof['entry'] == entry
            and (not isolated or selection_proof['project'] == project), 'Managed and Laravel checkout selections disagree')
    require(locator_record(state, safe, checkout, project) == current
            and text(['git', 'rev-parse', 'HEAD'], checkout) == revision,
            'Managed runtime identity changed during admission; retain the locator')
    managed.record = {'tooling': managed.tooling, 'revision': revision}
    managed.original = current
    return managed


def bind(managed, selection):
    safe, checkout, project, entry, _ = selection
    state, _ = runtime_paths(safe, checkout, project)
    require(locator_record(state, safe, checkout, project) == managed.original,
            'Managed runtime locator changed before pinning; retain the runtime state')
    if not (managed.original or {}).get('managed_runtime'):
        require(not any(native_ids(safe, kind, project) for kind in ('containers', 'networks', 'volumes')),
                'Unpinned Docker runtime or data exists; retain it and use a fresh managed checkout')
    pin_locator(state, safe, checkout, entry, project, managed_runtime=managed.record)
    managed.original = locator_record(state, safe, checkout, project)
    require(managed.original and managed.original.get('managed_runtime') == managed.record,
            'Managed runtime locator could not be verified after pinning')


def recheck(managed, selection):
    safe, checkout, project, entry, isolated = selection
    state, _ = runtime_paths(safe, checkout, project)
    require(resolve(safe, str(checkout)) == (safe, checkout, project if isolated else safe.name, entry)
            and text(['git', 'rev-parse', 'HEAD'], checkout) == managed.record['revision']
            and locator_record(state, safe, checkout, project) == managed.original,
            'Managed runtime identity changed before the Docker effect; retain the locator')

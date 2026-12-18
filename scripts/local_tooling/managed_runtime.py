"""Temporary bridge from Laravel's runtime policy to the managed host provider."""
import fcntl
import json
import os
from pathlib import Path
import re
import subprocess
import sys

from .preparation import (canonical_directory, git_path, locator_record, pin_locator, resolve,
                          runtime_paths, unique_fields)
from .resources import native_ids, require, text


RUNTIME = 'runtime,runtime-workflow'
INGRESS = 'ingress,ingress-workflow'
MOUNTS = 'retirement,consumer-recheck,configured-mounts,protected-files'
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
        self.tooling = self.discover(requested or 'active', capabilities)
        require(valid_tooling(self.tooling) and requested in (None, self.tooling['pair'])
                and (recorded is None or self.tooling == recorded),
                'Runtime provider or CLI identity changed; restore the recorded pair')
        # Lock the already existing Git worktree directory, not a disposable runtime path.
        if checkout is not None:
            self.lock = os.open(git_path(checkout, '--git-dir'), os.O_RDONLY | os.O_DIRECTORY)
            try:
                fcntl.flock(self.lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except OSError:
                self.close()
                raise

    def discover(self, pair, capabilities):
        output = subprocess.check_output([self.launcher, 'discover', pair, '1', capabilities], cwd=self.root)
        advertised = json.loads(output, object_pairs_hook=unique_fields)
        require(isinstance(advertised, dict), 'Invalid identity from Agent OS fight-tooling; restore a verified pair')
        return {key: advertised.get(key) for key in (*DIGESTS, 'api', 'platform', 'php')}

    def require_mount_guard(self):
        require(self.discover(self.tooling['pair'], MOUNTS) == self.tooling,
                'Retirement needs the exact recorded pair with protected-files; restore qualified supplier tooling')

    def close(self):
        if self.lock is not None:
            os.close(self.lock)
            self.lock = None

    def __del__(self):
        self.close()

    @property
    def descriptors(self):
        return (self.lock,) if self.lock is not None else ()

    def call(self, action, *arguments):
        capabilities = {'supplier': INGRESS, 'check-mounts': MOUNTS}.get(action, RUNTIME)
        output = subprocess.check_output([self.launcher, 'run', self.tooling['pair'], '1', capabilities,
                                          self.root / 'scripts/runtime-provider.php', action, *arguments],
                                         cwd=self.root, pass_fds=self.descriptors)
        return json.loads(output)

    def consumers(self, paths, safe, *, locator=None):
        targets = [path for path in dict.fromkeys(paths) if path and canonical_directory(path).exists()]
        if locator is not None:
            targets.append(locator)
        if targets:
            require(self.call('check-mounts', safe, sys.executable, *targets) is True,
                    'Managed consumer check did not qualify protected paths')

    def supplier(self, source):
        require(self.call('supplier', source) == str(source), 'Use the exact canonical ingress supplier checkout')
        return source  # Do not substitute code from a different supplier checkout.


def admit(root, selection, selector=None, *, ingress=False, recovery=False):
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
    live = checkout.is_dir()
    locator = current or final
    pinned = locator and locator.get('retirement_oid')
    require(entry is not None and ((live and not pinned) or (recovery and (live or (recorded and pinned)))),
            'Managed runtime needs an exact live registration or pinned retirement identity; retain the recovery state')
    revision = text(['git', 'rev-parse', 'HEAD'], checkout) if live else pinned
    require((not pinned or pinned == revision) and
            (recorded is None or (locator['branch'] == entry['branch'] and recorded['revision'] == revision)),
            'Recorded managed runtime branch or revision changed; restore the original identity')
    capabilities = RUNTIME + (',' + INGRESS if ingress else '')
    managed = ManagedRuntime(root, checkout if live else None, capabilities,
                             recorded['tooling'] if recorded is not None else None)
    if live:
        selection_proof = managed.call('select', selector or str(checkout), checkout)
        require(selection_proof['main'] == str(safe) and selection_proof['entry'] == entry
                and (not isolated or selection_proof['project'] == project), 'Managed and Laravel checkout selections disagree')
    require(locator_record(state, safe, checkout, project, retiring=final is not None) == locator
            and (not live or text(['git', 'rev-parse', 'HEAD'], checkout) == revision),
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

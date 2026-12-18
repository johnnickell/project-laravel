"""Guard native Worktrunk removal independently of disposable Docker teardown."""
import json
from pathlib import Path
import shutil
import subprocess

from .managed_runtime import admit, bind
from .preparation import locator_entry, locator_record, pin_locator, resolve, retiring_locator, runtime_paths
from .source import consumers, protections
from .resources import native_ids, query, registrations, regular_file, require, run, text
from .runtime import down, image_tags, selected


DOWN_HOOK = '{{ primary_worktree_path }}/bin/down --worktree {{ worktree_path }}'


def removal_hooks(safe, checkout, *, runtime_free_fixture=False):
    """Inspect effective hooks; runtime-free fixtures admit no removal hooks"""
    for directory in dict.fromkeys((safe, checkout)):
        for phase in ('pre-remove', 'post-remove'):
            hooks = query(['wt', 'hook', 'show', phase, '--format=json'], directory)
            require(isinstance(hooks, list), 'Worktrunk hook inventory unavailable')
            require(all(not runtime_free_fixture and isinstance(hook, dict) and phase == 'pre-remove' and
                        hook.get('type') == phase and hook.get('source') == 'project' and
                        hook.get('name') == 'runtime' and hook.get('template') == DOWN_HOOK
                        for hook in hooks),
                    'Unqualified Worktrunk ' + phase + ' hook in ' +
                    ('canonical' if directory == safe else 'target') +
                    ' context; source retained, ' +
                    ('runtime absence qualified' if runtime_free_fixture else 'Docker teardown completed'))


def remove(root, selector, expected_oid, delivery=None, *, runtime_free_fixture=False):
    """Qualify runtime, then one non-force native removal for delivery or owned fixtures

    Application paths qualify the finish subject before Docker teardown. Explicit runtime-free
    qualification fixtures instead require absent declarations, state and native
    resources; missing bin/down alone is never proof. This mode cannot deliver a
    published subject or remove a QA-purpose checkout and admits no removal hooks.
    Without delivery, fixtures need canonical ancestry. Caller ownership and
    live-source qualification remain required.
    """
    safe, checkout, project, entry = resolve(root, selector, removed=True)
    require(root == safe and selector == str(checkout) and checkout != safe,
            'Run finish from canonical Git checkout with the exact disposable absolute path')
    state, scratch = runtime_paths(safe, checkout, project)
    paths = (state, scratch)
    final_locator = retiring_locator(state)
    retiring = final_locator.exists()
    managed = None

    def verify_runtime(*, final=False, pinned=True):
        require(runtime_paths(safe, checkout, project) == paths, 'Runtime path changed before removal')
        revision = expected_oid if pinned and not runtime_free_fixture else None
        locator = locator_entry(state, safe, checkout, project, retiring=final, retirement_oid=revision)
        if managed:
            record = locator_record(state, safe, checkout, project, retiring=final)
            require(record and record.get('managed_runtime') == managed.record,
                    'Managed retirement identity changed; retain the locator')
        if final:
            require(resolve(safe, str(checkout), removed=True) == (safe, checkout, project, entry)
                    and locator == entry, 'Retirement locator changed before removal')
            return
        require(locator_entry(state, safe, checkout, project, retiring=True) is None,
                'Unexpected retirement locator; retain it')
        require(locator is None if runtime_free_fixture else locator == entry, 'Teardown locator changed before removal')
    require(not runtime_free_fixture or delivery is None,
            'Runtime-free fixture mode cannot replace delivery or QA runtime teardown')

    branch = entry['branch'] if entry else ''
    ref = 'refs/heads/' + branch if branch else None
    present = checkout.exists()
    require(not runtime_free_fixture or not branch.startswith('qa/'),
            'Runtime-free fixture mode cannot remove a QA-purpose ref')

    def ref_oid():
        rows = text(['git', 'for-each-ref', '--format=%(refname) %(objectname)', ref], safe).splitlines() if ref else []
        return next((row.split()[1] for row in rows if row.split()[0] == ref), '')

    def fixture_proof():
        require(text(['git', 'rev-parse', '--verify', '--end-of-options', expected_oid + '^{commit}'], safe)
                == expected_oid, 'Use the exact fixture commit OID')
        run(['git', 'merge-base', '--is-ancestor', expected_oid, 'HEAD'], safe)

    def finish_identity(live):
        require(resolve(safe, str(checkout), removed=True) == (safe, checkout, project, entry)
                and checkout.exists() == live and runtime_paths(safe, checkout, project) == paths,
                'Finish registration or runtime identity changed; retain it')
        if live:
            locator = locator_entry(state, safe, checkout, project)
            require(locator is None or locator == entry, 'Finish locator belongs to another registration; retain it')
            require(text(['git', 'rev-parse', 'HEAD'], checkout) == expected_oid,
                    'Source OID changed; retain live runtime and source')
        else:
            if not runtime_free_fixture:
                verify_runtime(final=retiring)
            if branch:
                require(not any(value['branch'] == branch for value in registrations(safe)),
                        'Surviving ref is checked out in another worktree; retain runtime and source')
        current = ref_oid()
        require(not ref or current == expected_oid or (not live and not current),
                'Exact source ref/OID changed; retain runtime and source')

    def teardown(live):
        if not runtime_free_fixture:
            if entry is not None:
                finish_identity(live)
                if delivery:
                    delivery(safe, checkout, ref)
                else:
                    fixture_proof()

            def before_effect():
                # Git removal follows verified Docker absence, never the reverse on recovery.
                require(live, 'Native runtime remains after source removal or without a locator; use separately authorized down')
                finish_identity(live)

            down(safe, str(checkout), retire=True, before_effect=before_effect)
            return
        require(not text(['git', 'remote'], safe),
                'Runtime-free fixture must be a local generated repository without remotes')
        for directory in dict.fromkeys((safe, checkout)):
            for name in ('bin/down', 'compose.yaml', 'compose.yml', 'docker-compose.yaml', 'docker-compose.yml'):
                path = directory / name
                require(not path.exists() and not path.is_symlink(),
                        'Runtime-free fixture has an application lifecycle declaration; use its owning teardown')
        for path in filter(None, (*paths, final_locator)):
            require(not path.exists() and not path.is_symlink(),
                    'Runtime-free fixture has generated runtime state; use its owning teardown')
        for kind in ('containers', 'volumes', 'networks'):
            require(not native_ids(safe, kind, project),
                    'Runtime-free fixture has native project ' + kind + '; use its owning teardown')
        tags = text(['docker', 'image', 'ls', '--format', '{{.Repository}}:{{.Tag}}'], safe).splitlines()
        require(not any(tag.startswith(project + '-') for tag in tags),
                'Runtime-free fixture has task image tags; use its owning teardown')
        builders = text(['docker', 'buildx', 'ls', '--format', '{{.Name}}'], safe).splitlines()
        cache = text(['docker', 'volume', 'ls', '-q', '--filter',
                      'name=^buildx_buildkit_' + project + '0_state$'], safe)
        require(project not in builders and not cache,
                'Runtime-free fixture has a task builder/cache; use its owning teardown')

    teardown(present)
    if entry is None:
        require(not any(path and (path.exists() or path.is_symlink()) for path in (*paths, final_locator)),
                'Unlocated generated configuration remains; inspect exact state, never infer retirement')
        require(not checkout.exists() and not checkout.is_symlink() and
                str(checkout) not in [value['path'] for value in registrations(safe)],
                'No locator; original source path/registration must remain absent')
        # Absence is a no-op, not proof of prior ownership or publication.
        print(json.dumps({'project': project, 'eligible_closeout': False, 'already_absent': True,
                          'source_absent': True, 'registration_absent': True, 'runtime_absent': True,
                          'config_absent': True, 'branch_outcome': 'not_observed'}))
        return 0
    require(not Path.cwd().resolve().is_relative_to(checkout),
            'Main/current checkout is never disposable; runtime qualification completed')
    if not runtime_free_fixture:
        selection = selected(safe, str(checkout), removed=True)
        managed = admit(safe, selection, recovery=True)
        if managed:
            if present:
                bind(managed, selection)
            managed.require_mount_guard()
    check_consumers = managed.consumers if managed else consumers

    def verify_docker_absent():
        require(not any(native_ids(safe, kind, project) for kind in ('containers', 'networks', 'volumes'))
                and not image_tags(safe, project), 'Selected Docker resources reappeared; retain recovery state')

    def complete(branch_outcome='already_absent'):
        def postconditions():
            entries = registrations(safe)
            require(not checkout.exists() and not checkout.is_symlink() and
                    not any(value['path'] == str(checkout) or (branch and value['branch'] == branch)
                            for value in entries),
                    'Worktrunk retained/recreated source or registered owner; inspect actual outcome, never force')
            require(ref_oid() == (expected_oid if branch_outcome == 'retained_unmerged' else ''),
                    'Worktrunk ref postcondition changed; source/config closeout incomplete')

        postconditions()
        verify_runtime(final=retiring)
        # Recheck proof, native runtime and both generated paths after Git changes.
        if runtime_free_fixture:
            fixture_proof()
        teardown(False)
        if not retiring:
            for path in filter(None, (scratch, state)):
                if not path.exists():
                    continue
                protections(path, safe)
                check_consumers((path,), safe)
                postconditions()
                verify_runtime()
                if path == scratch:
                    shutil.rmtree(path)
                    continue
                for child in state.iterdir():
                    if child.name == 'locator.json':
                        continue
                    verify_runtime()
                    if child.is_dir() and not child.is_symlink():
                        shutil.rmtree(child)
                    else:
                        child.unlink()
                postconditions()
                verify_runtime()
                # Move the same proof out of the directory before the final rmdir.
                (state / 'locator.json').rename(final_locator)
        if not runtime_free_fixture:
            verify_runtime(final=True)
            protections(final_locator, safe)
            if state.exists():
                protections(state, safe)
                check_consumers((state,), safe, locator=final_locator)
                postconditions()
                verify_runtime(final=True)
                state.rmdir()
            elif not managed:
                check_consumers((), safe, locator=final_locator)
                postconditions()
                verify_runtime(final=True)
            if delivery is None:
                fixture_proof()
            verify_runtime(final=True)
            if managed:
                # The runtime directory is gone. Qualify the surviving file itself,
                # not the shared parent containing unrelated runtime slots.
                identity = final_locator.lstat()
                check_consumers((), safe, locator=final_locator)
                postconditions()
                verify_docker_absent()
                verify_runtime(final=True)
                current = final_locator.lstat()
                require((identity.st_dev, identity.st_ino) == (current.st_dev, current.st_ino)
                        and regular_file(final_locator), 'Final locator changed; retain it')
            final_locator.unlink()
        require(not any(path and (path.exists() or path.is_symlink()) for path in (*paths, final_locator)),
                'Generated runtime remains')
        print(json.dumps({'project': project, 'eligible_closeout': True, 'source_absent': True,
                          'registration_absent': True, 'runtime_absent': True, 'config_absent': True,
                          'ref': ref, 'branch_outcome': branch_outcome,
                          'retained_oid': expected_oid if branch_outcome == 'retained_unmerged' else None}))
        return 0

    if present and not runtime_free_fixture:
        finish_identity(present)
        pin_locator(state, safe, checkout, entry, project)
    if not present:
        surviving_oid = ref_oid()
        if retiring or not surviving_oid:
            return complete('retained_unmerged' if surviving_oid else 'already_absent')

    def source_state():
        finish_identity(present)
        if present:
            require(not text(['git', 'status', '--porcelain', '--untracked-files=all'], checkout),
                    'Dirty/unique source retained')
            if delivery is None:
                require(not text(['git', 'ls-files', '--others', '--ignored', '--exclude-standard'], checkout),
                        'Ignored/private output remains; dispose only known temporary output after consumers end')
        else:
            require(ref and ref_oid() == expected_oid, 'Exact surviving ref changed before removal')
        if delivery is None:
            fixture_proof()

    source_state()
    if delivery:
        delivery(safe, checkout, ref)
    # Qualify installed capabilities rather than an equality-version gate. --yes
    # on remove is per-invocation consent, NOT `config approvals add --yes`.
    help_text = text(['wt', 'remove', '--help'], safe)
    require(all(option in help_text for option in ('--yes', '--foreground', '--format')),
            'Installed Worktrunk lacks qualified noninteractive removal support')
    # Re-read complete effective pre/post hooks in BOTH contexts immediately before
    # the native effect, using the same inherited config/environment as removal.
    removal_hooks(safe, checkout if present else safe, runtime_free_fixture=runtime_free_fixture)
    # Runtime/hook inventory is native work too: recheck source ownership last.
    if runtime_free_fixture:
        teardown(present)
    if delivery:
        delivery(safe, checkout, ref)
    if present:
        protections(checkout, safe)
    for path in filter(None, paths):
        if path.exists():
            protections(path, safe)
    source_state()
    target = str(checkout) if present else branch
    require(target, 'No exact native removal target')
    if present and not runtime_free_fixture:
        verify_runtime(pinned=False)
        pin_locator(state, safe, checkout, entry, project, retirement_oid=expected_oid)
    verify_runtime()
    check_consumers((checkout, *paths), safe)
    if managed:
        verify_docker_absent()
    source_state()
    verify_runtime()
    result = subprocess.run(['wt', 'remove', '--foreground', '--format=json', '--yes', '--', target],
                            cwd=safe, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, text=True, timeout=120,
                            pass_fds=managed.descriptors if managed else ())
    require(result.returncode == 0, 'Worktrunk removal failed; inspect partial effects without force')
    # Exit zero alone includes declined/raced/failed native ref effects. Admit
    # only the exact foreground result and separately prove live postconditions.
    results = json.loads(result.stdout)
    require(isinstance(results, list) and len(results) == 1 and isinstance(results[0], dict),
            'Unknown Worktrunk removal result; inspect partial effects')
    actual = results[0]
    require(actual.get('kind') == ('worktree' if present else 'branch_only') and
            actual.get('branch') == branch and actual.get('branch_checked_out_at', 'unknown') is None and
            (actual.get('path') == str(checkout) if present else
             actual.get('detached_worktree', 'unknown') is None and isinstance(actual.get('pruned'), bool)) and
            actual.get('branch_outcome') in ('deleted', 'retained_unmerged'),
            'Unqualified Worktrunk removal outcome; inspect actual source/ref/registration, never force')
    return complete(actual['branch_outcome'])

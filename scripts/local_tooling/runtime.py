"""Explicit checkout-scoped Compose operations; shared caches are never pruned."""
import argparse
import json
import os
from pathlib import Path
import subprocess
import sys

from .managed_runtime import admit, bind, recheck
from .preparation import git_path, locator_entry, locator_record, pin_locator, resolve, retiring_locator, runtime_paths
from .resources import Hold, native_ids, query, require, run, text, write_private


POSTGRES_DATA_GUARD = 'postgres-data-guard'


def configuration(root):
    return json.loads((root / 'etc/local-tooling.json').read_text())


def environment():
    return {key: value for key, value in os.environ.items() if not key.startswith('COMPOSE_')}


def selected(root, selector=None, main=False, removed=False):
    if selector is None and not main:
        selector = str(git_path(root, '--show-toplevel'))
    safe, checkout, project, entry = resolve(root, selector, removed)
    isolated = checkout != safe
    if not isolated:
        project = configuration(safe)['project']
        state, _ = runtime_paths(safe, checkout, project)
        locator_entry(state, safe, checkout, project)
    return safe, checkout, project, entry, isolated


def compose(root, selection, managed):
    safe, checkout, project, entry, isolated = selection
    require(checkout.is_dir(), 'Selected source is absent')
    for relative in ('vendor', 'var', 'client/node_modules'):
        base = checkout / relative
        require(not base.is_symlink() and (not base.exists() or base.is_dir()), 'Mutable tree must belong to this checkout: ' + relative)
        if base.exists():
            for directory, directories, files in os.walk(base, followlinks=False):
                for name in directories + files:
                    path = Path(directory) / name
                    require(not path.is_symlink() or path.resolve().is_relative_to(checkout),
                            'Mutable-tree symlink escapes this checkout')
    state, _ = runtime_paths(safe, checkout, project)
    env = environment()
    env.update({key: value.format(project=project, checkout=checkout, uid=os.getuid(), gid=os.getgid())
                for key, value in configuration(root).get('environment', {}).items()})
    env['FIGHT_CHECKOUT'] = str(checkout)
    env['FIGHT_PROJECT'] = project
    env['FIGHT_UID'] = str(os.getuid())
    env['FIGHT_GID'] = str(os.getgid())
    # Keep explicit configuration independent of ambient overrides and .env discovery.
    args = ['docker', 'compose', '--project-directory', str(checkout), '--project-name', project,
            '--env-file', str(checkout / '.env') if not isolated and (checkout / '.env').is_file() else '/dev/null',
            '--file', str(checkout / 'compose.yaml')]
    # Ownership overrides apply even to services only started under an explicit profile.
    model = query([*args, '--profile', '*', 'config', '--format=json'], checkout, env)
    require(not any(value.get('external') for group in ('volumes', 'networks')
                    for value in model.get(group, {}).values()), 'Shared external resources require a separate operator')
    services = {}
    common = Path(text(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'], checkout))
    for name, value in model['services'].items():
        settings = {'labels': {'io.fight.checkout': str(checkout)}}
        if value.get('build'):
            settings['image'] = project + '-' + name
            settings['build'] = {'labels': {'io.fight.checkout': str(checkout)}}
        if isolated and value.get('ports'):
            settings['ports'] = '!override ' + json.dumps([
                {'target': port['target'], 'published': '0', 'host_ip': '127.0.0.1',
                 'protocol': port.get('protocol', 'tcp')} for port in value['ports']])
        mounts = []
        for mount in value.get('volumes', []):
            if mount['type'] == 'bind':
                source = Path(mount['source'])
                require(source.resolve() == source and source.is_relative_to(checkout),
                        'Source configuration references aliased or foreign storage')
        if value.get('build') and configuration(root).get('mount_git', True) and (checkout / '.git').is_file():
            mounts.append({'type': 'bind', 'source': str(common), 'target': str(common), 'read_only': True})
        if mounts:
            settings['volumes'] = mounts
        services[name] = settings
    override = ['services:']
    for name, settings in services.items():
        override.append('  ' + name + ':')
        for key, value in settings.items():
            override.append('    ' + key + ': ' + (value if key == 'ports' else json.dumps(value)))
    for group in ('volumes', 'networks'):
        if model.get(group):
            override.append(group + ':')
            for name in model[group]:
                # Older down callers must refuse before they can sweep PostgreSQL data.
                owner = ('io.fight.protected-checkout' if group == 'volumes' and name == POSTGRES_DATA_GUARD
                         else 'io.fight.checkout')
                override += ['  ' + name + ':', '    name: ' + json.dumps(project + '_' + name),
                             '    labels: ' + json.dumps({owner: str(checkout)})]
    guard(safe, checkout, project)
    if managed:
        bind(managed, selection)
    else:
        pin_locator(state, safe, checkout, entry, project)
    write_private(state / 'override.yaml', '\n'.join(override) + '\n')
    args += ['--file', str(state / 'override.yaml')]
    return args, env


def container_inventory(root):
    # Concurrent unrelated --rm jobs may disappear between native list/inspect.
    # Retry only after a fresh list proves that exact race; an unchanged failing
    # inventory remains an error, never evidence of absence.
    for attempt in range(3):
        ids = text(['docker', 'ps', '-aq'], root).splitlines()
        try:
            return query(['docker', 'inspect', *ids], root) if ids else []
        except Hold:
            current = text(['docker', 'ps', '-aq'], root).splitlines()
            require(set(ids) != set(current), 'Docker container inventory unavailable')
    raise Hold('Docker container inventory changed repeatedly; retry after concurrent jobs finish')


def guard(root, checkout, project, *, retire_data=False):
    containers = container_inventory(root)
    owned = set()
    for container in containers:
        labels = container['Config'].get('Labels') or {}
        if labels.get('com.docker.compose.project') != project:
            continue
        require(labels.get('io.fight.checkout') == str(checkout), 'Unknown/foreign project container; retain it')
        require(all(Path(m['Source']).resolve() == checkout for m in container['Mounts']
                    if m['Type'] == 'bind' and m['Destination'] == '/app'), 'Project container mounts another checkout')
        owned.add(container['Id'])
    qualified = {'containers': owned}
    marker = project + '_' + POSTGRES_DATA_GUARD
    for kind in ('volumes', 'networks'):
        resources = native_ids(root, kind, project)
        qualified[kind] = set(resources)
        if kind == 'volumes' and marker not in resources:
            require(marker not in text(['docker', 'volume', 'ls', '-q', '--filter', 'name=^' + marker + '$'],
                                       root).splitlines(), 'Foreign PostgreSQL data guard; retain it')
        for resource in resources:
            value = query(['docker', kind[:-1], 'inspect', resource], root)[0]
            labels = value.get('Labels') or {}
            if kind == 'volumes' and resource == marker:
                require(labels.get('com.docker.compose.volume') == POSTGRES_DATA_GUARD and
                        labels.get('io.fight.protected-checkout') == str(checkout) and
                        'io.fight.checkout' not in labels and value.get('Driver') == 'local' and
                        not value.get('Options'), 'Unknown PostgreSQL data guard; retain it')
            else:
                require(labels.get('io.fight.checkout') == str(checkout),
                        'Unknown/foreign project ' + kind + '; retain it')
            if kind == 'volumes':
                if retire_data:
                    require(value.get('Driver') == 'local' and not value.get('Options'),
                            'Custom or unknown volume device; retain project storage')
                require(not any(c['Id'] not in owned and any(m.get('Name') == value['Name']
                        for m in c['Mounts']) for c in containers), 'Volume has a foreign/stopped consumer')
            else:
                require(not any(c['Id'] not in owned and any(n.get('NetworkID') == value['Id']
                        for n in c['NetworkSettings']['Networks'].values()) for c in containers),
                        'Network has a foreign/stopped consumer')
    return qualified


def image_tags(root, project):
    expected = {project + '-' + role + ':latest' for role in configuration(root).get('images', [])}
    return expected & set(text(['docker', 'image', 'ls', '--format', '{{.Repository}}:{{.Tag}}'], root).splitlines())


def down(root, selector=None, retire=False, *, before_effect=None):
    selection = selected(root, selector, main=True, removed=True)
    safe, checkout, project, entry, isolated = selection
    require(not retire or (isolated and selector), 'Only an explicitly selected worktree can be retired')
    state, _ = runtime_paths(safe, checkout, project)
    guard(safe, checkout, project)
    # A source-free model uses native project labels for orphan discovery. No secrets or live source needed.
    kinds = ('containers', 'networks', 'volumes') if retire else ('containers', 'networks')
    if not any(native_ids(safe, kind, project) for kind in kinds) and not (retire and image_tags(root, project)):
        print('No active project runtime to stop; named data or images may be retained' if not retire
              else 'Runtime already absent; shared images and caches retained', flush=True)
        return
    require(entry is not None, 'Native runtime remains without an exact locator; retain it')
    require(not retiring_locator(state).exists() or not isolated,
            'Native runtime reappeared after final retirement began; inspect it')
    managed = admit(root, selection, selector, recovery=True)
    managed_retire = managed is not None and retire
    require(not managed or checkout.is_dir(), 'Native runtime remains after source removal; preserve recovery state')

    def effect(argv, cwd=safe, *, resources=None, verify=None, **kwargs):
        if before_effect:
            before_effect()
        if managed:
            recheck(managed, selection)
            qualified = guard(safe, checkout, project, retire_data=managed_retire)
            if resources:
                kind, ids = resources
                require(set(ids) <= qualified[kind], 'Docker effect target changed; retain remaining resources')
        if verify:
            verify()
        run(argv, cwd, pass_fds=managed.descriptors if managed else (), **kwargs)

    if managed:
        bind(managed, selection)
    legacy = configuration(root).get('legacy_down', [])
    if legacy:
        effect([*legacy, str(checkout)], root)
    if before_effect:
        before_effect()
    if not managed and checkout.is_dir():
        pin_locator(state, safe, checkout, entry, project)
    # Managed retirement removes exact qualified objects; Compose --volumes
    # also removes anonymous storage not proved disposable by Laravel.
    if not managed_retire:
        cleanup = state / 'down.json'
        write_private(cleanup, json.dumps({'services': {}, 'name': project}) + '\n')
        command = ['docker', 'compose', '--project-directory', str(safe), '--project-name', project,
                   '--env-file', '/dev/null', '--file', str(cleanup), 'down', '--remove-orphans']
        if retire:
            command.append('--volumes')
        effect(command, env=environment())
    # Native Compose omits labeled plain `docker run` jobs such as docs previews.
    # Requalify ownership before retiring the exact remaining project containers.
    remaining = sorted(guard(safe, checkout, project)['containers'])
    if remaining:
        effect(['docker', 'container', 'stop', *remaining], resources=('containers', remaining))
        verified = guard(safe, checkout, project)['containers']
        require(not (verified - set(remaining)), 'New project containers appeared during teardown')
        remaining = sorted(verified)
        if remaining:
            effect(['docker', 'container', 'rm', *remaining], resources=('containers', remaining))
    # Empty models cannot enumerate declared volumes/networks: retire remaining exact native objects.
    for kind in ('networks', 'volumes'):
        if kind == 'volumes' and not retire:
            continue
        # Keep the legacy refusal in place until every owned data volume is gone.
        marker = project + '_' + POSTGRES_DATA_GUARD
        for resource in sorted(native_ids(safe, kind, project), key=lambda name: name == marker):
            guard(safe, checkout, project)
            effect(['docker', kind[:-1], 'rm', resource], resources=(kind, [resource]))
    for kind in ('containers', 'networks', 'volumes'):
        if kind != 'volumes' or retire:
            require(not native_ids(safe, kind, project), 'Remaining project resources: ' + kind)
    if retire:
        for tag in sorted(image_tags(root, project)):
            def verify_tag():
                containers = container_inventory(safe)
                image = query(['docker', 'image', 'inspect', tag], safe)[0]
                require((image['Config'].get('Labels') or {}).get('io.fight.checkout') == str(checkout)
                        and not any(value['Image'] == image['Id'] for value in containers),
                        'Unqualified task image or surviving image consumer; retain tag')

            effect(['docker', 'image', 'rm', tag], verify=verify_tag if managed_retire else None)
        require(not image_tags(root, project), 'Remaining task image tags')
    print('Runtime retired; shared images and build caches retained' if retire
          else 'Runtime stopped; named data volumes and images retained', flush=True)


def main(root):
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('up', 'down', 'docker', 'inspect', 'finish', 'image-name'))
    parser.add_argument('--worktree')
    parser.add_argument('--build-only', action='store_true')
    parser.add_argument('--retire', action='store_true', help='Also retire owned worktree volumes and image tags')
    parser.add_argument('--task', help='Actual TASK identity for an enrolled new worktree')
    parser.add_argument('--mailpit-inbox', metavar='URL', help='Offer this checkout’s exact authorized HTTPS inbox')
    parser.add_argument('--horizon-ui', metavar='URL', help='Offer main’s exact authorized HTTPS Horizon UI')
    parser.add_argument('--outcome')
    parser.add_argument('--published-oid')
    parser.add_argument('--pr')
    raw = sys.argv[1:]
    is_exec = raw[:1] == ['exec']
    if is_exec:
        raw = ['docker', 'compose', 'run', '--rm', '-T', 'api', *raw[1:]]
    args, argv = parser.parse_known_args(raw)
    offer_tools = args.mailpit_inbox is not None or args.horizon_ui is not None
    require(not offer_tools or (args.action == 'up' and not args.build_only),
            'Browser tools can only be offered during full startup')
    if args.action == 'image-name':
        require(len(argv) == 1 and argv[0].replace('-', '').isalnum(), 'Expected one image role')
        print(selected(root, args.worktree)[2] + '-' + argv[0])
        return 0
    if args.action == 'down':
        require(not argv, 'Unexpected down arguments')
        down(root, args.worktree, args.retire)
        return 0
    require(not args.retire, '--retire is only supported by down')
    if args.action == 'finish':
        require(not argv and args.worktree and args.outcome and args.published_oid and args.pr,
                'finish requires --worktree, --outcome, --published-oid and --pr')
        from .worktrunk import remove
        from .publication import published
        def delivery(safe, checkout, ref):
            project = resolve(safe, str(checkout), removed=True)[2]
            state, scratch = runtime_paths(safe, checkout, project)
            disposable = (checkout, state, scratch, retiring_locator(state))
            outcome = Path(args.outcome)
            require(ref and outcome.is_absolute() and outcome.resolve() == outcome and outcome.is_file()
                    and not any(path and outcome.is_relative_to(path) for path in disposable),
                    'Use an exact durable outcome outside disposable source and runtime, and a published branch')
            published({'safe': str(safe), 'ref': ref}, args.published_oid, ref, args.pr)
        return remove(root, args.worktree, args.published_oid, delivery)
    if args.action == 'docker' and argv[:1] != ['compose']:
        managed = None
        if argv[:1] in (['ps'], ['run']):
            selection = selected(root, args.worktree)
            safe, checkout, project, entry, isolated = selection
            managed = admit(root, selection, args.worktree)
            guard(safe, checkout, project)
        if argv[:1] == ['ps']:
            argv = ['ps', '--filter', 'label=com.docker.compose.project=' + project, *argv[1:]]
        if argv[:1] == ['run']:
            if managed:
                bind(managed, selection)
            options = ['--label', 'com.docker.compose.project=' + project,
                       '--label', 'io.fight.checkout=' + str(checkout)]
            if configuration(root).get('mount_git', True) and (checkout / '.git').is_file():
                common = text(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'], checkout)
                options += ['--mount', 'type=bind,source=' + common + ',target=' + common + ',readonly']
            argv = ['run', *options, *argv[1:]]
        return subprocess.run(['docker', *argv], cwd=root, pass_fds=managed.descriptors if managed else ()).returncode
    if args.action == 'inspect':
        require(not argv, 'Unexpected inspect arguments')
        selection = selected(root, args.worktree, removed=True)
        safe, checkout, project, entry, isolated = selection
        state, _ = runtime_paths(safe, checkout, project)
        recovering = (locator_record(state, safe, checkout, project) or {}).get('retirement_oid') or not checkout.is_dir()
        managed = admit(root, selection, args.worktree, recovery=True) if entry else None
        if checkout.is_dir() and not recovering:
            compose(root, selection, managed)
        else:
            guard(safe, checkout, project)
        locator = retiring_locator(state) if isolated and retiring_locator(state).exists() else state / 'locator.json'
        kinds = ('containers', 'networks', 'volumes')
        resources = (managed.call('inspect', safe, checkout, project, state)['resources'] if managed
                     else {kind: native_ids(safe, kind, project) for kind in kinds})
        print(json.dumps({'checkout': str(checkout), 'project': project, 'runtime': str(state),
            'locator': str(locator) if locator.is_file() else None,
            'branch': entry['branch'] if entry else None,
            'revision': text(['git', 'rev-parse', 'HEAD'], checkout) if checkout.is_dir() else None,
            'resources': {kind: resources[kind] for kind in kinds}}))
        return 0
    selection = selected(root, args.worktree, main=args.action == 'up')
    safe, checkout, project, entry, isolated = selection
    provider = None
    if args.action == 'up':
        from .ingress_client import supplier

        require(not argv, 'Unexpected up arguments')
        require(args.horizon_ui is None or not isolated, 'Horizon HTTPS is for main only')
        if configuration(checkout).get('https_preview'):
            provider = supplier()
    managed = admit(root, selection, args.worktree, ingress=provider is not None)
    if managed and provider is not None:
        managed.supplier(provider)
    command, env = compose(root, selection, managed)
    descriptors = managed.descriptors if managed else ()
    if is_exec:
        for directory in ('var/cache/laravel', 'var/cache/phpunit'):
            (checkout / directory).mkdir(parents=True, exist_ok=True)
    if args.action == 'up':
        from . import browser_tools

        registered = None
        if provider is not None:
            from .ingress_client import ensure
            registered = ensure(provider, safe, checkout, args.task, pass_fds=descriptors)
        if offer_tools:
            zone, hosts = browser_tools.names(registered, project, isolated,
                                              configuration(checkout).get('https_tools', []),
                                              args.mailpit_inbox, args.horizon_ui)
            state, _ = runtime_paths(safe, checkout, project)
            overlay = browser_tools.prepare(provider, state, checkout, registered, zone, hosts)
            env['FIGHT_LOCAL_APP_URL'] = 'https://' + hosts['app']
            command += ['--file', str(overlay)]
        prepare = configuration(root).get('startup', [])
        for directory in configuration(root).get('directories', []):
            (checkout / directory).mkdir(parents=True, exist_ok=True)
        if prepare:
            run(prepare, checkout, env=env, pass_fds=descriptors)
        # Local gate evidence binds the immutable image ID. Avoid timestamped
        # attestation indexes replacing that ID when all executable layers match.
        run([*command, 'build', '--pull'], checkout,
            env={**env, 'BUILDX_NO_DEFAULT_ATTESTATIONS': '1'}, pass_fds=descriptors)
        setup = configuration(root).get('setup', [])
        if setup:
            run(setup, checkout, env=env, pass_fds=descriptors)
        if not args.build_only:
            run([*command, 'up', '--detach', '--no-build', '--wait', '--wait-timeout', '120'], checkout, env=env, pass_fds=descriptors)
            if offer_tools:
                # Validate the exact mounted configuration without advertising a route.
                run([*command, 'run', '--rm', '--no-deps', '-e', 'FIGHT_LOCAL_INGRESS=0', 'https', '-t'], checkout, env=env, pass_fds=descriptors)
                existing = container_inventory(safe)
                browser_tools.stop_gateway(existing, checkout, project, 'fight-https-preview')
                browser_tools.stop_gateway(existing, checkout, project, 'fight-preview-relay')
                run([*command, 'up', '--detach', '--no-build', '--no-deps', '--force-recreate', 'https'], checkout, env=env, pass_fds=descriptors)
                browser_tools.verify(checkout, hosts)
            else:
                browser_tools.stop_gateway(container_inventory(safe), checkout, project, 'https')
                if registered is not None:
                    from .ingress_client import preview
                    preview(provider, safe, checkout, pass_fds=descriptors)
            print('Compose ready: ' + project + '; inspect published ports with ./bin/runtime docker compose ps', flush=True)
    else:
        return subprocess.run([*command, *argv[1:]], cwd=checkout, env=env, pass_fds=descriptors).returncode
    return 0


if __name__ == '__main__':
    try:
        sys.exit(main(Path.cwd().resolve()))
    except (Hold, OSError, ValueError, KeyError, subprocess.SubprocessError) as error:
        print('Runtime incomplete: ' + str(error), file=sys.stderr)
        sys.exit(1)

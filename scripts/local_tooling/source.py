"""Source-removal guards, independent of explicit disposable Docker teardown."""
import json
import os
import re
from pathlib import Path, PurePosixPath
import stat
import subprocess
import sys

from .preparation import canonical_directory
from .resources import Hold, query, regular_file, require, text


def parent_mount_unused(container, mount, checkout, source, safe):
    """Qualify parent-only exposure without stopping unrelated application services"""
    target = str(PurePosixPath(mount['Destination']) / checkout.relative_to(source))
    require(container['State']['Running'], 'Parent source mount requires live consumer qualification')
    configured = json.dumps({key: container['Config'].get(key) for key in ('WorkingDir', 'Entrypoint', 'Cmd')})
    require(target not in configured, 'Container configuration consumes candidate source')
    # Use the configured container identity: root without ptrace capabilities
    # can have less /proc visibility than the application user. Check every
    # process and retain source if any inspection remains unavailable.
    # Return status only: no process arguments, descriptors or private data escape.
    script = r'''
for process in /proc/[0-9]*; do
    [ "$process" = "/proc/$$" ] && continue
    [ -d "$process" ] || continue
    [ -r "$process/cmdline" ] && [ -r "$process/maps" ] && [ -r "$process/fd" ] && [ -x "$process/fd" ] || exit 2
    grep -F -q -- "$1" "$process/cmdline" "$process/maps"
    status=$?
    [ "$status" -eq 0 ] && exit 3
    [ "$status" -eq 1 ] || exit 2
    for descriptor in "$process/cwd" "$process/exe" "$process"/fd/*; do
        [ -L "$descriptor" ] || continue
        value=$(readlink "$descriptor") || { [ ! -L "$descriptor" ] && continue; exit 2; }
        case "$value" in "$1"|"$1"/*) exit 3 ;; esac
    done
done
'''
    result = subprocess.run(['docker', 'exec', container['Id'],
                             'sh', '-c', script, 'source-consumer-check', target],
                            cwd=safe, capture_output=True, text=True, timeout=60)
    require(result.returncode != 3, 'Parent-mounted container consumes candidate source: ' + container['Id'][:12])
    require(result.returncode == 0,
            'Parent-mounted container process visibility unavailable with configured identity: ' + container['Id'][:12])


def readonly_docker_handles(output, safe):
    """Admit only positively identified macOS Docker file-sharing read handles"""
    records, process, descriptor = [], {}, None
    for line in output.splitlines():
        key, value = line[:1], line[1:]
        if key == 'p':
            process, descriptor = {'pid': value}, None
        elif key == 'u':
            process['uid'] = value
        elif key == 'f':
            descriptor = {'process': process, 'fd': value}
            records.append(descriptor)
        elif descriptor is not None and key in ('a', 't'):
            descriptor[key] = value
    require(records, 'Source consumer visibility unavailable')
    qualified = set()
    for record in records:
        process = record['process']
        require(record.get('a') == 'r' and record.get('t') in ('REG', 'DIR') and
                record['fd'].removeprefix('*').isdigit() and process.get('uid') == str(os.getuid()),
                'Source has active/unknown cwd, writer or reader; retain source')
        pid = process['pid']
        if pid not in qualified:
            executable = text(['ps', '-p', pid, '-o', 'comm='], safe)
            require(executable == '/System/Library/Frameworks/Virtualization.framework/Versions/A/'
                                  'XPCServices/com.apple.Virtualization.VirtualMachine.xpc/Contents/MacOS/'
                                  'com.apple.Virtualization.VirtualMachine',
                    'Source reader is not qualified Docker file sharing')
            handles = text(['lsof', '-nP', '-p', pid, '-Fn'], safe).splitlines()
            disk = Path.home() / 'Library/Containers/com.docker.docker/Data/vms/0/data/Docker.raw'
            require(disk.is_file() and 'n' + str(disk) in handles,
                    'Virtualization reader lacks actual Docker runtime backing evidence')
            qualified.add(pid)


def consumers(paths, safe, *, locator=None):
    from .runtime import container_inventory

    paths = [path for path in dict.fromkeys(paths) if path and canonical_directory(path).exists()]
    if locator is not None:
        canonical_directory(locator.parent)
        require(regular_file(locator), 'Retirement locator disappeared during consumer check')
        paths.append(locator)
    if not paths:
        return
    overlaps = []
    containers = container_inventory(safe)
    names = sorted({mount['Name'] for container in containers for mount in container['Mounts']
                    if mount['Type'] == 'volume'})
    volumes = {value['Name']: value for value in query(['docker', 'volume', 'inspect', *names], safe)} if names else {}
    require(set(names) == set(volumes), 'Docker volume mount visibility unavailable')
    # Classify all mounts before probing. Exact/child binds hold even if stopped.
    for container in containers:
        for mount in container['Mounts']:
            kind = mount['Type']
            if kind == 'tmpfs':
                continue
            if kind == 'volume':
                volume = volumes[mount['Name']]
                require(volume['Driver'] == 'local', 'Cannot prove non-local volume mount disjoint')
                options = volume.get('Options') or {}
                if not options or options.get('type') == 'tmpfs':
                    continue
                require(set(options.get('o', '').split(',')) & {'bind', 'rbind'} and options.get('device'),
                        'Cannot prove customized volume mount disjoint')
                raw = Path(options['device'])
            else:
                require(kind == 'bind', 'Unknown Docker mount type; cannot prove disjointness')
                raw = Path(mount['Source'])
            require(raw.is_absolute(), 'Docker bind source visibility unavailable')
            resolved = raw.resolve()
            for path in paths:
                if not any(path.is_relative_to(root) or root.is_relative_to(path) for root in (raw, resolved)):
                    continue
                require(raw == resolved and raw in path.parents,
                        'Exact, nested or aliased bind dependency remains; qualify the actual consumer')
                overlaps.append((container, mount, path, raw))
    for container, mount, path, raw in overlaps:
        parent_mount_unused(container, mount, path, raw, safe)
    for path in paths:
        host_consumers(path, safe)


def host_consumers(path, safe):
    target = ['+D', str(path)] if path.is_dir() else ['--', str(path)]
    result = subprocess.run(['lsof', '-nP', '-Fpuaftn', *target], cwd=safe,
                            capture_output=True, text=True, timeout=60)
    require(result.returncode in (0, 1) and not result.stderr.strip(), 'Source consumer visibility unavailable')
    # All actual container mounts/processes were checked above. Cached read-only
    # Docker VM handles are not an active task; unknown readers/writers still hold.
    if result.stdout.strip():
        readonly_docker_handles(result.stdout, safe)


def protections(checkout, safe):
    device = checkout.parent.stat().st_dev
    if sys.platform.startswith('linux'):
        for line in Path('/proc/self/mountinfo').read_bytes().splitlines():
            encoded = line.split()[4]
            mount = Path(os.fsdecode(re.sub(rb'\\([0-7]{3})', lambda m: bytes([int(m[1], 8)]), encoded)))
            require(mount != checkout and checkout not in mount.parents, 'Nested mount retained')

    def walk_error(error):
        raise error

    def check(path):
        info = path.lstat()
        require(info.st_dev == device, 'Nested filesystem retained')
        require(info.st_uid == os.getuid() and not getattr(info, 'st_flags', 0), 'Source filesystem protection/foreign owner')
        require(not stat.S_ISSOCK(info.st_mode), 'Source socket remains')
        if sys.platform == 'darwin':
            require(len(text(['ls', '-lde', str(path)], safe).splitlines()) == 1,
                    'Source ACL protection; no automatic stripping')

    check(checkout)
    if not checkout.is_dir():
        return
    for directory, dirs, files in os.walk(checkout, followlinks=False, onerror=walk_error):
        if Path(directory) != checkout:
            require(not os.path.lexists(Path(directory) / '.git'), 'Nested Git checkout retained')
        for name in dirs + files:
            check(Path(directory) / name)


if __name__ == '__main__':
    try:
        for target in sys.argv[2:]:
            host_consumers(Path(target), Path(sys.argv[1]))
    except (Hold, OSError, subprocess.SubprocessError) as error:
        sys.exit(str(error))

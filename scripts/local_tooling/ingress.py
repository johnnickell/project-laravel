"""Operate shared HTTPS for this framework's own registered worktree."""
import argparse
from pathlib import Path
import subprocess
import sys

from .managed_runtime import admit, bind
from .preparation import resolve
from .runtime import container_inventory, selected
from .resources import Hold, require


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('preview', 'certificate', 'herd-config'))
    parser.add_argument('--supplier', type=Path, help='Absolute Fight Agent OS checkout')
    parser.add_argument('--worktree', help='Exact isolated checkout path. Defaults to this linked checkout.')
    parser.add_argument('--certificate-action', choices=('setup', 'renew', 'restore', 'status', 'remove'))
    args = parser.parse_args()

    from .ingress_client import supplier as discover
    supplier = args.supplier or discover()
    require(supplier is not None, 'Select --supplier or install a local ingress supplier first')
    require(supplier.is_absolute() and supplier == supplier.resolve()
            and (supplier / 'bin/ingress').is_file(), 'Select an exact Fight Agent OS supplier checkout')
    root = Path.cwd().resolve()
    canonical = resolve(root)[0]
    selector = args.worktree or (str(root) if args.action != 'herd-config' and root != canonical else None)
    selection = selected(root, selector, main=True)
    safe, checkout, project, _, _ = selection
    if args.action == 'preview':
        require(not any(container['State']['Running']
                        and (container['Config'].get('Labels') or {}).get('com.docker.compose.project') == project
                        and (container['Config'].get('Labels') or {}).get('com.docker.compose.service') == 'https'
                        for container in container_inventory(safe)),
                'Browser-tool gateway is active; use ordinary bin/up to return to preview')
    command = [supplier / 'bin/ingress', args.action, '--consumer-root', str(safe)]
    if args.action == 'herd-config':
        require(not args.worktree, 'Herd config includes all registered previews for this framework')
    else:
        if selector is not None:
            require(checkout != safe and str(checkout) == selector, 'Select an exact isolated worktree path')
            command += ['--worktree', str(checkout)]
    if args.certificate_action:
        require(args.action == 'certificate', 'Certificate action belongs to the certificate command')
        command += ['--certificate-action', args.certificate_action]
    managed = admit(root, selection, selector, ingress=True)
    if managed:
        managed.supplier(supplier)
        if args.action == 'preview' or (args.action == 'certificate' and args.certificate_action not in (None, 'status')):
            bind(managed, selection)
    return subprocess.run(command, cwd=supplier, pass_fds=managed.descriptors if managed else ()).returncode


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (Hold, OSError, ValueError, subprocess.SubprocessError) as error:
        print('Framework ingress incomplete: ' + str(error), file=sys.stderr)
        sys.exit(1)

"""Laravel gateway for explicitly offered tools on the shared local HTTPS supplier."""
import ipaddress
import json
import os
from pathlib import Path
import re
import socket

from .resources import query, require, run, text, write_private


NETWORK = 'fight-local-ingress'
NGINX = 'nginx:1.30.7-alpine@sha256:bef154735288bc38d99fac41ae63730684bcc661503673a04a0f9bc526ba8598'
LABEL = r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?'
ZONE = rf'local\.(?:{LABEL}\.)+[a-z]{{2,63}}'
TOOL_GUARDS = '''    if ($fight_missing_origin) { return 403; }
    set $fight_origin $http_origin;
    if ($fight_origin = "") { set $fight_origin "https://@HOST@"; }
    if ($fight_origin != "https://@HOST@") { return 403; }
    add_header Referrer-Policy no-referrer always;
    add_header Cache-Control no-store always;
'''


def names(binding, project, isolated, declared, mailpit, horizon):
    require(isinstance(binding, dict), 'Enroll the exact checkout before offering browser tools')
    host, identity = binding['host'], binding['id']
    match = re.fullmatch(rf'(?:{LABEL}\.)?({ZONE})', host)
    require(len(host) <= 253 and match, 'Invalid enrolled app hostname')
    require(re.fullmatch(r'[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}', identity), 'Invalid binding ID')
    zone = match[1]
    result = {'app': host}
    for role, requested, allowed in (
        ('mailpit', mailpit, binding.get('mailpit') == project),
        ('horizon', horizon, not isolated and 'horizon' in declared and binding.get('tools', {}).get('horizon') == project),
    ):
        if requested is None:
            continue
        prefix = 'mail' if role == 'mailpit' else role
        expected = prefix + ('.' if zone == host else '-') + host
        require(allowed and requested == 'https://' + expected and len(expected) <= 253
                and len(expected.split('.')[0]) <= 63,
                'Offer only the exact authorized ' + role + ' URL for this Compose project')
        result[role] = expected
    return zone, result


def loopback(host):
    addresses = socket.getaddrinfo(host, 443, type=socket.SOCK_STREAM)
    require(addresses and all(ipaddress.ip_address(row[4][0]).is_loopback for row in addresses),
            'Shared HTTPS must use the trusted loopback front door: ' + host)


def verified_leaf(provider, zone, hosts):
    ca_dir = provider / 'var/local-ingress/certs'
    leaf = ca_dir / zone
    files = (ca_dir / 'rootCA.pem', leaf / 'localhost.pem', leaf / 'localhost-key.pem')
    require(all(path.resolve() == path and path.is_file() for path in files),
            'Prepare the existing supplier project leaf explicitly before offering tools')
    ca, cert, key = files
    openssl = os.environ.get('FIGHT_INGRESS_OPENSSL', 'openssl')
    run([openssl, 'x509', '-in', cert, '-checkend', '86400', '-noout'], provider, capture=True)
    for host in hosts:
        run([openssl, 'verify', '-CAfile', ca, '-verify_hostname', host, cert], provider, capture=True)
    return cert, key


def render_sites(source, hosts):
    template = (source / 'server.conf.tmpl').read_text()
    return '\n'.join(template.replace('@ROLE@', role)
                     .replace('@TOOL_GUARDS@', '' if role == 'app' else TOOL_GUARDS)
                     .replace('@HOST@', host) for role, host in hosts.items())


def prepare(provider, safe, checkout, project, binding, zone, hosts):
    for host in hosts.values():
        loopback(host)
    network, = query(['docker', 'network', 'inspect', NETWORK], checkout)
    require(network['Driver'] == 'bridge' and network['Scope'] == 'local'
            and network.get('Labels', {}).get('io.fight.ingress.owner') == str(provider),
            'Expected the selected supplier-owned ingress bridge; do not adopt a foreign network')
    cert, key = verified_leaf(provider, zone, hosts.values())

    state = safe / 'var/worktrees' / project / 'browser-tools'
    require(state.resolve() == state, 'Aliased browser gateway state refused')
    source = checkout / 'etc/docker/https'
    sites = state / 'sites.conf'
    write_private(sites, render_sites(source, hosts))

    identity = binding['id']
    gateway = {
        'image': NGINX,
        'profiles': ['browser-tools'],
        'entrypoint': ['nginx', '-c', '/etc/fight-nginx/nginx.conf'],
        'command': ['-g', 'daemon off;'],
        'environment': {
            'FIGHT_LOCAL_INGRESS': '1', 'VIRTUAL_HOST': hosts['app'], 'VIRTUAL_PROTO': 'https',
            'VIRTUAL_PORT': '8443', 'FIGHT_LOCAL_CHECKOUT': identity,
            **({'FIGHT_MAILPIT_CHECKOUT': identity} if 'mailpit' in hosts else {}),
            **({'FIGHT_LOCAL_TOOLS': 'horizon'} if 'horizon' in hosts else {}),
        },
        'labels': {'io.fight.checkout': str(checkout)},
        'networks': ['app-network', 'fight-ingress'],
        'volumes': [
            mount(source, '/etc/fight-nginx'), mount(sites, '/etc/fight-sites/routes.conf'),
            mount(cert, '/etc/fight-certs/localhost.pem'), mount(key, '/etc/fight-certs/localhost-key.pem'),
            mount(checkout / 'public', '/app/public'),
        ],
        'user': f'{os.getuid()}:{os.getgid()}',
        'read_only': True,
        'tmpfs': ['/tmp:rw,nosuid,noexec,size=32m'],
        'cap_drop': ['ALL'],
        'security_opt': ['no-new-privileges:true'],
        'mem_limit': '128m',
        'cpus': 0.5,
        'pids_limit': 64,
        'restart': 'unless-stopped',
    }
    overlay = state / 'compose.yaml'
    write_private(overlay, 'services:\n  server:\n    ports: !reset []\n'
                  '  api:\n    environment: {SESSION_DOMAIN: "null", SESSION_SECURE_COOKIE: "true"}\n'
                  '  https: ' + json.dumps(gateway) + '\nnetworks:\n  fight-ingress: '
                  + json.dumps({'external': True, 'name': NETWORK}) + '\n')
    return overlay


def mount(source, target):
    return {'type': 'bind', 'source': str(source), 'target': target, 'read_only': True,
            'bind': {'create_host_path': False}}


def stop_gateway(containers, checkout, project, service):
    matches = []
    for container in containers:
        labels = container['Config'].get('Labels') or {}
        if (container['State']['Running'] and labels.get('com.docker.compose.project') == project
                and labels.get('com.docker.compose.service') == service):
            require(labels.get('io.fight.checkout') == labels.get('com.docker.compose.project.working_dir') == str(checkout)
                    and labels.get('com.docker.compose.oneoff', '').lower() == 'false',
                    'Unexpected gateway ownership; leave it running')
            matches.append(container['Id'])
    require(len(matches) <= 1, 'Multiple running gateways for ' + service + '; leave them running')
    if matches:
        run(['docker', 'container', 'stop', matches[0]], checkout)


def verify(checkout, hosts):
    for role, host in hosts.items():
        path = {'app': '/', 'mailpit': '/readyz', 'horizon': '/horizon'}[role]
        url = 'https://' + host + path
        code = text(['curl', '--disable', '--proto', '=https', '--noproxy', '*', '--fail', '--silent',
                     '--retry', '4', '--retry-all-errors', '--retry-max-time', '20', '--max-time', '3',
                     '--output', '/dev/null', '--write-out', '%{http_code}', url], checkout)
        require(code == '200', 'Expected HTTP 200 from the exact HTTPS route: ' + url)
    for role, host in hosts.items():
        print(f'Verified {role} HTTPS: https://{host}', flush=True)

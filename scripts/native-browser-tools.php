<?php

declare(strict_types=1);

use Fight\Runtime\Native;

const BROWSER_NETWORK = 'fight-local-ingress';
const BROWSER_NGINX = 'nginx:1.30.7-alpine@sha256:bef154735288bc38d99fac41ae63730684bcc661503673a04a0f9bc526ba8598';

function runtimeBrowserBinding(string $supplier, array $selection, string $identity): array
{
    $lookup = runtimeSupplierRead($supplier, runtimeSupplierCommand($supplier, $selection, 'local-domain', 'lookup'));
    $binding = $lookup['binding'] ?? null;
    Native::require(
        ($lookup['state'] ?? null) === 'bound' && is_array($binding)
        && ($binding['compose_project'] ?? null) === $selection['project'] && runtimeBindingIdentity($binding) === $identity,
        'Supplier lookup does not match the selected Compose binding; rerun enrollment admission'
    );

    return $binding;
}

function runtimeBrowserHosts(array $selection, array $binding, array $options): array
{
    $hosts = ['app' => $binding['host']];
    $grants = [
        'mailpit' => $binding['mailpit'] ?? null,
        'horizon' => ! $selection['isolated'] && in_array('horizon', runtimeConfig($selection['checkout'])['https_tools'] ?? [], true) ? (array_column($binding['tools'] ?? [], 'host', 'name')['horizon'] ?? null) : null
    ];
    foreach (['mailpit' => '--mailpit-inbox', 'horizon' => '--horizon-ui'] as $role => $option) {
        if (! isset($options[$option])) {
            continue;
        }
        $host = $grants[$role];
        Native::require(
            is_string($host) && $options[$option] === 'https://'.$host,
            'Offer only the exact authorized '.$role.' URL for this Compose project'
        );
        $hosts[$role] = runtimeIngressHost($host);
    }

    return $hosts;
}

function runtimeBrowserOverlay(string $supplier, array $selection, array $binding, array $hosts): string
{
    ['checkout' => $checkout, 'state' => $state] = $selection;
    Native::require(function_exists('socket_addrinfo_lookup'), 'Browser-tool startup requires PHP sockets in the installed Fight CLI');
    foreach ($hosts as $host) {
        $addresses = @socket_addrinfo_lookup($host, '443', ['ai_socktype' => SOCK_STREAM]);
        Native::require(is_array($addresses) && $addresses !== [] && array_all($addresses, static function (AddressInfo $address): bool {
            $ip = socket_addrinfo_explain($address)['ai_addr'];

            return isset($ip['sin_addr']) ? str_starts_with($ip['sin_addr'], '127.') : ($ip['sin6_addr'] ?? null) === '::1';
        }), 'Shared HTTPS must use the trusted loopback front door: '.$host);
    }
    $networks = Native::query(['docker', 'network', 'inspect', BROWSER_NETWORK], $checkout);
    $network = $networks[0] ?? [];
    Native::require(
        count($networks) === 1 && ($network['Name'] ?? null) === BROWSER_NETWORK
        && ($network['Driver'] ?? null) === 'bridge' && ($network['Scope'] ?? null) === 'local'
        && ($network['Labels']['io.fight.ingress.owner'] ?? null) === $supplier,
        'Expected the selected supplier-owned ingress bridge; do not adopt a foreign network'
    );

    // Read the supplier's existing base/wildcard leaf layout; route grants come only from lookup.
    Native::require(
        preg_match('/^(?:[^.]+\.)?(local\.(?:[^.]+\.)+[a-z]{2,63})$/D', $hosts['app'], $match) === 1,
        'Expected an enrolled project leaf for the Laravel browser-tool gateway'
    );
    $caDirectory = $supplier.'/var/local-ingress/certs';
    $ca = $caDirectory.'/rootCA.pem';
    $cert = $caDirectory.'/'.$match[1].'/localhost.pem';
    $key = $caDirectory.'/'.$match[1].'/localhost-key.pem';
    foreach ([$ca, $cert, $key] as $file) {
        Native::require(realpath($file) === $file && is_file($file), 'Prepare the existing supplier project leaf explicitly before offering tools');
    }
    $openssl = getenv('FIGHT_INGRESS_OPENSSL') ?: 'openssl';
    Native::run([$openssl, 'x509', '-in', $cert, '-checkend', '86400', '-noout'], $supplier, capture: true);
    foreach ($hosts as $host) {
        Native::run([$openssl, 'verify', '-CAfile', $ca, '-verify_hostname', $host, $cert], $supplier, capture: true);
    }

    $state = runtimeDirectory($state.'/browser-tools');
    $source = $checkout.'/etc/docker/https';
    $sites = $state.'/sites.conf';
    $template = Native::read($source.'/server.conf.tmpl');
    $guards = <<<'NGINX'
        if ($fight_missing_origin) { return 403; }
        set $fight_origin $http_origin;
        if ($fight_origin = "") { set $fight_origin "https://@HOST@"; }
        if ($fight_origin != "https://@HOST@") { return 403; }
        add_header Referrer-Policy no-referrer always;
        add_header Cache-Control no-store always;
    NGINX;
    $rendered = [];
    foreach ($hosts as $role => $host) {
        $rendered[] = str_replace(
            ['@ROLE@', '@TOOL_GUARDS@', '@HOST@'],
            [$role, $role === 'app' ? '' : $guards."\n", $host],
            $template
        );
    }
    runtimeWrite($sites, implode("\n", $rendered));
    $mount = static fn (string $source, string $target): array => [
        'type'      => 'bind',
        'source'    => $source,
        'target'    => $target,
        'read_only' => true,
        'bind'      => ['create_host_path' => false]
    ];
    $gateway = [
        'image'        => BROWSER_NGINX,
        'profiles'     => ['browser-tools'],
        'entrypoint'   => ['nginx', '-c', '/etc/fight-nginx/nginx.conf'],
        'command'      => ['-g', 'daemon off;'],
        'environment'  => [
            'FIGHT_LOCAL_INGRESS'  => '1',
            'VIRTUAL_HOST'         => $hosts['app'],
            'VIRTUAL_PROTO'        => 'https',
            'VIRTUAL_PORT'         => '8443',
            'FIGHT_LOCAL_CHECKOUT' => $binding['id'],
            ...(isset($hosts['mailpit']) ? ['FIGHT_MAILPIT_CHECKOUT' => $binding['id']] : []),
            ...(isset($hosts['horizon']) ? ['FIGHT_LOCAL_TOOLS' => 'horizon'] : [])
        ],
        'labels'       => ['io.fight.checkout' => $checkout],
        'networks'     => ['app-network', 'fight-ingress'],
        'volumes'      => [
            $mount($source, '/etc/fight-nginx'), $mount($sites, '/etc/fight-sites/routes.conf'),
            $mount($cert, '/etc/fight-certs/localhost.pem'), $mount($key, '/etc/fight-certs/localhost-key.pem'),
            $mount($checkout.'/public', '/app/public')
        ],
        'user'         => posix_getuid().':'.posix_getgid(),
        'read_only'    => true,
        'tmpfs'        => ['/tmp:rw,nosuid,noexec,size=32m'],
        'cap_drop'     => ['ALL'],
        'security_opt' => ['no-new-privileges:true'],
        'mem_limit'    => '128m',
        'cpus'         => 0.5,
        'pids_limit'   => 64,
        'restart'      => 'unless-stopped'
    ];
    $overlay = $state.'/compose.yaml';
    runtimeWrite($overlay, "services:\n  server:\n    ports: !reset []\n"."  api:\n    environment: {SESSION_DOMAIN: \"null\", SESSION_SECURE_COOKIE: \"true\"}\n".'  https: '.Native::json($gateway)."\nnetworks:\n  fight-ingress: ".Native::json(['external' => true, 'name' => BROWSER_NETWORK])."\n");

    return $overlay;
}

function runtimeBrowserReady(array $selection, array $command, array $environment, mixed $lock, array $hosts, Closure $check): int
{
    $checkout = $selection['checkout'];
    $check();
    $exit = runtimeForward([...$command, 'run', '--rm', '--no-deps', '-e', 'FIGHT_LOCAL_INGRESS=0', 'https', '-t'], $checkout, $lock, $environment);
    if ($exit !== 0) {
        return $exit;
    }
    foreach (['fight-https-preview', 'fight-preview-relay'] as $service) {
        $check();
        $exit = runtimeStopGateway($selection, $lock, $service);
        if ($exit !== 0) {
            return $exit;
        }
    }
    $check();
    $exit = runtimeForward([...$command, 'up', '--detach', '--no-build', '--no-deps', '--force-recreate', 'https'], $checkout, $lock, $environment);
    if ($exit !== 0) {
        return $exit;
    }
    foreach ($hosts as $role => $host) {
        $url = 'https://'.$host.(['app' => '/', 'mailpit' => '/readyz', 'horizon' => '/horizon'][$role]);
        $status = Native::text(['curl', '--disable', '--proto', '=https', '--noproxy', '*', '--fail', '--silent',
            '--retry', '4', '--retry-all-errors', '--retry-max-time', '20', '--max-time', '3',
            '--output', '/dev/null', '--write-out', '%{http_code}', $url], $checkout);
        Native::require($status === '200', 'Expected HTTP 200 from the exact HTTPS route: '.$url);
    }
    foreach ($hosts as $role => $host) {
        echo 'Verified '.$role.' HTTPS: https://'.$host."\n";
    }

    return 0;
}

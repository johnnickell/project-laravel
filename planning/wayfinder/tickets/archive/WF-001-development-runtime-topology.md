# Development runtime topology

**Labels:** `wayfinder:grilling`, `area:operations`
**Mode:** HITL
**Status:** Closed
**Gate:** Runtime planning contract accepted; implementation and live qualification remain pending
**Map:** [Complete Laravel AccessControl API and SPA](../../archive/maps/complete-access-control-api-and-spa-map.md)
**Depends on:** —

## Question

What exact Laravel-owned local runtime and wrapper contract makes the full AccessControl API and SPA
repeatable, observable, healthy, and isolated across ordinary checkouts and linked worktrees?

## Must decide

- The Compose topology for Nginx, PHP-FPM, PostgreSQL, Redis, Mercure, Horizon-managed PHP-CLI workers,
  Cron-triggered `artisan schedule:run`, and Mailpit, including startup ordering and failure propagation.
- Compose-native health checks and dependency readiness for every service, plus application, Mercure, and
  development-tool routing through Laravel Nginx and Agent OS shared HTTPS ingress; no private-service host ports.
- Named-volume versus bind-mount ownership, database and Redis persistence defaults, container users,
  permissions, cache paths under `var/cache/`, and availability of the compiled Vite assets under `public/build`.
- The `.env.example` contract for database, Redis, queues, cache, mail, Mercure, JWT, frontend, and local
  dashboard/spec URLs, including safe local defaults and explicit required secrets.
- Thin Compose-backed `./bin/up` and `./bin/down` lifecycle semantics, log and exit behavior, and cleanup limited
  to owned resources. Consume upstream project/resource identity rules once settled rather than designing them here.
- PostgreSQL as the Laravel application database, following the engine decision in [WF-004](WF-004-persistence-and-transaction-model.md); no MySQL compatibility lane.
- Access rules for local Mailpit and Horizon hosts and the in-app Swagger page, with no public exposure
  or production enablement implied by the local developer topology.

## Required evidence

- Rendered Compose configuration names every service, network, port, dependency, health check, and volume.
- A documented clean-start, health, log, and shutdown journey covers each service and distinguishes Laravel-owned
  resources from shared services; `./bin/down` does not stop or remove upstream-owned resources.
- Two concurrent worktrees demonstrate non-conflicting identities, mail hostnames, and test data boundaries
  without publishing private-service host ports. Main data survives down/up; guarded worktree retirement removes
  all eligible checkout-owned Docker resources, including volumes, without touching main or shared resources.
- PostgreSQL is the application database; Redis backs cache, queues, Horizon, and scheduler locks; `artisan horizon`
  runs in a PHP-CLI worker, Cron invokes `artisan schedule:run`, and Mercure runs as the shared private SSE hub.

## References

- [Laravel scheduling](https://laravel.com/framework/docs/13.x/scheduling)

## Resolution boundary

This ticket settles the local developer topology, configuration surface, isolation rules, and wrapper behavior.
It does not design production deployment, literal production cron, application persistence mappings, queue job
semantics, API routes, or SPA behavior.

## Resolution

The following decisions define the local runtime contract. They do not claim implementation or live verification.

### Accepted: full stack and shared ingress

Normal startup provides the full development stack, not optional profiles for mail, realtime, workers, or scheduling.
This does not decide whether database/cache services are project-owned or supplied by shared upstream infrastructure.

Consume Agent OS's installation-owned shared `nginx-proxy` ingress rather than adding another public proxy or
allocating Laravel host ports. Only Laravel's Nginx entrypoint joins the external ingress network and the
project-private network. PHP-FPM, PostgreSQL, Redis, Mercure, Horizon workers, Cron, and Mailpit remain private with
no published host ports. Browser-facing development tools must route through Laravel's Nginx; their exact routes
and access controls are still pending. Private networking alone is not browser authorization.

The delivered [Agent OS ingress supplier](https://github.com/johnnickell/fight-agent-os/blob/develop/docs/engineering/LOCAL_INGRESS.md)
uses the `fight-local-ingress` bridge and supports canonical HTTPS with explicit enrollment. Laravel already
[documents its consumer adapter](../../../../docs/engineering/LOCAL_TOOLING.md#automatic-local-domain-registration)
and checkout identity. Reuse both. DNS, certificate preparation and trust remain explicit operator effects;
Laravel does not own the shared proxy lifecycle or receive its Docker socket. Verify the requested tool names
through the supplier; existing application enrollment is not proof that tool aliases already work.

### Accepted: Mercure and frontend delivery

Mercure browser connections use `/.well-known/mercure` on the application's HTTPS origin, proxied through
Laravel's Nginx to the private hub. Authorization, topics, subscriptions, and renewal remain WF-007 decisions.

Normal startup and verification serve compiled frontend assets. Interactive development may explicitly enable
containerized Vite, routing both assets and hot-reload connections through Laravel's Nginx. No extra published
ports or host Node installation are required. Asset preparation and exact container configuration remain to be
implemented through the existing Vite integration; this decision does not put dependency installation or
frontend orchestration into the startup wrapper.

### Accepted: thin lifecycle wrappers

Keep `./bin/up` a simple Compose wrapper in the Fight CMS / Omphalos style: build, detached Compose startup,
and optional log following. `./bin/down` delegates to Compose shutdown. Do not add a custom readiness supervisor,
diagnostic orchestration, or automatic failure teardown. Compose owns declared health checks and dependency
ordering; container startup alone is not proof that the complete browser journey is ready.

The inspected Fight CMS wrapper adds database-principal reconciliation; Omphalos delegates to a Compose wrapper
with worktree naming. Those project-specific policies are not adopted here.

### Accepted: checkout-owned services, persistence, and retirement

Each checkout owns its private PostgreSQL and Redis; only ingress is shared. [WF-004](WF-004-persistence-and-transaction-model.md)
supersedes the earlier MySQL choice; ownership, data retention and verification rules are unchanged. Use Laravel's
existing checkout identity and ownership rules. Preserve main checkout data across ordinary `up` and `down`, including
its development database and captured mail. Test against a separate disposable PostgreSQL database, never against
the browser-testing database. SQLite-only checks do not prove the PostgreSQL integration.

Worktree data is disposable by default. Worktree removal must retire all eligible checkout-owned Docker resources,
including volumes, under the existing guarded lifecycle. Leave main, shared, foreign, unknown, and explicitly
retained resources alone; report any hold rather than claiming complete retirement. Local service ownership does
not constrain production backing services, which remain deployment-configured under [EPIC-00001](../../../epics/archive/00001-EPIC.md).

### Accepted: local developer-tool destinations

- Main Mailpit: `https://mail.local.project-laravel.dev`.
- Worktree Mailpit: `https://mail-{wt-slug}.local.project-laravel.dev`, with a stable checkout-derived slug.
- Main Horizon: `https://horizon.local.project-laravel.dev` was the original decision. [TASK-00049](../../../tasks/archive/00049-TASK.md)
  extends the same checkout-specific grant to worktrees. Use only the verified URL returned by startup.
- Swagger: a page inside the Laravel admin UI, following Agent OS's private documentation pattern, not a separate
  public host. Detailed OpenAPI ownership remains with WF-003.

The local HTTPS gateway fronts these services; no private service gets its own published host port. Use explicit
project enrollment and document any supplier support needed for these names rather than assuming it exists.

### Accepted: local tool access

Access to the trusted local ingress is sufficient for Mailpit and Horizon; do not add a separate login or share
application session cookies across those hosts. Their local hostnames must not route through a public or otherwise
untrusted front door. Keep Swagger local-only by default and enforce a current application permission server-side
for both the viewer and the document. Documentation access does not grant permission to execute API operations.
These limits do not restrict the production-ready account application.

### Runtime contract for implementation

- Laravel owns Nginx, PHP-FPM and the PostgreSQL/Redis backing services in each checkout's Compose project. In the
  full local stack, Redis backs the queue, cache and scheduler locks; Horizon runs in a PHP CLI service, cron
  invokes `artisan schedule:run`, and private Mailpit captures local mail. Proxy Mercure on the application
  origin for the full stack; do not gate the bounded account adoption on realtime behavior. Queue, recovery,
  and realtime behavior remain with WF-006/WF-007. Shared ingress is separately operated.
- Use service-native health checks for readiness and Compose health dependencies for consumers of PostgreSQL and
  Redis. Qualify the actual HTTPS application, worker, and private tool routes separately from container health.
  Keep migrations and first-admin setup explicit, not startup side effects. Run services with only the filesystem
  and network access they need; give writable cache paths to the owning service, not to the ingress gateway.
- Reuse the locked `./bin/build` preparation and Vite's `public/build` output. Normal startup serves compiled
  assets; opt-in container Vite hot reload stays on the same local origin. Keep Laravel and tooling caches in
  `var/cache/`. Do not add another installer, builder, or frontend output path.
- Document database, Redis, queue/cache, Mercure, JWT/session, mail, frontend, and local tool settings in the
  existing configuration surface. Deployment selects backing services and mail transport and supplies secrets
  outside source control. Preserve main named data across down/up, including Redis state used by queues and
  Mailpit data. Do not share Agent OS's PostgreSQL or copy its runner, storage, or workflow services.

### Inspected planning and wrapper sources

- `fight-agent-os/planning/wayfinder/tickets/WF-023-define-local-runtime-and-shared-ingress-topology.md`:
  accepted shared ingress, private-service boundary, hostnames and explicit host operations.
- `fight-agent-os/planning/tasks/00072-TASK.md`: accepted Agent OS installation runtime; not Laravel runtime proof.
- `fight-cms/bin/up` and `fight-cms/bin/down`: Compose lifecycle wrapper pattern and project-specific database setup.
- `Omphalos/bin/up`, `Omphalos/bin/down`, and `Omphalos/bin/compose`: Compose lifecycle delegation and separate
  project-identity policy. Source checkout: `/Users/john/Ideaverse/AIOS/Omphalos`.

No runtime configuration, container, host mapping, certificate, secret, or shared resource is changed by this decision.

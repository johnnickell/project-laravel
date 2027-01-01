# Wayfinder Map: Complete Laravel AccessControl API and SPA

**Label:** `wayfinder:map`
**Status:** Closed

> This map is an **index, not a store**. Each material decision lives in exactly one linked ticket under
> `tickets/`; this map only summarizes the linked resolutions and shows the next decision frontier.

## Destination

Produce an implementation-ready capability spine for the Laravel-owned development environment, complete
Fight AccessControl HTTP API, and reusable React SPA. The handoff must preserve Fight Common and Fight
AccessControl Domain/Application ownership while making Laravel's framework, delivery, persistence, HTTP,
OpenAPI, security,
presentation, and operational responsibilities explicit.

**Done** = every linked decision ticket is closed; the runtime, capability inventory, upstream contract,
persistence, HTTP/security, asynchronous delivery, realtime, and SPA adoption decisions are internally
consistent; unresolved delivery details have owners; and the approved handoff links to the destination EPIC and
requirements reconciliation. Closure is not completion of TICKET or TASK decomposition.

## Notes

- The approved [foundation epic](../../../epics/archive/00001-EPIC.md) and
  [TICKET-00012](../../../tickets/archive/00012-TICKET.md) select Common 1.4.0 / AccessControl 0.8.0. Both are installed by
  TASK-00006; the [current bounded handoff](../../fight-package-baseline-1.4-0.8.md) records local integration,
  pre-v1 breaking contract boundaries and limits. The prior TICKET-00006 cutover remains historical evidence.
  The installed baseline is not the target for the [approved React amendment](../../../epics/archive/00001-EPIC.md#approved-amendment--shared-react-account-adoption).
  The map decisions now define that target's boundaries; validate the actual published dependencies before implementation.
- This is a planning-only map. It does not authorize production-code changes, dependency publication, release,
  deployment, or copying package-owned source.
- The installed baseline is Common `1.4.0` / AccessControl `0.8.0`. [TICKET-00008](../../../tickets/archive/00008-TICKET.md)
  records the approved planning baseline of Common `1.5.3` / AccessControl `0.11.1`. Recheck released contracts
  and qualify the actual Laravel runtime during implementation; no major upgrade is approved.
- Laravel owns paths, operations, security schemes, responses, the Artisan generator, the OpenAPI 3.1 document,
  Swagger UI, and drift checks. The provisional AccessControl `0.11.1` tag supplies optional component carriers under
  `openapi/`, not a shared document. Compose those components with Laravel's own route and contract metadata in one
  pass, not by merging documents. Keep the generated artifact private and out of Git. Swagger requires a current
  Super Admin-only documentation permission; Try it out keeps each operation's normal admission. Laravel-owned
  frontend code may import generated types from the wire contract; it does not generate a second runtime client.
- Laravel owns providers, container composition, routing, middleware, HTTP handlers, persistence,
  queues, realtime, presentation, and local operations. Fight Common and Fight AccessControl remain Composer
  packages and retain their Domain/Application source.
- The published shared React package supplies reusable frontend code. The accepted Symfony integration supplies
  wire and behavior evidence, not source to copy or Laravel acceptance.
- Exact production-code coverage is required. Tooling, wrapper, configuration, CI, and Markdown meta-tests are
  excluded; those artifacts are verified through their owning commands and direct inspection.

## Decisions so far

1. **[Development runtime topology](../../tickets/archive/WF-001-development-runtime-topology.md) is closed.** Reuse Agent OS
   ingress and Laravel checkout identity. PostgreSQL (superseding MySQL in WF-004) and Redis are private per checkout.
   Main data persists, and worktree
   and test data are disposable. Mailpit and Horizon trust the local ingress; private Swagger stays in the admin UI.
   Same-origin Mercure, compiled Vite assets, and thin Compose wrappers remain part of the full local runtime.
   Implementation and live qualification remain pending.
2. **[AccessControl capability inventory](../../tickets/archive/WF-002-access-control-capability-inventory.md) is closed.** The
   tagged inventory maps the first human-account adoption and the wider boundary: authorized Feature management
   and credential delivery/recovery requests are browser actions; workers execute credential work. Applied Managed
   Policy is reflected through read-only managed Roles and Permissions. Exact wire and permission decisions follow.
3. **[OpenAPI and release handshake](../../tickets/archive/WF-003-openapi-and-release-handshake.md) is closed.** Generate a
   private Laravel-owned OpenAPI 3.1 document in one pass, retain the shared account wire behavior, and trial
   generated TypeScript types on one paginated Users response. Consumer proof remains pending.
4. **[Persistence and transaction model](../../tickets/archive/WF-004-persistence-and-transaction-model.md) is closed.** Use
   Eloquent/PostgreSQL and handler-owned transactions. Check live permission at request admission; do not add a
   request-wide catalog guard or commit-time permission recheck. Keep package-required mutation checks and atomic
   audit and delivery intent. Real account-handler and mappings proof remains pending.
5. **[HTTP and security conventions](../../tickets/archive/WF-005-http-and-security-conventions.md) is closed.** Preserve the
   shared `/api/v1` wire and request-start admission, with bounded previous-key verification for planned rotation.
   Register each serving route as `[Action::class, 'handle']` and pair it with a named Responder's `respond()`.
   Admin session list/revoke is the first foundation proof; all approved skeleton account journeys remain required.
6. **[Queues, scheduling, and mail](../../tickets/archive/WF-006-queues-scheduling-and-mail.md) is closed.** Persist invitation
   and reset work in PostgreSQL, enqueue promptly after commit for Horizon's one-job workers, and use minute cron
   for bounded recovery. The Laravel mail transport is deployment-configured; consumer proof is pending.
7. **[Realtime invalidation](../../tickets/archive/WF-007-realtime-invalidation.md) is closed.** Use allowlisted domain events
   on permission-scoped private topics and authorized HTTP refetch. An open stream may continue to token expiry;
   prove the real hub enforces cutoff before publishing. The first account adoption remains independent.
8. **[Portable React SPA](../../tickets/archive/WF-008-portable-react-spa.md) is closed.** Use the published package and Laravel
   Vite with a bounded HTML catch-all and React navigation. Preserve deep links, history and strict API/asset misses.
   Symfony is the account-behavior reference, not Laravel's routing model.
9. **[Capability-spine approval and handoff](../../tickets/archive/WF-009-capability-spine-handoff.md) is closed.** The maintainer
   approved the handoff to EPIC-00001 and its foundation requirements. The general gate rewrite is not a prerequisite
   for the first protected API proof; the current build and exact Unit-only proof are required.

## Tickets

| Ticket | Type | Mode | Status | Depends On | Gate |
|---|---|---|---|---|---|
| [WF-001 — Development runtime topology](../../tickets/archive/WF-001-development-runtime-topology.md) | Grilling | HITL | **Closed** | — | Runtime contract accepted; live qualification pending implementation |
| [WF-002 — AccessControl capability inventory](../../tickets/archive/WF-002-access-control-capability-inventory.md) | Research | AFK | **Closed** | — | Capability boundaries accepted; implementation not authorized |
| [WF-003 — OpenAPI and release handshake](../../tickets/archive/WF-003-openapi-and-release-handshake.md) | Grilling | HITL | **Closed** | WF-002 | Contract and generated type boundary accepted; consumer proof pending |
| [WF-004 — Persistence and transaction model](../../tickets/archive/WF-004-persistence-and-transaction-model.md) | Prototype | HITL | **Closed** | WF-002 | Persistence and request-admission boundaries accepted; consumer proof pending |
| [WF-005 — HTTP and security conventions](../../tickets/archive/WF-005-http-and-security-conventions.md) | Grilling | HITL | **Closed** | WF-002, WF-003, WF-004 | HTTP boundaries accepted; first protected journey verified in [TASK-00017](../../../tasks/archive/00017-TASK.md) |
| [WF-006 — Queues, scheduling, and mail](../../tickets/archive/WF-006-queues-scheduling-and-mail.md) | Grilling | HITL | **Closed** | WF-001, WF-004, WF-005 | Prompt queued delivery and scheduled recovery accepted; consumer proof pending |
| [WF-007 — Realtime invalidation](../../tickets/archive/WF-007-realtime-invalidation.md) | Grilling | HITL | **Closed** | WF-001, WF-005, WF-006 | Private audience and expiry accepted; live hub proof pending |
| [WF-008 — Portable React SPA](../../tickets/archive/WF-008-portable-react-spa.md) | Prototype | HITL | **Closed** | WF-003, WF-005, WF-007 | Bounded catch-all and package boundary accepted; consumer proof pending |
| [WF-009 — Capability-spine approval and handoff](../../tickets/archive/WF-009-capability-spine-handoff.md) | Grilling | HITL | **Closed** | WF-001 through WF-008 | Handoff accepted; foundation proof uses the current gate |

## Blocking relationships

```text
WF-001 ───────────────────────────────┬──→ WF-006 ──→ WF-007 ──┐
                                      │                         │
WF-002 ──→ WF-003 ────────────────────┼────────────────────────→ WF-008 ──┐
    └────→ WF-004 ──→ WF-005 ─────────┴──→ WF-006 ──→ WF-007 ──┘          │
                                                                           ├──→ WF-009 ──→ EPIC / TICKETs / TASKs
Symfony wire/client evidence and realtime planning ────────────→ WF-003/WF-005/WF-007/WF-008
```

WF-001 settled the environment-first decision. WF-002 settled capability boundaries against the provisional
research baseline. Neither decision authorizes implementation.

## Frontier

None.

## Approved handoff

[WF-009](../../tickets/archive/WF-009-capability-spine-handoff.md) hands the approved scope to [EPIC-00001](../../../epics/archive/00001-EPIC.md).
[TICKET-00015](../../../tickets/archive/00015-TICKET.md) and [TICKET-00016](../../../tickets/archive/00016-TICKET.md) own the approved account
adoption split. Foundation, workspace and administration TASKs are approved. Use the [TASK Board](../../../tasks/BOARD.md)
for execution routing; map closure does not start implementation or accept runtime behavior.

## Delivery details to verify

- Recheck the installable package pair, actual component compatibility, and target-local consumer behavior before
  claiming implementation readiness. Symfony is established reference evidence, not a missing upstream client artifact.
- Exact route/schema, PostgreSQL records, queue timings, and wider event/audience evidence belong in the owning
  requirements and TASKs. Do not infer verified runtime outcomes from closed decisions.
- Production authorization policies for Horizon and Swagger UI; both remain local-only by default and fail closed
  outside development.

## Out of scope

- Production deployment topology and literal production cron configuration.
- MCP transport and inbound HMAC-authenticated requests made by Agents.
- Multi-tenancy, Fight Common 2.0, release publication, and template enablement.
- Implementing the same capability spine in other framework starters.
- Copying Fight Common, Fight AccessControl, Symfony Domain/Application, or private reference implementation
  source into Laravel.

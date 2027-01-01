# Capability-spine approval and handoff

**Labels:** `wayfinder:grilling`, `area:planning`
**Mode:** HITL
**Status:** Closed
**Gate:** Planning handoff, adoption requirements, and foundation baseline/mapping accepted
**Map:** [Complete Laravel AccessControl API and SPA](../../archive/maps/complete-access-control-api-and-spa-map.md)
**Depends on:** [WF-001](WF-001-development-runtime-topology.md), [WF-002](WF-002-access-control-capability-inventory.md), [WF-003](WF-003-openapi-and-release-handshake.md), [WF-004](WF-004-persistence-and-transaction-model.md), [WF-005](WF-005-http-and-security-conventions.md), [WF-006](WF-006-queues-scheduling-and-mail.md), [WF-007](WF-007-realtime-invalidation.md), [WF-008](WF-008-portable-react-spa.md)

## Question

Do the eight resolved decisions form a complete, coherent, implementation-ready Laravel capability spine that
can be approved and handed to EPIC → TICKET → TASK decomposition and vertical-slice delivery?

## Must decide

- Reconcile route/schema, persistence/transaction, auth/security, queue/scheduler/mail, realtime, runtime, and
  SPA decisions; resolve contradictions rather than passing them into implementation.
- Confirm every WF-002 external capability is represented in OpenAPI, Laravel HTTP composition, persistence,
  authorization, frontend UX, verification, and an owning future slice.
- Confirm every operational-only capability has a worker/scheduler owner and every deferred or excluded
  capability is visible with rationale.
- Link the already approved EPIC-00001 destination and existing requirements. Approve the boundary and ownership
  for any remaining requirements before separate TICKET/TASK decomposition. Do not create a second implementation
  owner for the same authorization, persistence or HTTP work.
- Sequence the handoff environment-first while preserving parallel work where dependencies allow it; WF-002's
  independent start must remain visible.
- Require verified, installable Composer and npm packages at implementation. Common `1.5.3` and AccessControl
  `0.11.1` are provisional research inputs; recheck releases and compatibility. Use published
  `@fight-systems/react-foundation` at the [approved Laravel pin](WF-008-portable-react-spa.md#resolution).
  Symfony qualifies the older pack and supplies wire and behavior evidence, not code to copy or a gate on
  another skeleton's adoption.
- Define the implementation gate: exact production-code coverage; meaningful Unit, Integration, Functional,
  security, concurrency, and browser evidence; `./bin/planning-check`; and a detached repository-owned
  `./bin/build` whose exit artifact contains `0` before any later commit or PR.

## Required evidence

- A traceability review has no orphan capability, OpenAPI operation, route, persistence responsibility, async
  effect, realtime signal, UI journey, or implementation slice.
- The future requirements and TASKs cover PostgreSQL setup, migrations and concurrency; JSend/HTTP failures;
  JWT, refresh and CSRF/Origin; Horizon, recovery and Mailpit; and Vite/React navigation and assets. The wider
  Mercure slice separately owns topic admission, expiry and two-browser reconnect proof.
- Require a valid, private Laravel-generated OpenAPI document, authorized Swagger, the generated TypeScript trial,
  the shared account wire, denial and refresh/reuse evidence, invitation-led bootstrap, prompt queued delivery,
  scheduler overlap/recovery, the full browser journeys and `./bin/build`. Do not commit generated OpenAPI or
  generate a second runtime client.
- No proposed automated test exists merely to inspect wrappers, tooling, configuration, CI, or Markdown.
- Human approval is explicit before the map is closed or implementation planning is generated.

## Resolution boundary

This decision may approve the linked EPIC and requirement boundaries, then hand off to TICKET and TASK
decomposition under the local planning conventions. Close the map only with an empty frontier and a linked handoff. It does not authorize implementation, dependency publication, commits, pull requests,
deployment, template enablement, archive operations, or cleanup.

## Resolution

The maintainer approved this handoff. The approved [shared React amendment](../../../epics/archive/00001-EPIC.md#approved-amendment--shared-react-account-adoption)
remains Laravel's adoption destination under EPIC-00001. [Agent OS TASK-00601](https://github.com/johnnickell/fight-agent-os/blob/develop/planning/tasks/00601-TASK.md)
tracks adoption, not implementation. The table names the planning owners and required evidence families; it neither
creates requirements/TASKs nor claims implementation readiness.

| Handoff | Owner and proof boundary |
| --- | --- |
| PostgreSQL consumer setup and released dependencies | WF-001/WF-002/WF-004. Provide a qualified PostgreSQL connection, `pdo_pgsql`, explicit migrations and disposable test data before real account persistence work. Use a separate setup slice if needed. Keep approved checkout isolation. TICKET-00012 is completed historical evidence, not a reopen or a new dependency lock. |
| First protected read/write | Existing [TICKET-00008](../../../tickets/archive/00008-TICKET.md), [TICKET-00009](../../../tickets/archive/00009-TICKET.md) and [TICKET-00010](../../../tickets/archive/00010-TICKET.md). Reuse one policy and persistence boundary for admin session list/revoke, same-transaction audit, and new-request denial after permission loss. This is the first proof, not a smaller adoption outcome. |
| Complete account adoption | [TICKET-00015](../../../tickets/archive/00015-TICKET.md) owns the account workspace and recovery; [TICKET-00016](../../../tickets/archive/00016-TICKET.md) owns administration. Still deliver sign-in, activation/invitations and recovery, password/session management, and Users/Roles/Permissions. Keep Laravel/Vite, the bounded SPA catch-all plus in-page routing, published shared controls, no Tailwind after replacement, no search, and restorable table URLs. Qualify the actual Laravel host and the private OpenAPI/types boundary. |
| Durable credential work | WF-004/WF-006. PostgreSQL holds authoritative invitation/reset work; promptly queued Horizon jobs and minute cron recovery use the same package generation/claim rules. Captured mail is enough for acceptance; deployment configuration selects mail transport. Do not require real provider enrollment, a duplicate outbox or exactly-once delivery. |
| Wider capabilities, not first-adoption gates | WF-002/WF-007. Separate future requirements own Feature and Agent administration, credential delivery/recovery requests, and permission-scoped Mercure. Managed Policy stays operator-applied and reflected in read-only managed Roles/Permissions. No inbound HMAC, MCP, email change, self-registration or user deletion in this handoff. |

The foundation requirements now record the released admission and session-handler contracts and the reference
HTTP behavior. Keep older approvals as historical evidence. TICKET-00008 records a Composer-resolvable,
clean-audit baseline; TICKET-00009 records the concrete PostgreSQL mapping. The maintainer accepted both.
Neither release-source inspection nor the scratch dependency solve qualifies the Laravel runtime.

### Accepted: keep the general build rewrite separate

The maintainer removed [TICKET-00007](../../../tickets/archive/00007-TICKET.md) as a prerequisite of
[TICKET-00010](../../../tickets/archive/00010-TICKET.md). TICKET-00008 and TICKET-00009 remain prerequisites. The scoped
adoption uses the current `./bin/build` and separately proves the required exact Unit-only owned-production
coverage; combined-suite coverage is not a substitute. Preserve applicable hosted and independent acceptance
requirements. TICKET-00007 and [TICKET-00011](../../../tickets/archive/00011-TICKET.md) still own the wider gate decision;
this change does not resolve their conflicting requirements or authorize their implementation.

### Requirements handoff

The two adoption requirements are accepted. TICKET-00009 owns any separate PostgreSQL setup TASK, rather than
adding a duplicate requirement. Keep the general build rewrite and wider realtime/Agent/Feature requirements separate.

[TASK-00014](../../../tasks/archive/00014-TASK.md) owns admission. [TASK-00015](../../../tasks/archive/00015-TASK.md) and
[TASK-00016](../../../tasks/archive/00016-TASK.md) own PostgreSQL setup and the persistence proof.
[TASK-00017](../../../tasks/archive/00017-TASK.md#accepted-implementation-checkpoint) records the accepted first HTTP proof.
TICKET-00015 and TICKET-00016 retain the approved workspace and administration TASKs. Decomposition is complete
for the bounded adoption; it does not cover the wider deferred capabilities. Use the
[TASK Board](../../../tasks/BOARD.md) for execution routing.

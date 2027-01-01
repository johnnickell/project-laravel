# AccessControl capability inventory

**Labels:** `wayfinder:research`, `area:access-control`
**Mode:** AFK
**Status:** Closed
**Gate:** Capability boundaries accepted; wire, permission, and delivery details remain with downstream decisions
**Map:** [Complete Laravel AccessControl API and SPA](../../archive/maps/complete-access-control-api-and-spa-map.md)
**Depends on:** —

## Question

What is the complete public Fight AccessControl `0.11.1` command, query, and service-entrypoint inventory, and
which capabilities belong to the external resource-oriented HTTP API versus workers or the scheduler?

## Must decide

- Inventory every public command, query, result, failure, event, and coordinating service without reaching
  through package contracts or copying package-owned Domain/Application source.
- Map external User, Role, Permission, Session, Feature, and Agent administration operations to proposed
  resources and methods. Preserve the published frontend's same-origin `/api/v1` account paths; do not move them
  under the earlier `/api/v1/access/*` proposal. Classify capabilities not meant for HTTP explicitly.
- Include self-service and authorized administration operations, with explicit actor, target, preconditions,
  success result, expected conflict/not-found/forbidden cases, and emitted side effects.
- Distinguish browser requests to start or recover a specific delivery from worker execution, scheduled discovery,
  expiry, cleanup, and maintenance.
- Distinguish human-administered Agent provisioning and credential administration from inbound API calls made
  by Agents; the latter HMAC-authenticated transport remains deferred.
- Identify capabilities that cannot be represented safely or completely by the proposed resources so the map
  can resolve them rather than silently omit them.

## Required evidence

- A traceable capability matrix covers every discovered public command, query, and service entrypoint exactly
  once as external, operational-only, deferred, or out of scope.
- Every external capability has a proposed resource, method, route name, authorization intent, and response
  shape input for WF-003 and WF-005.
- Every internal capability has an owning worker/scheduler trigger and explicit rationale.
- A completeness check detects both unmapped package capabilities and invented HTTP operations with no
  AccessControl behavior behind them.

## Resolution boundary

This ticket settles scope and classification, not OpenAPI syntax, Laravel persistence mechanics, middleware,
transport authentication, queue topology, or frontend presentation. It remains independently takeable from
WF-001 because package capability discovery does not require the runtime topology.

## Resolution

The maintainer approved Common `1.5.3` / AccessControl `0.11.1` **for now** as the research baseline after
reviewing the [baseline comparison](../../research/WF-002-inventory-baseline.md). Recheck release availability and
contract deltas before implementation. Common `2.0` and AccessControl `1.0` are future candidates, not adopted
or required. Do not wait for them to continue research or assume they are drop-in replacements.

The [operation matrix](../../research/WF-002-access-control-0.11.1-inventory.md) accounts for all 39 command handlers
and 22 query handlers, maps the bounded adoption to the Symfony reference paths, and classifies the direct services
and host entrypoints for the wider map. The maintainer settled the wider scope as follows:

- Authorized humans can administer Agents, manage Feature flags, and request delivery or recovery for a specific
  retained credential operation in the browser. Show safe status; workers execute delivery, recovery and maintenance
  without returning credentials to the browser. Browser actions must not reissue a credential or start an unscoped sweep.
- Apply Managed Policy outside the browser. Its committed changes appear in the authorized UI through the current
  Roles and Permissions reads. Managed Roles and Permission definitions expose no browser actions. Authored Feature
  provisioning/preparation remains separate from browser Feature flag management.
- Keep inbound Agents/HMAC, MCP, public registration, user deletion, and email change out of this handoff unless
  explicitly selected later. The first React adoption remains unchanged.

Route and schema proposals go to [WF-003](WF-003-openapi-and-release-handshake.md); exact admission and operational
execution go to WF-005 and WF-006. This decision approves scope, not an implementation, dependency install, or deployment.

[TASK-00006](../../../tasks/archive/00006-TASK.md) upgrades the installed baseline to Common 1.4.0 / AccessControl
0.8.0. The [current bounded handoff](../../fight-package-baseline-1.4-0.8.md) records retained transaction/security
integration, principal/permission and representative message/handler/View observations, plus breaking Role,
registration, recovery and Agent contract boundaries. It is not the complete matrix or approval of API routes.
TASK-00001's earlier 1.2.0/0.4.0 inspection remains [historical evidence](../../fight-package-baseline.md), not the
current inventory input.

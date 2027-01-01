---
id: TICKET-00010
epic: EPIC-00001
title: Deliver a Real Permission-Protected API Slice
status: done
blocked_by: TICKET-00008, TICKET-00009
---

# Deliver a Real Permission-Protected API Slice

## Problem and outcome

Prove the aligned foundation through a real bounded HTTP read/write journey using package contracts, shared
application authorization, and authoritative persistence. Container-resolution inventories or synthetic routes
cannot establish this outcome.

## Scope

- In scope: the jointly selected production read/write journey; thin single-interaction Actions and named
  Responders; trusted authentication context; transport validation; shared permissions; safe package Views;
  JSend/status/header mapping; real persistence and applicable effects; safe failure presentation; non-HTTP
  evidence for the same authorization boundary; preserved HTML homepage.
- Out of scope: complete AccessControl API, SPA, MCP server/tool catalog, arbitrary new authentication journeys,
  test-only production routes, package-message aliases, duplicate policy wrappers, and new business behavior
  invented solely to exercise the foundation.

## Use cases and contracts

| Use case | Commands | Queries | Events | Expected effects |
| --- | --- | --- | --- | --- |
| Read an authorized resource | N/A: query does not mutate business state | Exact selected package query | N/A unless a real independently justified fact exists | Explicit safe View mapped to the endpoint response |
| Perform the selected authorized mutation | Exact selected package command | Required authoritative application lookups only | Preserve owning package events | Agreed state/audit/delivery effects, no extra transport policy |
| Reject invalid input or insufficient authority | Command does not perform protected work | No protected disclosure | No success fact | Safe validation/authentication/authorization response |
| Handle conflict, missing resource, or unexpected failure | Actual command/query failure contract | Actual operation context | Only legitimate failure/audit behavior | Context-specific status/envelope with secret-safe diagnostics |
| Invoke the protected use case outside HTTP | Same package/owned application entry path | Same protected query boundary | Same owning event contract | Equivalent authorization outcome without HTTP middleware |

## Validation and permissions

Authentication establishes trusted actor context using approved package and application contracts. Client actor,
target, role, or permission input must not become authority by assertion. Every exposed operation has an explicit
access classification and permission/ownership rule from TICKET-00008; Actions/Gates/Policies must not bypass or
reimplement that rule. Include stale/revoked-authority and target-information-leak behavior where applicable.

Validate transport shape without duplicating Domain invariants. Responders own status, headers, JSend, and safe
mapping; they neither fetch missing business data nor decide policy. An arbitrary lookup failure is not a public
404 without operation context. Never expose entities, credentials, hashes, grants, SQL, or arbitrary exception
messages. Keep the existing homepage HTML and map transport fields explicitly.

## Acceptance and evidence

- [ ] The approved journey has an explicit route/method, command/query, input/result, permission/target rule,
      expected effects, and success/failure contract. Every in-scope API operation is accounted for.
- [ ] Actual HTTP interactions reach the shared authorization and Eloquent-backed package use case through
      a named Action/Responder pair, with safe Views and explicit API presentation.
- [ ] Functional tests cover success, invalid input, missing/invalid authentication, insufficient permission,
      stale/revoked authority, and target-ownership outcomes. Conflict, missing-resource, throttling, and other
      categories are tested when applicable or explicitly justified as N/A for the chosen interaction.
- [ ] Unexpected failures produce sanitized responses and diagnostics. Denials prevent protected effects and
      disclosure; success cannot be inferred from a mapper-only or mock-call-sequence test.
- [ ] Non-HTTP application execution proves the same permission boundary. Future MCP can reuse that contract
      without a second permission engine; no MCP transport is implemented for this ticket.
- [ ] The homepage remains intact. The current canonical `./bin/build` passes; separately prove exact Unit-only
      owned-production coverage under the local policy and record local/hosted evidence accurately. A combined-suite
      result alone does not qualify. No certification subsystem or synthetic endpoint is added.
- [ ] Current instructions, affected Wayfinder decisions, and parent progress describe the delivered bounded
      slice without claiming the complete API/SPA capability map is finished.

## Decisions and dependencies

Depends on [TICKET-00008](00008-TICKET.md) and [TICKET-00009](00009-TICKET.md). The maintainer removed
[TICKET-00007](00007-TICKET.md) as a prerequisite in [WF-009](../../wayfinder/tickets/archive/WF-009-capability-spine-handoff.md).
Keep the general successor-gate work separate; this slice must pass the existing build and separately prove the
required Unit-only coverage.

[WF-005](../../wayfinder/tickets/archive/WF-005-http-and-security-conventions.md) selects `GET /api/v1/users/{userId}/sessions`
(`READ_SESSIONS`) and `DELETE /api/v1/users/{userId}/sessions/{sessionId}` (`DELETE_SESSIONS`). Use separate named
Action/Responder pairs, safe paged session Views, exact other-User target admission, and the required trimmed
reason only in the restricted audit. An admitted request is not cancelled by mid-request permission removal; the
next request is denied. Keep package-specific mutation checks.

Use the [accepted reference wire contract](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/scripts/account-openapi-contract.php),
not its implementation. List returns HTTP 200 with JSend success and a `SessionPage`: `page`, `per_page`,
`total_pages`, `total_records` and credential-free `records`. Accept one `page` (1–1000, default 1) and one
`per_page` (1–100, default 25) at most; no search/sort/filter inputs. Revocation accepts one JSON `reason`
(nonempty when trimmed, at most 500 characters, no control characters, links or likely secrets) and returns
HTTP 200 with JSend success and `data: null`. Both use `Cache-Control: no-store`; neither sets cookies.

Use safe JSend failures: 400 for invalid transport/input, 401 with `WWW-Authenticate: Bearer` for missing or
invalid current authentication, 403 for missing Permission or denied read scope, and one indistinguishable
409 for a revoke target that is absent, stale or belongs to a different User. Deny explicit self-targeting
on the admin paths. Repository/configuration faults remain sanitized server errors; do not turn them into
conflicts or authentication failures. Follow WF-005 for applicable browser-origin and retry metadata.

TICKET-00008 supplies the accepted consumer baseline and shared admission. TICKET-00009 supplies the accepted
PostgreSQL persistence proof. Verify the selected versions and both actual routes through the production
Laravel Kernel during implementation, including exact error and middleware ordering.
No test-only production route. This proof does not replace [TICKET-00015](00015-TICKET.md) and
[TICKET-00016](00016-TICKET.md).

## TASKs

<!-- planning:children -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TASK-00017](../../tasks/archive/00017-TASK.md) | Deliver the Protected Admin Session API | done | [TICKET-00010](00010-TICKET.md) | [TASK-00016](../../tasks/archive/00016-TASK.md) |
<!-- /planning:children -->

## Progress

[TASK-00017](../../tasks/archive/00017-TASK.md#accepted-implementation-checkpoint) completes the sole TASK for this
requirement. Independent Review and QA accepted both serving routes, safe response and refusal behavior, and
the exact revocation with restricted audit on PostgreSQL. The DELETE Action declares reason validation before
`handle()`, including NUL rejection. TASK-00014 retains the non-HTTP admission evidence. This is the first HTTP
proof, not an MCP transport, token issuer or account workspace. TICKET-00015 and TICKET-00016 retain the wider
account work.

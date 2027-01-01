---
id: TICKET-00008
epic: EPIC-00001
title: Enforce Shared Application Permission Policy
status: done
blocked_by: TICKET-00006
---

# Enforce Shared Application Permission Policy

## Problem and outcome

HTTP-only permission checks would let future MCP or other application callers bypass policy. Establish one
application authorization boundary using current Fight AccessControl contracts, with Laravel Gates/Policies
as framework-facing integration rather than a second authority.

## Scope

- In scope: operation/access classification for every in-scope command and query; trusted actor and target
  context; authoritative permission and ownership evaluation; explicit public-entry/system classifications;
  default denial; protected non-HTTP invocation; request/job-scoped authority; application-level outcomes and
  meaningful tests; the contract reused by subsequent persistence and HTTP delivery.
- Out of scope: MCP server/tool implementation, a competing role/permission engine, role-name shortcuts,
  retiring package authorization interfaces, Domain invocation awareness, full authentication journeys,
  exhaustive AccessControl operations, and synthetic production routes for test convenience.

## Use cases and contracts

| Use case | Commands | Queries | Events | Expected effects |
| --- | --- | --- | --- | --- |
| Invoke an explicitly permitted operation | Selected package command, unchanged | Selected package query, unchanged | Only the owning use case's actual facts | One authorized use case proceeds through its owning package/application boundary |
| Reject missing policy, permission, or target authority | Protected command must not execute | Protected data must not be returned | No protected success event | No protected state or external effect occurs |
| Invoke outside HTTP with trusted context | Same protected command path | Same protected query path | No renamed package events | Same permission outcome without relying on HTTP middleware |
| Handle public entry or system work | Only explicitly classified operations | Only explicitly classified operations | As required by the owning operation | No implicit bypass from absent user/session context |

## Session admission contract

| Operation | Required Permission | Bound target |
| --- | --- | --- |
| Admin `ListActiveSessions` | `READ_SESSIONS` | One exact existing other User; read only that User's usable sessions |
| Admin `RevokeSession` | `DELETE_SESSIONS` | One exact existing other User and one session belonging to that User |

Use managed `SUPER_ADMIN_ONLY` Permissions with explicit grants, not a role-name or administrator-label bypass.
Neither Permission implies the other, a self-service Permission, or Agent/system access.

On the actual serving Route objects, attach the released Laravel `PermissionMiddleware` and bind explicit
`PROTECTED` declarations before protected binding, validation and dispatch. Use a User-only `RequestAuthority`
from a fresh `CurrentPrincipalProvider` per invocation. The Laravel authentication adapter verifies the bearer
under WF-005 and supplies only User ID, current refresh-session ID and authentication version. Use the package's
documented principal composition to resolve current User/session/Role/Permission records. Derive the actor and
current-session ID from the admitted `SecurityContext`, not from request input or a copied attribute.

For the trusted non-HTTP proof, use an in-process invocation with its own verified User authentication context.
Share the operation declarations and inward `PermissionAdmission`; do not accept a caller-supplied principal or
permission list, provide a system bypass, or expose bare handler/bus dispatch as the protected entrypoint. Keep
the result scoped to one operation. There is no new Console or MCP entrypoint in this proof.

The package handlers both call `SessionAdministrationAuthorization`. Bind that port to the admitted operation
and actor, verify the exact existing other User, and match the handler's target to the bound User. For revocation
this must compare the owner of the session the handler actually reads in its transaction. The command carries
no target User ID. Keep the package's hook and revision checks; do not resolve Permissions again inside the hook.

## Validation and permissions

Resolve permission and target/ownership authority from supported package-backed state. Client-supplied role or
permission claims, UI visibility, and route reachability do not grant authority. Missing policies and required
identity fail closed. Actor/target context is validated at entry and bound to the operation; no transport can
substitute an arbitrary actor. Public entry operations, if introduced, need a deliberate access classification.

The Domain retains intrinsic business invariants; Application owns invocation authorization. Keep package
messages intact and introduce owned orchestration only for genuinely missing application policy. Application
must not depend on Laravel facades/concrete adapters. Resolve current authority when each request or non-HTTP
invocation is admitted. If a Permission is removed after admission, do not cancel the in-flight request on that
basis; the next request reads current authority and denies. Keep authority request/job scoped and do not add a
commit-time application permission check or remove any package-required mutation checks.

## Acceptance and evidence

- [ ] A bounded operation matrix maps each selected command/query to actor, target, required permission,
      ownership constraints, explicit public/system classification where relevant, and observable denial.
- [ ] Missing mappings, missing authority, insufficient permission, and target mismatch reject before protected
      execution or disclosure. No route, MCP adapter, or other entrypoint can choose an unchecked protected path.
- [ ] Laravel Gates/Policies and non-HTTP callers use the same application rule, without copied package policy
      or independent transport-specific decisions.
- [ ] Tests prove allowed and denied outcomes, unclassified operations, target mismatch, and request/job authority
      isolation. Tests assert effects/results, not merely an authorization mock's call sequence.
- [ ] Prove that authority removed before admission is denied and revocation after admission affects the next
      request. TICKET-00009 supplies real persistence evidence and TICKET-00010 the HTTP evidence. A request still
      obeys package target/state checks; Unit tests alone do not establish real persistence or HTTP behavior.
- [ ] Safe application denial/failure contracts can be mapped separately by HTTP and a future MCP adapter.
      No MCP server, fake HTTP route, or package message alias is required for this outcome.

## Decisions and dependencies

Depends on [TICKET-00006](00006-TICKET.md)'s verified public contracts. Coordinate with
[WF-002](../../wayfinder/tickets/archive/WF-002-access-control-capability-inventory.md) and
[WF-005](../../wayfinder/tickets/archive/WF-005-http-and-security-conventions.md).

The admission composition is documented in the [AccessControl v0.11.1 Laravel guide](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/docs/laravel-permission-admission.md).
The two operations use its documented adapter and `SessionAdministrationAuthorization` port. Missing or stale
User/session authority is an authentication rejection; missing Permission is a denial; composition and storage
faults are server failures, not anonymous fallback. TICKET-00010 owns the public response mapping.

The maintainer approved the solver-verified planning baseline: PHP 8.5.12, AccessControl 0.11.1, Common 1.5.3, Laravel 13.45.0
and Symfony HttpFoundation/HttpKernel 8.1.13. A scratch copy of the Laravel manifest and lock resolved with
Composer 2.11.1 against Packagist, keeping the existing development requirements. The first solve needed Symfony
DependencyInjection 8.1.13 to satisfy HttpKernel; it retained advisories on Config, Filesystem and YAML.
Updating those three in the scratch lock gave a clean `composer audit --locked` at the time of the check.
For TASK-00014, the maintainer subsequently approved PHP 8.5.13 for the CLI and FPM container pins only, to
pick up the [PHP engine and FPM fixes](../../tasks/archive/00014-TASK.md#decisions-and-coordination). The other package
versions in the approved baseline are unchanged.

The scratch operation used `--no-install --no-scripts --no-plugins`; the repository manifest and lock did not
change. This proves dependency resolution, not container compatibility or runtime support. Recheck current releases
and advisories before locking the implementation baseline and qualify it through the repository build and actual
Laravel Kernel. Do not add transitive packages as direct requirements just to reproduce the scratch solver.

## TASKs

<!-- planning:children -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TASK-00014](../../tasks/archive/00014-TASK.md) | Enforce Shared Admission for Admin Session Operations | done | [TICKET-00008](00008-TICKET.md) | — |
<!-- /planning:children -->

## Progress

The trusted actor, Permissions and admission/target boundary are traced to the released contract. The maintainer accepted
the clean-audit planning baseline and the single-TASK split. [TASK-00014](../../tasks/archive/00014-TASK.md) records
the independently accepted consumer implementation and its non-HTTP verification. This completes the sole TASK
for this TICKET. Real PostgreSQL persistence and atomic audit remain with [TICKET-00009](00009-TICKET.md);
[TICKET-00010](00010-TICKET.md) records the serving Kernel, route ordering and response mapping proof.

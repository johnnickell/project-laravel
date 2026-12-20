---
id: TICKET-00016
epic: EPIC-00001
title: Administer Users, Roles, and Permissions in the React Workspace
status: needs-info
blocked_by: TICKET-00015
---

# Administer Users, Roles, and Permissions in the React Workspace

## Problem and outcome

An authorized admin can use the Laravel-branded workspace to manage invitations, Users and custom Roles, inspect
Permissions and assignments, and manage other Users' sessions. The complete bounded human-account adoption is
usable and independently testable against the published React package and Laravel backend.

## Scope

- Use the shared package's public account screens and Bootstrap controls for Users, Roles and Permissions with
  Laravel-owned composition. Support ordinary and separately admitted elevated invitations, safe status and
  correction, eligible retry or resend, User detail and lifecycle actions, Role membership and other-user session
  administration. Reuse the protected session API and atomic restricted audit from TICKET-00010.
- Support custom Role create/rename/remove and eligible grants/revokes. Managed Roles and Permission definitions
  are read-only as definitions; approved policy changes appear through authoritative reads. Keep required
  confirmations and backend state/revision checks.
- Restore Users/Roles/Permissions paging, size and sort from copied URLs, reload and history. Keep unrelated URL
  options. Users support ID/Created; Roles and Permissions also support Name. Sort the authorized dataset with
  stable ties before paging, and return totals for that same dataset. No Access Control search or filters.
- Exclude user deletion, email change, public registration, Agent and Feature administration, realtime, managed
  policy editing, package publication, production deployment and wider product features.

## Use cases and contracts

| Use case | Commands | Queries | Events | Expected effects |
| --- | --- | --- | --- | --- |
| Issue or recover an invitation | Released invite, correction, retry and resend commands | Target-scoped invitation status | Canonical committed issuance and recovery facts | Record eligible delivery without blindly issuing a second User |
| Administer Users and sessions | Supported disable/enable/restore, Role assignment/removal, and admin session revoke | Safe Users list/detail, applicable membership and other-user session Views | Canonical mutation facts only after commit | Preserve exact target and authority boundaries; restrict the audit reason |
| Maintain a custom Role | Create, rename or remove a custom Role; grant/revoke eligible Permission | Safe Roles, Permissions and membership Views | Released Role facts only after commit | Enforce current revision/confirmation and refetch committed assignments |
| Restore an account list URL | N/A: navigation must not write business state | Bounded authorized page and matching total | N/A: browser state is not a domain event | Restore supported options without replaying a mutation or exposing stale data |

## Validation and permissions

Check live server authority at request admission. Keep separate classification and target checks for User reads,
invitation issuance/status/recovery, ordinary versus elevated assignment, catalogs and membership, and self versus
admin sessions. Block managed-definition edits, ineligible grants and stale Role writes. Present honest rejection,
conflict and unconfirmed outcomes; reread state rather than retrying an uncertain write.

## Acceptance and evidence

- [ ] The actual published package, Laravel endpoints and PostgreSQL state support the full scoped admin journeys,
      including confirmed/denied cases and captured invitation recovery without duplicate issuance. Verify denied,
      wrong-target and stale requests have no protected effect or disclosure. Prove admin session audit stays private.
- [ ] Real browser checks cover keyboard/focus and narrow/wide views, list and detail navigation, confirmation and
      rereads, and independent Users/Roles/Permissions URLs. Verify reload and Back/Forward, empty and changed totals,
      allowed sorts and disabled search/filters. Preserve the API omitted sort and published UI defaults.
- [ ] Complete the [WF-003 generated TypeScript trial](../wayfinder/tickets/WF-003-openapi-and-release-handshake.md)
      on one real paginated Users response. Compile a Laravel-owned consumer against the generated import and check
      emitted JSON against the PHP-authored OpenAPI schema, including nested Roles and null/missing required fields.
      Do not generate a second runtime client or replace the package's decoder.
- [ ] Run the current `./bin/build`, focused browser/API and persistence checks, planning and diff checks. Provide
      exact Unit-only owned-production evidence and independent Review/QA. Qualify deployment configuration, not
      real mail or production rollout. Do not count another host's acceptance as this Laravel result.

## Decisions and dependencies

Follows [TICKET-00015](00015-TICKET.md) and reuses the first protected API proof in [TICKET-00010](00010-TICKET.md).
Follow [WF-002](../wayfinder/tickets/WF-002-access-control-capability-inventory.md),
[WF-005](../wayfinder/tickets/WF-005-http-and-security-conventions.md), and [WF-006](../wayfinder/tickets/WF-006-queues-scheduling-and-mail.md).
This requirement completes the bounded adoption with its predecessor; it does not turn wider map decisions into
implementation scope. [Agent OS TASK-00601](https://github.com/johnnickell/fight-agent-os/blob/a03dcfd71e1f6de6a3ed815c2d93b0e048eaccda/planning/tasks/00601-TASK.md)
tracks the outcome, while Laravel owns implementation and acceptance.

Keep the dependency on [TICKET-00015](00015-TICKET.md). It still protects delivery of the predecessor workspace,
account routes and private docs before admin expansion. It cannot delay the bootstrap-first cutover: Artisan
bootstrap is [TASK-00043](../tasks/00043-TASK.md) under that predecessor and does not depend on this TICKET.
Neither the distinct private docs/Swagger UI nor the admin workspace, URL behavior and Users-response type trial
are replaced by supplier qualification.

## TASKs

<!-- planning:children -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TASK-00022](../tasks/00022-TASK.md) | Administer Custom Roles and Inspect Permissions | needs-info | [TICKET-00016](00016-TICKET.md) | [TASK-00021](../tasks/00021-TASK.md) |
| [TASK-00023](../tasks/00023-TASK.md) | Administer Users, Role Assignments, and Sessions | needs-info | [TICKET-00016](00016-TICKET.md) | [TASK-00022](../tasks/00022-TASK.md) |
| [TASK-00024](../tasks/00024-TASK.md) | Issue and Recover Ordinary and Elevated Invitations | needs-info | [TICKET-00016](00016-TICKET.md) | [TASK-00023](../tasks/00023-TASK.md) |
<!-- /planning:children -->

## Progress

The maintainer approved the original split; its scope and local dependencies remain. Pause
[TASK-00022](../tasks/00022-TASK.md), [TASK-00023](../tasks/00023-TASK.md) and [TASK-00024](../tasks/00024-TASK.md)
until the Access Control owner supplies the use-case evidence and installable package references named in each
TASK. That includes an explicit decision on elevated invitation issuance, not covered by the ordinary invitation
or active-User appointment contracts. The Laravel planning owner must map each result to existing host evidence
and remaining host work before resuming. Do not cancel a slice until a concrete replacement owns its full scope.

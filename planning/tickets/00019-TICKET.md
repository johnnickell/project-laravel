---
id: TICKET-00019
epic: EPIC-00005
title: Read exact invitation delivery status through Laravel HTTP
status: needs-info
blocked_by:
---

# Read exact invitation delivery status through Laravel HTTP

## Problem and outcome

Laravel has no HTTP status lookup for a pending ordinary invitation. An admitted caller can use the original
User ID to see its current delivery state, not whether an earlier transaction rolled back or mail arrived.

## Scope

- Native versioned status route and qualification against the tagged AccessControl package.
- No issuance, delivery mutations, directory access or changes to trusted CLI behavior.

## Use cases and contracts

| Use case | Commands | Queries | Events | Expected effects |
| --- | --- | --- | --- | --- |
| Inspect one invitation | None | `FindPendingInvitationDeliveryStatus` for the admitted `UserId` | None | Safe status or absence, without writes |

## Validation and permissions

Require current `MANAGE_INVITATION_DELIVERY` scoped to the target, or a human Super Admin in the separate
`MANAGE_USER_INVITATIONS` workflow. Refuse before dispatch; no directory grant or credential disclosure.

## Acceptance and evidence

- [ ] Qualify admission, exact dispatch, safe status and indistinguishable absence for missing or ineligible
      records, read-only persistence and native OpenAPI agreement.

## Decisions and dependencies

The [implementation TASK](../tasks/00056-TASK.md) owns the release gate and proof. The
[issuance requirement](00018-TICKET.md) remains separate and unchanged.

## TASKs

<!-- planning:children -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TASK-00056](../tasks/00056-TASK.md) | Adopt exact invitation delivery inspection in Laravel | needs-info | [TICKET-00019](00019-TICKET.md) | — |
<!-- /planning:children -->

## Progress

Planned only; awaiting a tagged package with the scoped query.

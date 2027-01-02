---
id: TICKET-00018
epic: EPIC-00004
title: Issue an ordinary invitation through Laravel HTTP
status: done
blocked_by:
---

# Issue an ordinary invitation through Laravel HTTP

## Problem and outcome

Laravel can redeem an invitation but has no ordinary issuance endpoint. An authenticated User with `INVITE_USERS`
can submit an email and receive confirmation that one pending ordinary invitation was recorded, not that mail arrived.

## Scope

- Native HTTP issuance and qualification of the host integration with the published AccessControl contract.
- No invitation inspection, retry, resend, correction, Role elevation, directory access, or changes to bootstrap or activation.

## Use cases and contracts

| Use case | Commands | Queries | Events | Expected effects |
| --- | --- | --- | --- | --- |
| Issue an ordinary invitation | `InvitePendingUser` | None in issuance | Released post-commit invitation fact | Commit the pending User, baseline managed membership, grant, durable delivery and required audit together |

## Validation and permissions

Admit live `INVITE_USERS` before protected input validation. Accept only `email`. Refusals must not write or
reveal protected state. If commit cannot be confirmed, retain the original User ID for separately authorized inspection.

## Acceptance and evidence

- [x] Qualify the actual Laravel request, permission, atomic persistence and post-commit delivery boundaries,
      including safe refusal and uncertainty, against the published package.

## Decisions and dependencies

The [TASK](../tasks/00055-TASK.md#decisions-and-coordination) records the stable supplier release and implementation authorization. This requirement
is not a reopening or replacement of the historical [TICKET-00016](archive/00016-TICKET.md).

## TASKs

<!-- planning:children -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TASK-00055](../tasks/00055-TASK.md) | Adopt ordinary invitation issuance in Laravel | done | [TICKET-00018](00018-TICKET.md) | — |
<!-- /planning:children -->

## Progress

[TASK-00055](../tasks/00055-TASK.md#completion-notes) qualified the Laravel request, admission, atomic
PostgreSQL effects and post-commit delivery against AccessControl v0.14.0, including safe refusals and
unconfirmed-commit handling.

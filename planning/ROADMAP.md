# Roadmap

## Current release priority

[Simplify admin session admission](tasks/00053-TASK.md) before extending the pattern to more routes.
[Use the shared validation exporter](tasks/00050-TASK.md) for existing account forms. The accepted
[Artisan bootstrap cutover](tasks/00043-TASK.md) adopts Common v2.1.0 and AccessControl v0.13.0 together.
Each host verifies its native command and retains its database and authorization boundaries.

Follow the [AccessControl feature sequence](https://github.com/johnnickell/fight-access-control/blob/develop/planning/epics/00022-EPIC.md)
one operation at a time through v1.0.0. Next come invitations and activation. Create work only for a real gap.

[Previous release plan and decisions](https://github.com/johnnickell/project-laravel/blob/1f0534e7b0f3effc770ea5e0f97b7cd9c51dd2ca/planning/ROADMAP.md)

## Route to 1.0

Use the [current release priority](#current-release-priority).

## Current execution

<!-- planning:execution -->
| Route | TASK | Title | Status | Readiness |
| --- | --- | --- | --- | --- |
| Ready Frontier | [TASK-00053](tasks/00053-TASK.md) | Simplify Laravel admin session admission and dispatch | ready-for-agent | — |
<!-- /planning:execution -->

## EPIC status

<!-- planning:epics -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [EPIC-00001](epics/00001-EPIC.md) | Align the Laravel Application Foundation and Shared Authorization | in-progress | — | — |
<!-- /planning:epics -->

## Planning Frontier

<!-- planning:frontier -->
No decomposition frontier.
<!-- /planning:frontier -->

## Completed / Released

TASK-00001/TICKET-00006 are accepted at `03207b9` for the released-package consumer cutover and certification retirement.
The final-delivery review accepts `fbd110f`, and local develop includes PR #10's merge at `f13a727`.
This current routing reconciliation does not rewrite the original acceptance checkpoint or claim release/deployment.

[EPIC-00002](epics/00002-EPIC.md) preserves the completed governed starter foundation through TICKET-00001 and
TASK-00002. Historical Common adoption, gate and recertification are retained under TICKET-00002/TASK-00003,
TICKET-00004/TASK-00004 and TICKET-00005/TASK-00005. These records stay live and use the same hierarchy; no archive,
new verification, release or deployment is claimed by migrating them.

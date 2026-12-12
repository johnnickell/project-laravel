---
id: TICKET-00007
epic: EPIC-00001
title: Verify the Application Through a Running Compose Stack
status: ready-for-agent
blocked_by: TICKET-00006
---

# Verify the Application Through a Running Compose Stack

## Problem and outcome

Separate local Compose setup from application verification. Developers run a thin wrapper against the
running stack; hosted CI runs the same PHP build script directly after installing its dependencies.

## Scope

- In scope: thin `./bin/build` Compose exec wrapper; `scripts/build.php` named fail-fast phases; consistent
  repository-owned setup/lifecycle/focused-check commands; Pint-compatible standards and inward-dependency
  enforcement; one execution of each suite with Unit-only coverage; actual frontend checks; explicit CI setup;
  `var/cache/` artifacts; direct operational verification and developer documentation.
- Out of scope: package certification, tooling/configuration/meta-tests, synthetic invalid fixtures, automatic
  provisioning inside `build`, a new package, speculative frontend harnesses, and the complete future
  MySQL/Redis/Horizon/Mercure runtime topology.

## Use cases and contracts

| Use case | Commands | Queries | Events | Expected effects |
| --- | --- | --- | --- | --- |
| Prepare the local stack explicitly | Repository lifecycle/setup commands; no business commands | Service readiness inspection; no business query | N/A: no business facts | Dependencies and a running service suitable for verification |
| Verify application changes | Local `./bin/build`; hosted `scripts/build.php` directly | Quality tools inspect owned artifacts | N/A: no business facts | Fail-fast named verdict, coverage report, permitted caches/build artifacts |
| Run verification without a required service | Same build entrypoint | Readiness precondition | N/A | Clear failure without starting services, installing dependencies, or building images |

## Validation and permissions

Preserve container/user permissions and worktree-safe ownership of runtime and cache artifacts. Do not expose
setup credentials in logs or require agent access beyond the repository-owned runtime contract. Business
permissions and payload validation are N/A: this is an operational gate, not a new business entrypoint.

Setup/install/update/audit operations remain explicit and separate. The canonical gate may produce ordinary
coverage/cache/frontend artifacts, but must not rewrite source, planning, locks, or dependencies. Its planning
phase uses the read-only check, not `--write`.

## Acceptance and evidence

- [ ] `./bin/build` is a thin noninteractive Docker Compose exec wrapper for `scripts/build.php` in the running
      application stack and fails clearly when required service/setup prerequisites are unavailable.
- [ ] PHP syntax, Pint, the package-shipped `FightCommon` PHPCS standard, PHPStan, Deptrac, Rector dry-run,
      and appropriate frontend checks run as named, fail-fast phases.
- [ ] Every configured application suite executes once through Pest. Direct Unit tests alone must reach exact
      100% statement coverage of owned production PHP; other suites do not count toward that threshold.
- [ ] No image builds, dependency installs/updates/audits, implicit stack startup, support lanes, or certification
      receipts remain in the pre-submit gate. No wrappers/tools/configuration tests are added to the product suite.
- [ ] The gate retains planning validation and the homepage/application smoke contract. Cache artifacts remain
      under `var/cache/`; source and locks do not change as a build side effect.
- [ ] Hosted CI installs required dependencies, including `composer install` with development dependencies,
      then runs `scripts/build.php` directly without calling `./bin/build`. Local and exact-head hosted results
      are recorded separately.
- [ ] Setup, focused verification, full verification, failure, and shutdown instructions match observed behavior.
      Verify them directly rather than constructing a test suite for the wrappers or orchestrator.

## Decisions and dependencies

The maintainer accepted the [shared gate policy](00011-TICKET.md#approved-gate-policy): Unit-only coverage,
package-shipped PHPCS rules, no separate clean production-install check, and direct hosted invocation of the
PHP build script after dependency setup. This ticket owns the local Compose wrapper and lifecycle; coordinate
decomposition with TICKET-00011 so shared gate work is planned once.

The build direction is approved in [EPIC-00001](../epics/00001-EPIC.md). Deliver after
[TICKET-00006](00006-TICKET.md) removes package-certification obligations. Coordinate the bounded running-service,
setup, and cache contract with [WF-001](../wayfinder/tickets/WF-001-development-runtime-topology.md); do not
silently settle or implement the map's entire expanded runtime. If that coordination exposes an unresolved
scope decision, return this record to `needs-info` before creating an executable TASK.

This replaces the self-provisioning design in [TICKET-00004](00004-TICKET.md), not its historical successful results.
The current gate remains authoritative until the replacement lands.

## TASKs

<!-- planning:children -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TASK-00029](../tasks/00029-TASK.md) | Run the local quality gate in the selected Compose stack | ready-for-agent | [TICKET-00007](00007-TICKET.md) | [TASK-00028](../tasks/00028-TASK.md) |
<!-- /planning:children -->

## Progress

The maintainer approved [TASK-00029](../tasks/00029-TASK.md) as the complete implementation plan for this ticket.
It depends on [TASK-00028](../tasks/00028-TASK.md)'s shared PHP gate and retains qualified local reuse only after
checking the selected stack and its prerequisites. TICKET-00006 is complete. The current build and CI are unchanged.

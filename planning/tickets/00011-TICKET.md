---
id: TICKET-00011
epic: EPIC-00001
title: Establish the Lean Laravel Pre-Submit Quality Gate
status: ready-for-agent
blocked_by: TICKET-00006
---

# Establish the Lean Laravel Pre-Submit Quality Gate

## Migration history

This is the complete non-archived lean-gate requirement merged into develop by PR #9 at
`b1d540c0170e7aa686793b5047f768715aaa0079`, formerly T-00006 under PRD-00002. The reviewed feature branch
already used T-00006 for package adoption. Under the maintainer's complete migration/collision-correction
request, the requirement moved to EPIC-00001 and eventually became TICKET-00011.
See the [migration mapping](../MIGRATION.md) for immutable provenance.
The migration held decomposition until the maintainer reconciled this requirement with
[TICKET-00007](00007-TICKET.md). Package adoption remains a prerequisite; this decision does not change
TASK-00001's scope.

## Approved gate policy

- Direct Unit tests alone must reach exact 100% statement coverage of owned production PHP. Other suites
  still run, but their coverage does not satisfy the Unit threshold.
- Use the `FightCommon` PHPCS standard shipped by the installed Composer package. Laravel owns its scan
  paths and exclusions and keeps Pint as its formatter.
- Do not add a separate clean production-install check. The ordinary build uses installed dependencies,
  including development tools such as PHPUnit.
- Hosted CI installs required dependencies, runs `composer install` with development dependencies, then
  invokes `scripts/build.php` directly, not the Docker-based `./bin/build` wrapper. Local developers keep
  the Compose wrapper defined in TICKET-00007. The PHP script is the shared gate.

## Outcome

Replace the historical certification-oriented gate with one Laravel-owned PHP build script. This is the
local successor to Fight Common [T-00087](https://github.com/johnnickell/fight-common/blob/develop/planning/tickets/00087-TICKET.md)
and [ADR 0026](https://github.com/johnnickell/fight-common/blob/develop/planning/adr/0026-lean-pre-submit-and-release-qualification.md).

## Scope

- Require `johnnickell/fight-common:^1.2` and the installed `FightCommon` PHPCS standard; keep repository-owned
  scan paths and exclusions.
- Make `scripts/build.php` the shared local and hosted pre-submit gate. It runs each retained Unit, Integration,
  Functional, frontend, and browser suite exactly once, plus Composer validation, syntax/formatting, PHPCS,
  PHPStan, Deptrac, and Rector dry-run.
- Direct Unit tests alone prove exact 100% statement coverage of owned production code with `#[CoversClass]`.
  Retained framework boundaries and valuable application journeys use `#[CoversNothing]`.
- Keep framework-native boundary coverage and valuable Laravel journeys. Framework types remain in Adapter and
  composition code under Adapter -> Application -> Domain.

## Exclusions and Cleanup

- Remove receipt generation/authority, candidate validation, lowest/latest lanes, clean production-install
  inspection, auxiliary locks/digests, and Fight Common feature-certification journeys from ordinary builds.
- Remove broad Fight Common feature journeys that do not protect Laravel-owned behavior.
- Do not test build scripts, CI, configuration, coverage tooling, receipts, certification-only fixtures, or
  documentation. Hosted CI results remain separate delivery evidence.

## Use cases and contracts

| Use case | Commands | Queries | Events | Expected effects |
| --- | --- | --- | --- | --- |
| Verify owned Laravel behavior | Canonical build; no business command | Quality tools and real application boundaries | N/A: operational maintenance | Fail-fast local verdict with separate hosted delivery evidence |

## Validation and permissions

Preserve native framework boundaries, credentials and runtime/cache ownership. No new business actor/target,
permission or API entrypoint is introduced. Do not manufacture tests to satisfy a coverage denominator. Resolve
the split with TICKET-00007 during TASK decomposition so shared gate work is planned once. This decision does
not authorize source or workflow changes.

## Acceptance Criteria

- [ ] `scripts/build.php` runs the same ordered checks locally and in hosted CI and executes every retained
      suite once. CI installs required dependencies, including `composer install` with development dependencies,
      then invokes the script directly; it does not call `./bin/build`.
- [ ] The installed package constraint and `FightCommon` standard, local paths/exclusions, Composer validation,
      formatting, PHPStan, Deptrac, Rector dry-run, and exact Unit-only coverage are enforced.
- [ ] Unit tests use `#[CoversClass]`; retained Integration/Functional/frontend/browser boundary and journey tests
      use `#[CoversNothing]` and do not hide missing direct Unit coverage.
- [ ] Laravel-owned boundary behavior and valuable product journeys remain; framework types stay out of Domain and
      Application.
- [ ] Historical receipts and completed tickets remain historical records, but ordinary builds contain none of
      their lanes, authorities, locks, digests, or candidate qualification.

## Verification

- Run focused retained suites while changing them, then `./bin/build` for the implementation verdict.
- Confirm hosted CI installs dependencies and calls `scripts/build.php` directly. Record hosted status
  separately from local evidence.

## TASKs

<!-- planning:children -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TASK-00028](../tasks/00028-TASK.md) | Run one shared Laravel quality gate locally and in CI | ready-for-agent | [TICKET-00011](00011-TICKET.md) | [TASK-00030](../tasks/00030-TASK.md), [TASK-00032](../tasks/00032-TASK.md) |
<!-- /planning:children -->

## Progress

The maintainer approved [TASK-00028](../tasks/00028-TASK.md) as the complete implementation plan for this ticket.
It owns the shared PHP checks and direct hosted invocation. [TASK-00029](../tasks/00029-TASK.md) will reuse it
for the local Compose wrapper and lifecycle. No acceptance checkboxes are complete; the current build and CI are unchanged.

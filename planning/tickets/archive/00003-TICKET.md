---
id: TICKET-00003
epic: EPIC-00003
title: Prepare Fight Common 2.0 Migration
status: done
blocked_by:
---

# Prepare Fight Common 2.0 Migration

## Problem and outcome

The Laravel lock still selects Common v1.5.3 and AccessControl v0.11.1. Published AccessControl v0.13.0
supports Common v2.0.0, but Laravel cannot adopt it unchanged. [TASK-00048](../../tasks/archive/00048-TASK.md) records the
accepted trial install, host impact inventory and migration handoff.

## Scope and acceptance

- [x] Identify affected Laravel callers and worker data, verify the candidate pair in isolation and hand off
  the smallest migration to [TASK-00043](../../tasks/archive/00043-TASK.md). Keep the current operator procedure until parity.
- [x] Verify the dependency evidence independently before changing the committed pair. No application behavior,
  installed authority, release or deployment changes belong to this assessment.

## TASKs

<!-- planning:children -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TASK-00048](../../tasks/archive/00048-TASK.md) | Qualify Common 2 and AccessControl together in Laravel | done | [TICKET-00003](00003-TICKET.md) | — |
<!-- /planning:children -->

## Progress

Independent Review and QA accepted the qualification: the published pair installs, but Laravel admission,
staged Artisan bootstrap and bootstrap marker persistence need host changes. The committed pair is unchanged.
Adoption and native bootstrap qualification remain with TASK-00043.

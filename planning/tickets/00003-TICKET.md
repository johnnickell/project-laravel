---
id: TICKET-00003
epic: EPIC-00003
title: Prepare Fight Common 2.0 Migration
status: ready-for-agent
blocked_by:
---

# Prepare Fight Common 2.0 Migration

## Problem and outcome

The published Common 2 contract, removal inventory and upgrade guide are available. The current AccessControl
release excludes Common 2. [TASK-00048](../tasks/00048-TASK.md) owns the local impact inventory and trial install.

## Scope and acceptance

- [ ] Identify affected Laravel callers and worker data, verify the candidate pair in isolation and hand off
  the smallest migration to [TASK-00043](../tasks/00043-TASK.md). Keep the current operator procedure until parity.
- [ ] Verify the dependency evidence independently before changing the committed pair. No application behavior,
  installed authority, release or deployment changes belong to this assessment.

## TASKs

<!-- planning:children -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TASK-00048](../tasks/00048-TASK.md) | Qualify Common 2 and AccessControl together in Laravel | ready-for-agent | [TICKET-00003](00003-TICKET.md) | — |
<!-- /planning:children -->

## Progress

The inventory is ready. Adoption and starter qualification remain outstanding.

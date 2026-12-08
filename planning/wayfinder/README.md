# Wayfinder Maps

Wayfinder maps chart an uncertain feature before it becomes an approved EPIC, requirements TICKETs, and
implementation TASKs; PRDs are optional supporting specifications. A map is an
index of linked decision tickets, not a second source of decisions. Start with an active map's **Frontier**; when
none is available, offer to chart a new feature.

## Active maps

None.

## Closed maps with planning handoffs

| Map | Approved handoff | Next phase |
|---|---|---|
| [Complete Laravel AccessControl API and SPA](complete-access-control-api-and-spa-map.md) | [WF-009](tickets/WF-009-capability-spine-handoff.md) → [EPIC-00001](../epics/00001-EPIC.md) | Bounded adoption TASKs approved; use the [TASK Board](../tasks/BOARD.md) for execution routing. |

Use `_MAP_TEMPLATE.md` and `tickets/_WAYFINDER_TICKET_TEMPLATE.md` for new work. `research/` holds linked
evidence, never a parallel decision record. Archive only through `../../bin/archive-planning` after a map is Closed,
its decisions are Closed, its frontier is empty, and its implementation handoff is linked.

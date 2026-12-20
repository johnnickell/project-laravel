# Requirements TICKETs

Every live TICKET owns cohesive requirements under an EPIC. Implementation and historical delivery evidence
belong to child TASKs. [The TASK Board](../tasks/BOARD.md) is the only execution frontier.

The [complete migration map](../MIGRATION.md) records original identities and where historical evidence moved.
TICKET-00003 remains `needs-info`. TICKET-00007 and TICKET-00011 are ready for coordinated TASK decomposition;
see the [approved gate policy](00011-TICKET.md#approved-gate-policy). TICKETs are not executable work.
Use [_TICKET_TEMPLATE.md](_TICKET_TEMPLATE.md).

<!-- planning:index -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TICKET-00001](00001-TICKET.md) | Establish the Canonical Full-Stack Laravel Starter Foundation | done | [EPIC-00002](../epics/00002-EPIC.md) | — |
| [TICKET-00002](00002-TICKET.md) | Adopt Fight Common 1.2 | done | [EPIC-00003](../epics/00003-EPIC.md) | — |
| [TICKET-00003](00003-TICKET.md) | Prepare Fight Common 2.0 Migration | needs-info | [EPIC-00003](../epics/00003-EPIC.md) | — |
| [TICKET-00004](00004-TICKET.md) | Establish the Canonical Laravel Pre-Submit Quality Gate | done | [EPIC-00003](../epics/00003-EPIC.md) | — |
| [TICKET-00005](00005-TICKET.md) | Re-certify Rewritten Fight Common Candidate | done | [EPIC-00003](../epics/00003-EPIC.md) | — |
| [TICKET-00006](00006-TICKET.md) | Adopt Current Fight Packages as an Application Consumer | done | [EPIC-00001](../epics/00001-EPIC.md) | — |
| [TICKET-00007](00007-TICKET.md) | Verify the Application Through a Running Compose Stack | ready-for-agent | [EPIC-00001](../epics/00001-EPIC.md) | [TICKET-00006](00006-TICKET.md) |
| [TICKET-00008](00008-TICKET.md) | Enforce Shared Application Permission Policy | done | [EPIC-00001](../epics/00001-EPIC.md) | [TICKET-00006](00006-TICKET.md) |
| [TICKET-00009](00009-TICKET.md) | Persist Authoritative AccessControl State and Required Effects | done | [EPIC-00001](../epics/00001-EPIC.md) | [TICKET-00006](00006-TICKET.md), [TICKET-00008](00008-TICKET.md) |
| [TICKET-00010](00010-TICKET.md) | Deliver a Real Permission-Protected API Slice | done | [EPIC-00001](../epics/00001-EPIC.md) | [TICKET-00008](00008-TICKET.md), [TICKET-00009](00009-TICKET.md) |
| [TICKET-00011](00011-TICKET.md) | Establish the Lean Laravel Pre-Submit Quality Gate | ready-for-agent | [EPIC-00001](../epics/00001-EPIC.md) | [TICKET-00006](00006-TICKET.md) |
| [TICKET-00012](00012-TICKET.md) | Upgrade the Laravel Consumer to Current Stable Fight Packages | done | [EPIC-00001](../epics/00001-EPIC.md) | [TICKET-00006](00006-TICKET.md) |
| [TICKET-00013](00013-TICKET.md) | Bind Shared Engineering Workflows to Laravel | done | [EPIC-00001](../epics/00001-EPIC.md) | — |
| [TICKET-00014](00014-TICKET.md) | Define Prospective Acceptance and Administrative Closeout | done | [EPIC-00001](../epics/00001-EPIC.md) | — |
| [TICKET-00015](00015-TICKET.md) | Sign In, Recover an Account, and Manage Personal Sessions | ready-for-agent | [EPIC-00001](../epics/00001-EPIC.md) | [TICKET-00010](00010-TICKET.md) |
| [TICKET-00016](00016-TICKET.md) | Administer Users, Roles, and Permissions in the React Workspace | ready-for-agent | [EPIC-00001](../epics/00001-EPIC.md) | [TICKET-00015](00015-TICKET.md) |
| [TICKET-00017](00017-TICKET.md) | Make Laravel Starter Guidance Shorter and Easier to Apply | needs-info | [EPIC-00001](../epics/00001-EPIC.md) | — |
<!-- /planning:index -->

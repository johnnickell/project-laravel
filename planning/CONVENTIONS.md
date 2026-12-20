# Planning Conventions

## Lightweight work routing

For “What's next?”, `next`, or an unqualified `/ask-matt`, use the routing entry in root AGENTS.md.
This read-only path precedes general orientation; full implementation, review, QA and delivery requirements
still apply when the selected workflow is invoked.

1. Run read-only `./bin/planning-check` once before selection. Failure stops selection with the actual error
   and planning-owner handoff; do not refresh views. Historical publication checkpoints do not create current
   merge actions. Land verifies its exact live subject during publication or explicit resume; routing never
   scans historical PRs or requests recurring post-merge planning maintenance.
2. Read only the Board's current human decision, active work, and (if no active work) first ready entry.
   Use local section names and authoritative order. Return all active TASKs, not a new winner. Inspect selected
   TASK metadata and its current handoff, plus blocker metadata only as needed. An unresolved contradiction
   is a named input gap, not permission to audit every record or infer acceptance from `done`.
3. Read the Wayfinder index's map-status/frontier inventory. Closed or decision-complete maps need no historical
   reread. For active/open maps, read only current frontier and decision/dependency status or explicit external
   prerequisite evidence needed for availability. Unknown state or an absent frontier needs its owner's input.
   Multiple available maps remain independent choices; no global priority is implied.
4. Use the Board/Roadmap's current planning handoff for unfinished decomposition, including closed maps.
   Verify the named phase in the owning record's current progress/approval section. Map closure, parent status
   and child counts do not prove complete decomposition. If the handoff is missing or contradictory, report
   the missing phase/owner; do not reconstruct it by reading every closed map and descendant.
5. Read canonical review/QA identity and disposition only when they change the selected route. Unresolved
   identity is an evidence handoff, never acceptance. Resolve capabilities under
   [implementation routing](#implementation-routing); load full skill instructions and references when invoked,
   not merely to recommend them.

Prefer heading searches and bounded section reads. Aim to retrieve no more than about 24,000 characters
of routing evidence; stop with a precise unresolved input before exceeding that scope unless the user requests
a deeper audit. Do not read append-only task histories, other worktrees' entire tasks, general architecture,
or all receiving skills to produce a recommendation. Return TASK, WAYFINDER, and relevant PLANNING/HUMAN INPUT;
stop without invoking a workflow or changing files. Missing indexes are reported, not fabricated.

During authorized planning updates, keep authored planning/decomposition handoffs source-linked and concise:
target, phase, pending decision/owner. Generated Board/Roadmap summaries own current TASK selection; do not
repeat it in authored prose. Live delivery results belong in the actual PR and ignored Land receipt;
TASK completion notes preserve acceptance and historical publication, not a persistent pending-merge queue.
Keep Wayfinder pointers current. These views are navigation aids, not acceptance or delivery proof. Preserve
historical decisions and label superseded checkpoints; reconcile affected READMEs rather than copying live state.

Routing sources: [TASK Board](tasks/BOARD.md), [Wayfinder inventory](wayfinder/README.md), [Roadmap](ROADMAP.md).

This document is the canonical planning authority for Fight Laravel Starter. The human-approved lifecycle is
**EPIC → TICKET → TASK**. All non-archived records use it, including migrated historical work. The
[complete migration map](MIGRATION.md) records renamed/moved identities and inherited evidence without claiming
unfinished work is complete. There is no live legacy-record exception.

## Implementation routing

For an approved executable TASK needing new implementation or confirmed implementation/QA defect repair,
recommend `/skill:build TASK-NNNNN` with its actual ID by default. Use `/skill:work TASK-NNNNN` only when the
operator explicitly requests implementation alone. A recommendation neither invokes a workflow nor grants
mutation, delegation or publication authority. During an already authorized Build, its coordinator owns stage
continuation and the shared revision allowance; do not start a nested Build or reset that allowance.

Use the [Laravel workflow binding](agents/workflow-binding.md#resolve-the-target-and-capability) for provider
capability resolution. If the resource or authority cannot be established, name the missing prerequisite and
stop the affected action; do not silently substitute Work for Build.

Preserve evidence-specific routes: committed Work goes to independent `/skill:review TASK-NNNNN`; accepted
implementation with applicable QA outstanding goes to independent `/skill:qa TASK-NNNNN`; accepted implementation
with satisfied QA goes to authorized `/skill:land TASK-NNNNN`, subject to the TASK's proof requirements.
QA INCOMPLETE names its prerequisite before QA resumes. For TASKs that explicitly adopt
[prospective acceptance and closeout](#prospective-acceptance-and-closeout), pending required delivery proof
stays with Land; it is not a merge-only check on a ready PR. Planning, unavailable evidence and human decisions keep their actual owner; no default Build
recommendation overrides these routes or an explicit implementation-alone request. Use the
[binding's evidence rules](agents/workflow-binding.md#match-the-handoff-before-advancing) before advancing.

## QA ownership and unavailable evidence

Work runs the implementation checks. After independent Review accepts the candidate, the QA agent performs
applicable independent verification, including steps described as manual, and collects sanitized evidence.
TASK authors specify the fixture and prerequisites, interface, action, expected result, rejection cases and
evidence. Use authorized disposable data, real browser or terminal automation, direct inspection and applicable
revision-matched evidence. A person may preview the result voluntarily; delivery never requires them to reproduce
an issue, watch a run, return artifacts, confirm a test result or grant a testing waiver.

If access, a fixture, a service or a tool is unavailable, verify what is independent of it. Mark the affected
required check unverified and use the [QA handoff](agents/workflow-binding.md#match-the-handoff-before-advancing).
Record the missing behavior and impact, exact prerequisite, owner and next team action. Do not substitute a person
for the missing capability, weaken a check or treat it as passed or N/A. Resume the affected verification in QA
when the prerequisite is available. Keep confirmed defects and their repair route separate.

Preserve genuine decisions and authority boundaries: an owner can approve access or scope, choose product or
rollout policy, or merge. Those actions do not verify a result. This rule grants no access or permission to change
shared settings, and does not waive independent Review, QA or required hosted proof.

## Hierarchy and ownership

| Level | Owns | Path and ID |
| --- | --- | --- |
| EPIC | Approved destination, outcome, boundaries | `epics/00001-EPIC.md` · `EPIC-00001` |
| TICKET | Cohesive use cases, requirements, acceptance evidence | `tickets/00006-TICKET.md` · `TICKET-00006` |
| TASK | Independently implementable/reviewable slice, normally one PR | `tasks/00001-TASK.md` · `TASK-00001` |
| PRD | Optional supporting specification, not a mandatory parent | `specs/00003-PRD.md` · `PRD-00003` (next available) |

Requirements TICKETs may need several TASKs and PRs. Do not implement an EPIC or TICKET directly or silently
rename a requirement into a TASK. Approve the destination, accept the requirements, then approve bounded TASKs.
Each level records use cases, commands, queries, events, validation, permissions, effects, and observable
acceptance at its own scope. Explain non-applicable concerns. A TASK should deliver a complete observable slice,
not merely one technical layer. Coordination notes belong in ignored `.runs/`, not another durable hierarchy.

ADRs remain in `adr/NNNN-description.md`, focused instructions in `agents/`, and investigation maps/decisions in
`wayfinder/`. `ROADMAP.md` records strategy. Wayfinder `WF-NNN` decisions are not requirements TICKETs or TASKs.

## Automatic parent completion

When a TASK becomes `done` or `wontfix`, complete eligible parent TICKETs and then EPICs in the same operation.
Count live and archived children. A live, non-terminal parent with at least one child closes when every child
is terminal: use `wontfix` if every child is `wontfix`, otherwise `done`. Parents without children or with an
unfinished child remain open. Preserve already-terminal and archived parents.

Child acceptance and intentional `wontfix` decisions remain with the child records. Parent completion requires
no separate assessment, independent review, QA, confirmation, or skill invocation. Record any remaining work as
an unfinished child rather than a separate parent-closeout gate. Parent status does not assert review, merge,
release, deployment or publication, and completion never archives records automatically.

Run `./bin/planning-check --write` during completion; it closes eligible parents and refreshes views.
Then run the read-only `./bin/planning-check`. Read-only validation never writes completion metadata.


## Identity and templates

EPIC, TICKET, TASK, and PRD IDs have independent five-digit sequences. TICKETs use `TICKET-NNNNN` identities
and numeric `NNNNN-TICKET.md` filenames, as approved in [TICKET-00013](tickets/00013-TICKET.md) and implemented
by TASK-00009. The former `T-NNNNN` encoding is historical provenance only, not an accepted metadata alias.
Suffixes, filenames and dependency semantics are preserved. Inspect live and archived records before allocating
IDs, including retired aliases in
[MIGRATION.md](MIGRATION.md). Preserve gaps and never reuse an archived or migrated-away identity
(PRD-00001/00002 are reserved; the next optional PRD is PRD-00003). File numbers must match record IDs.

Copy the directory's `_…_TEMPLATE.md` before authoring a record. Templates are not records and receive no ID.
Every record requires `id`, `title`, and `status`. EPICs also require `target` (use `TBD` until a version is selected).
New TICKETs require `epic: EPIC-NNNNN`; feature TASKs require `ticket: TICKET-NNNNN`. Standalone bug TASKs use
`kind: bug` and an explicit empty `ticket:` field; do not invent a parent merely to track a small repair.
TASK `kind` may be `feature` or `bug`; omitted kind means feature for existing records. An optional `prd: PRD-NNNNN` on a TICKET
links supporting material without replacing its EPIC parent. PRDs may optionally link an EPIC.

TASK metadata also includes `order` (optional positive integer, lower first) and `pr` (optional full PR URL).
Those fields do not claim review, merge, release, or deployment. Each TASK's acceptance/evidence and completion
notes record actual implementation and review state. No implicit execution or publication follows from planning.

### Publication closeout

Land closes independently accepted TASKs, eligible parents and applicable current Board/Roadmap/README/context
handoffs during delivery under [delivery pre-submit](#delivery-pre-submit-and-final-handoff). Validate exact live
own PR/repository/default/base/head/remote candidate and required proof; missing/conflicting identity holds the
affected effect. Human merge remains separate; preserve the remote head of an open PR.

Keep live delivery/cleanup results in the durable ignored receipt and actual PR, not tracked delivery markers/
tables, a persistent pending-merge queue or recurring post-merge planning chore. Preserve historical acceptance/
publication and canonical independent reports. A TASK `pr` records publication history, not live merge proof.
Planning checks and `--write` remain offline; routing does not query historical PRs or dispatch delivery.
The rest of the existing build still needs registry/dependency access; no hosted acceptance rule is weakened.
Use the following A/B contract only when the TASK explicitly adopts it. Otherwise follow the general
[delivery path](#delivery-pre-submit-and-final-handoff) and that TASK's existing requirements.

#### Prospective acceptance and closeout

**Applicability.** Explicitly adopt this contract in the TASK's decisions, and name its required hosted and
public-contract checks and any stricter proof rules. This contract implements [TICKET-00014's approved policy](tickets/00014-TICKET.md#approved-prospective-closeout-policy).
It neither changes existing TASK contracts or historical findings nor grants authority to edit, dispatch,
publish or merge. Use the provider's Review, QA and Land contracts through the
[Laravel workflow binding](agents/workflow-binding.md); the local proof and draft rules below take precedence over
provider defaults for optional CI or pending merge checks.

1. **Accept implementation A.** Match the repository, TASK, requirements revision, branch and full base/head
   OIDs to the evidence. Require the canonical local gate, independent technical acceptance, applicable QA
   satisfied (or justified overall N/A), and required hosted/public-contract acceptance proof for A. Account
   for all applicable acceptance criteria before recording `done`. Treat local, independent and hosted results
   as separate evidence. If hosted checks need a PR, Land may use the exact authorized draft for proof on A
   before closeout; without publication authority, stop and name the needed approval.
2. **Create administrative closeout B.** Land verifies the A-to-B diff. Only truthful completion/review/PR
   metadata, factual current-handoff updates and regenerated views qualify. Record A's acceptance and B's
   pending delivery checks, not a new independent verdict or successful publication. Close eligible parents,
   reconcile applicable authored current Board/Roadmap/README/context and record handoffs, and refresh views in
   the same operation. Preserve dependency edges, historical checkpoints and canonical independent reports
   and findings. Requirements, executable instructions (including policy in Markdown), code, dependencies
   and behavior changes are substantive: do not put them in B or carry over A's acceptance by assumption.
   Verify any separate mechanical reconciliation under the [binding's evidence rules](agents/workflow-binding.md#match-the-handoff-before-advancing).
   Changed OIDs alone, permitted metadata and newly available delivery CI do not require another independent
   verdict or report update. Unknown scope or uncertain integration stops for reconciliation.
3. **Verify B before ready publication or owned-resource cleanup.** Apply the existing exact live delivery
   checks and require fresh required hosted/public-contract delivery proof for B. Use testing of the exact
   published source head, or a verified PR merge candidate with the same complete Git tree as that head.
   Record the repository, run URL and event, source head and base OIDs, actual tested commit, verified tree
   equality when used, required job conclusions and warnings. A stricter explicit source-head requirement
   wins. A's run, stale or wrong-subject evidence, and skipped required jobs do not prove B. Tree equality
   alone establishes neither independent acceptance nor a mechanical-reconciliation bridge.
4. **Hold or finish.** Keep the PR draft and owned resources in place while required proof is queued,
   unavailable or fails for infrastructure reasons. Name the exact prerequisite, owner and next action;
   resume only the missing verification or authorized effect, without toggling accepted status to track CI.
   Contradictory subjects go to the evidence owner for reconciliation. Contradictory requirements (for example,
   if the literal final head must itself be independently accepted before creating that same head through a
   completion commit) go to the requirements owner for an explicit decision, not an assumed exception or
   repeated status commits. A demonstrated implementation defect invalidates applicable acceptance: preserve
   the original evidence and consumed revision allowance, and route to authorized reopening/repair, fresh
   independent Review and affected QA, not a Land implementation fix.

The sequence ends at accepted A → permitted B → verified B → ready PR and ownership-proven cleanup. Land
records the final proof in the ignored delivery evidence and actual PR body, with only sanitized evidence
shared publicly. Keep the tracked checkpoint truthful; no further "CI passed" commit is needed. Any later
commit moves the delivery candidate and needs its own applicable proof. Human review and merge stay separate;
nothing here authorizes automatic approval, merge, release, archive or deployment.

## Bound target and required retirement

Before reconciliation, immediately before publication and at final handoff, follow **Bind the publication target**
in `docs/engineering/LANDING.md` from the [resolved provider](agents/workflow-binding.md#resolve-the-target-and-capability).
Run that provider's `bin/bind-land-target` from its checkout or by absolute path, with `--root` set to the exact
selected Laravel Git checkout root and `--policy develop`. If a subject PR exists, also supply its exact own-PR
URL as `--pr` and its intended head branch as `--head`. Keep the JSON observation in ignored delivery evidence
and use the bound base throughout. The helper does not replace the exact own-PR, candidate OID and remote head
checks in [delivery pre-submit](#delivery-pre-submit-and-final-handoff). Stale `origin/HEAD` is not authority;
missing capability or default/policy/PR conflicts hold delivery for explicit resolution, not silent retargeting.

Consume the same provider's cleanup-only intake, inventory/preservation, live-consumer,
Git/Docker retirement and postcondition/resume contract (TASK-00534 plus qualified TASK-00537), alongside Laravel's
gates. Publication, document synchronization and eligible local retirement are separate required obligations;
held resources mean incomplete cleanup. Verified merged cleanup-only needs no metadata correction PR or repeated
acceptance gate. Discover orphan stacks independently of worktrees with source/path/topology/data corroboration.
After worker exit continue from the safe checkout with original model/ledger/authority; preserve active sessions.
Positively qualify Docker VM read-only sharing against all containers (including stopped), parent mounts, host
cwd/writers and stable preservation manifests. Unknown readers hold; never stop the shared VM. Preserve active,
dirty/shared resources, independent reports, credentials and durable data. Capture exact creating-container
mounts and named/image-anonymous volume creation provenance before creator removal. Inventory created versus
merely used/shared containers, networks, volumes, images and caches with size, discard authority, dependencies
and disposition. Reobserve exact identity and all consumers, including stopped containers, before each normal
exact effect; unknown/shared/durable/excluded or denied inspection holds without force/prune, shared shutdown
or suppressed cleanup errors. Resume only missing authorized effects and verify absence/preservation with
finite recovery actions.

## Status and readiness

The same status vocabulary has level-specific readiness:

| Status | Meaning |
| --- | --- |
| `needs-triage` | Scope/ownership has not been classified |
| `needs-info` | Named decisions or required evidence are missing |
| `ready-for-human` | Human judgment or an external action is next |
| `ready-for-agent` | EPIC: approved for requirement decomposition; TICKET: accepted and decision-complete for TASK decomposition; TASK: approved and executable when dependencies permit |
| `in-progress` | Child delivery or TASK implementation/revision is underway |
| `done` | The record's acceptance and required verification are complete; all children are terminal |
| `wontfix` | Explicitly closed without delivery; children must also be terminal |

Approval of an EPIC does not settle every child requirement. Approval of a ticket split does not resolve missing
package facts, policy choices, or a still-unspecified user journey. Record those as `needs-info` and name the
next decision. Do not invent implementation details to make the Board look ready.

`blocked_by` is a comma-separated list of same-level IDs: TICKETs reference TICKETs; TASKs reference TASKs.
EPICs/PRDs do not use execution blockers. External gates and Wayfinder decisions belong in the record's decision
section with links, not fictitious blocker IDs. Blocking is derived from non-terminal prerequisites; never store
`blocked` as a status. Preserve dependency edges after completion for traceability. A cancelled prerequisite
must be reviewed for whether the dependent requirement still makes sense before execution resumes.

A TASK is executable only when it is `ready-for-agent`, its TASK blockers are terminal, its parent TICKET and
EPIC have accepted scope (`ready-for-agent` or `in-progress`), and the parent TICKET's requirement blockers are
terminal. An approved standalone `kind: bug` TASK has no ancestor readiness or parent completion; its own
acceptance, TASK blockers, verification and independent review obligations still apply. Otherwise it is waiting or needs a decision. An active TASK does not become permission to bypass new
parent/dependency uncertainty. Apply [Automatic parent completion](#automatic-parent-completion) in the same operation that closes children. `done` does not imply merge, deployment, or independent review acceptance.

## Boards and source of truth

Record frontmatter owns status, hierarchy, dependencies, and TASK priority. Authored prose owns decisions and
acceptance. Generated sections are bounded by `<!-- planning:NAME -->` / `<!-- /planning:NAME -->` markers.

`tasks/BOARD.md` is the canonical execution frontier. It has an authored **"What's Next?" Contract**, **Now**
human-decision section, and **Wayfinder Review** pointer. Its `planning:next` summary in **Now** and Roadmap
`planning:execution` summary share the same priority/readiness grouping as **Active Work**, **Ready Frontier**,
**Waiting**, **Needs Info**, **Human Action**, **Needs Triage**, and **Recently Done**. They show all active TASKs,
otherwise the first ready TASK, plus human/needs-info inputs and the first waiting/triage reasons when idle.
Only TASKs are execution rows; live delivery evidence is not a tracked planning queue. Never substitute a requirement TICKET because no TASK exists.

For "What's next?" or an unqualified invocation, return the human decision under **Now** and the active TASK,
if any; otherwise return the first executable TASK under **Ready Frontier**. If neither exists, say there is no
executable TASK and point to the named planning decision. Do not start a second TASK just because its ID is lower.
Priority comes from TASK `order`; unranked tasks follow ranked tasks, with IDs breaking ties deterministically.

Live EPICs list child TICKETs and live requirement TICKETs list child TASKs in generated tables. Indexes derive
statuses from records. `ROADMAP.md` retains authored strategy and a generated **Planning Frontier** for missing
children for decomposition. This exposes decomposition without promoting planning to execution.

After editing planning records:

```sh
./bin/planning-check --write
./bin/planning-check
```

`--write` validates records/links before refreshing marked views. The read-only command fails on invalid
identities, parents, dependency cycles, impossible parent completion, broken links, or stale generated sections.
The write command derives eligible parent completion; neither command invents child acceptance, decisions or records.
Current TASK summaries are checked alongside indexes. The canonical build uses the offline
read-only check; it cannot certify authored prose or live hosting state.
Validate planning tooling through these owning commands and direct inspection, not product-suite meta-tests.

## Migrated records and historical evidence

The maintainer authorized complete conversion of non-archived planning, including completed live records.
[MIGRATION.md](MIGRATION.md) maps former destination PRDs to EPICs and executable tickets to requirements plus
historical TASKs. Original acceptance bodies, source references, counts and hosted links remain in those TASKs;
`done` is inherited historical acceptance, not fresh verification or an invented independent review.

TICKET-00003 remains the EPIC-00003-linked Common 2.0 requirement, `needs-info` until its upstream artifacts exist.
Do not create an executable TASK before accepting its requirements. TICKET-00011 preserves the concurrent develop-side
lean-gate requirement formerly named T-00006; see its [approved policy](tickets/00011-TICKET.md#approved-gate-policy)
for successor-gate decomposition with TICKET-00007.
The old `tickets/BOARD.md` is removed; only `tasks/BOARD.md` routes execution. No archive or new completion follows
from conversion. Archived records, if present during a future migration, are not moved as an implicit side effect.

## Wayfinder

Maps investigate uncertain destinations before the requirements or implementation route is clear. Each map has
an Active/Closed status, destination and done condition, linked decision summaries, a ticket table, dependencies,
one Frontier, remaining fog, and exclusions. Use `_MAP_TEMPLATE.md`. Material decisions live in linked
`WF-NNN` records; a map is their index, not a duplicate policy store. Use the decision template and keep its
status Open or Closed. Research artifacts stay with the map.

`wayfinder/README.md` indexes maps. The TASK Board may name one concrete, unblocked Wayfinder Review candidate;
link the map and its frontier decision. This advisory pointer never overrides implementation priority or the
map's decision authority. Say none if there is no suitable candidate; do not invent planning work.

A resolved map hands off to an approved EPIC, accepted requirements TICKETs, then bounded TASKs, with optional
supporting PRDs. Closing a map requires all its decisions closed, no frontier, and links to its handoff.
Lifecycle migration alone never closes a map or changes an unsettled technical decision.

## Archive operation — explicit request only

Use `./bin/archive-planning` only when explicitly asked to archive. Inspect its dry run before `--apply`.
Never move records manually or archive as a completion side effect.

| Records | Command shape | Destination |
| --- | --- | --- |
| TASKs | `./bin/archive-planning tasks TASK-00001 … [--apply]` | `tasks/archive/` |
| TICKETs | `./bin/archive-planning tickets TICKET-00006 … [--apply]` | `tickets/archive/` |
| EPICs | `./bin/archive-planning epics EPIC-00001 … [--apply]` | `epics/archive/` |
| PRDs | `./bin/archive-planning specs PRD-00001 … [--apply]` | `specs/archive/` |
| Wayfinder | `./bin/archive-planning wayfinder map-name [--apply]` | Existing Wayfinder archive directories |

Selected records must be terminal; all child/descendant records, including archived ones, must be terminal.
Optional supporting PRD relationships remain part of descendant validation. Wayfinder maps additionally require Closed
decisions, no frontier, and a linked handoff. The tool repairs links and refreshes generated views. After an
applied archive, inspect references and authored Board/Roadmap narrative, then run `./bin/planning-check`.
Records remain addressable: never renumber, flatten, or replace them with summaries.

## Branches and completion synchronization

Use `feature/<description>` branches from `develop`; preserve established branches and never commit directly
to `develop` or `main`. Keep ignored execution scratch at its [canonical owner](agents/workflow-binding.md#resolve-canonical-evidence)
in the base worktree. Dated roots and separate Land trees are historical read paths only. Never stage `.runs/`.

Before a commit or PR:

1. Record the TASK's actual acceptance, verification, review state, and PR link when known. Mark `done` only when
   its required acceptance and verification are complete; outstanding review/publication remain explicit.
2. Reconcile parent TICKET and EPIC progress against their criteria; one completed TASK does not complete a
   multi-TASK requirement. Update any affected supporting PRD without rewriting historical outcomes.
3. Preserve dependency edges, recalculate readiness, and update the Board's authored **Now** decision and
   Wayfinder pointer if their authority changed.
4. Update `ROADMAP.md` strategy and affected README/context/current record handoffs when the milestone changed;
   remove obsolete current actions while preserving historical checkpoints. Refresh generated views with
   `--write`, then run the read-only planning check. Generated consistency is not a prose audit.
5. Run the repository-owned `./bin/build` with the [applicable comparison](../docs/engineering/LOCAL_TOOLING.md#select-verification).
   Only a verified planning-only selection may skip the application gate. Use the detached execution/exit-artifact
   check for long builds. Focused checks do not replace the selected gate. For implementation A and administrative B,
   keep the whole implementation comparison and the required hosted gate at each exact head.

### Delivery pre-submit and final handoff

These target-specific steps apply to shared Land in this repository, without modifying or copying the provider
skill. Land owns authorized TASK/parent closeout, generated views and affected authored documentation together.
For explicit adopters, apply the [prospective A/B contract](#prospective-acceptance-and-closeout) alongside
these steps: required A proof precedes completion; required B proof precedes ready publication and cleanup.

1. Land closes the independently accepted TASK, eligible parents and applicable authored current Board/Roadmap/
   README/context during delivery. Preserve historical Review/QA and acceptance/publication identities. At intake,
   immediately before publication and final handoff verify exact live own PR/default/base/head/remote candidate;
   offline planning or an old observation is not live proof. Missing/conflicting identity or required delivery
   evidence holds the affected action; closed-unmerged is not delivered.
2. Before closeout commits, reconcile these same authored documents with the verified implementation and actual
   stage; point readers to current generated routing rather than repeating a transient Land/merge instruction.
   Label any retained delivery-pending note as a checkpoint in its owning record, not the next action in Board,
   Roadmap or READMEs. Refresh views with `--write`, inspect the resulting diff/parent rollup, and rerun validation.
3. Record the actual PR URL as publication history, not a persistent pending-merge queue. Apply required gate
   evidence and verified input-equivalence reuse under the owning provider's execution contract. Land marks the
   TASK `done` and refreshes planning after its acceptance requirements are met. On the general path, publish
   the subject PR ready for human review and report any pending merge-only checks. For an explicit A/B adopter,
   keep the PR draft until required B proof is verified. In either path, verify the published head and ready
   state before eligible retirement. Required hosted checks still gate merge.
4. After final metadata/view changes and publication, requery the exact own PR/default/head/remote and inspect
   affected authored handoffs. Verify the intended published head and ready state; an OPEN PR is not CI,
   independent acceptance, QA or merge approval. Record final proof in the ignored receipt/PR body under the
   existing finite closeout contract. No successful Land handoff while required verification is incomplete.
5. Complete eligible owned local Git/Docker/storage retirement with durable creation/mount receipts and fresh
   all-consumer qualification. Keep results in ignored evidence/actual PR; a held effect means incomplete cleanup.
   Human review/merge of the actual OPEN PR remains separate; preserve its remote head. No recurring post-merge
   planning work or another tracked commit merely to certify delivery/cleanup success. Uncertain evidence holds
   the affected effect; never force/prune or infer acceptance from changed delivery history.

Planning-only changes may update guidance and records under explicit human approval without fabricating an
implementation TASK for the migration itself. They still require the canonical gate before any commit or PR.

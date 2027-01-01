# Laravel workflow binding

The project planning owner maintains this binding. Start with the target checkout's [AGENTS.md](../../AGENTS.md).
This document maps shared workflows to Laravel; it does not install a skill, select a role, or grant permission
to edit, dispatch a stage, or publish. The provider owns shared skill and report contracts.

## Resolve the target and capability

For read-only routing, go to the [TASK Board](../tasks/BOARD.md) first and use the [Wayfinder index](../wayfinder/README.md)
for map status and frontiers. Follow [lightweight routing](../CONVENTIONS.md#lightweight-work-routing) and stop
at a recommendation. For execution or substantive planning, honor the operator's checkout choice and verify
its Git root, common directory, registrations, remote, branch, base and status. Read the target's
[context](../../CONTEXT.md), [planning conventions](../CONVENTIONS.md), relevant records and local instructions.
The skill's source checkout is not the target.

Resolve shared skills and their references from the supplied Fight Agent OS skill directory.
Use this repository's instructions, TASK, checkout, base, commands and publication limits.

| Need | Provider capability, when available and authorized |
| --- | --- |
| Recommend what's next | `next` if supplied; use Laravel's Board-first entry even without a skill invocation. |
| Resolve a Wayfinder decision or decompose approved scope | `wayfinder` for the map's decision; `grill` for an approved EPIC destination, `to-tickets` for an approved EPIC's requirements, `to-tasks` for accepted TICKET requirements. `fix` prepares a bounded standalone bug TASK for approval, not implementation. Follow the selected skill's inputs and local approvals. |
| Coordinate approved implementation or confirmed repair | Use `build TASK-NNNNN` for the selected TASK within the delegated authority. |
| Implement alone, or carry out an assigned Engineer stage | `work` with the exact TASK; deliver a committed candidate and gate/resource handoff, not independent acceptance. |
| Independently assess the committed candidate | `review` with the exact TASK; publish the canonical technical report. |
| Independently exercise applicable behavior | The `qa` agent with the exact TASK after technical acceptance runs the checks and collects evidence for the canonical QA report. Executable instructions can need QA without a UI. |
| Deliver accepted work | `land` with the exact TASK and delivery authority; [bind the live target](../CONVENTIONS.md#bound-target-and-required-retirement) through the supplied provider's Land guidance and follow [local delivery pre-submit](../CONVENTIONS.md#delivery-pre-submit-and-final-handoff). Human merge is separate. |

Use [implementation routing](../CONVENTIONS.md#implementation-routing) for the next action supported by the
actual evidence, not the default recommendation alone. The local lifecycle is EPIC → TICKET → TASK:
`EPIC-NNNNN`, `TICKET-NNNNN` and `TASK-NNNNN` live in `planning/epics/NNNNN-EPIC.md`,
`planning/tickets/NNNNN-TICKET.md` and `planning/tasks/NNNNN-TASK.md`. Preserve numeric IDs and dependency edges;
TICKETs are requirements, not execution subjects. [Standalone bugs](issue-tracker.md) retain `kind: bug` and an
empty `ticket:`. Pass the TASK, requirements, permissions, base, exact revision and relevant resources to each role.

## Use Laravel's commands and proof

- Use Laravel and Eloquent, Pint, `App\` in `app/`, and native framework providers, routing, HTTP, console,
  persistence and other entrypoints. Keep the approved MySQL direction; consult the selected requirement for
  any scoped persistence decision. Consume Fight Common and Fight AccessControl through published Composer
  contracts. Their Domain/Application code remains upstream; do not add a Fight Laravel package or adapter.
- `./bin/build` is the canonical local and [hosted gate](../../.github/workflows/build.yml). Use the
  [comparison selection](../../docs/engineering/LOCAL_TOOLING.md#select-verification) and the detached
  pre-submit check in [AGENTS.md](../../AGENTS.md#delivery). Report planning-only selection and fresh
  application checks separately. Use `./bin/phpunit`, `./bin/composer`, `./bin/artisan` and `./bin/exec` in the
  selected runtime. The bound project tool owns the lifecycle; follow the
  [Agent OS runbook](https://github.com/johnnickell/fight-agent-os/blob/422c0f0a9455dfef87f8a4b7172deddb4bfa8edd/docs/engineering/PROJECT_ENVIRONMENTS.md)
  for exact selection, pause and retirement. Keep tool caches in `var/cache/`. Use offline `./bin/planning-check --write` and `./bin/planning-check` for authorized planning
  changes. Do not import the provider's application commands, services, build passes or CI defaults.
- Preserve the current exact 100% statement gate over all owned `app/` source and the separate
  [Unit-only line policy and enforcement gap](domain.md#test-quality-and-suite-balance). The
  [approved successor-gate policy](../tickets/archive/00011-TICKET.md#approved-gate-policy) is planned, not implemented.
- Preserve required hosted and public-contract proof for the applicable target and TASK; report the tested
  revision separately from local verification and independent verdicts. Use the TASK's explicit proof rules,
  not an optional-hosted default. For explicit adopters, use
  [prospective acceptance and closeout](../CONVENTIONS.md#prospective-acceptance-and-closeout) for the separate
  A and B proof requirements and draft/cleanup holds. Existing TASK contracts remain unchanged.

## Resolve canonical evidence

From the selected checkout use read-only Git inspection:

```sh
git rev-parse --show-toplevel
git rev-parse --path-format=absolute --git-common-dir
git worktree list --porcelain
git remote get-url origin
```

Match the intended repository and common directory to Git's primary worktree registration (first listed; not a
bare repository for this binding). Confirm that checkout's Git root and common directory independently and
match the selected checkout to its own registration. The **canonical base** is that primary checkout, not the
selected feature worktree, a branch name, or the checkout supplying a skill. The **base commit** of a report is
its assessed Git baseline, not necessarily the primary checkout's current HEAD. Build, Work and Sync use the
[declared layout](../../docs/engineering/LOCAL_TOOLING.md#worktree-layout-support) only for fresh allocations.
Resume the exact registered path and match evidence by project, TASK and revision. Land uses that path
and its locator for teardown. The canonical evidence below does not move with source or runtime.

Use only these canonical locations, under that base:

| Evidence | Owner and provider contract |
| --- | --- |
| `.runs/reviews/<TASK-ID>/review.md` | Independent Review, `docs/engineering/REVIEW.md` (Review v3). |
| `.runs/qa/<TASK-ID>/qa.md` | Independent QA, `docs/engineering/QA.md` and `QA_REPORT_TEMPLATE.md` (QA v1). Per-run reports/artifacts are under the TASK's `runs/<run-id>/`. |
| `.runs/build/<TASK-ID>/` | Historical Build and Sync context when available. |
| `.runs/tasks/<TASK-ID>/runs/<run>/` | Work, Sync integration and Land handoffs, task logs, probes, manifests and delivery/cleanup receipts. |
| `.runs/handoffs/<scope>/` | Genuine cross-task or package handoffs and their necessary attachments. |
| `.runs/notes/<scope>/` | Working notes that do not belong to a TASK run. |

Keep this evidence outside both disposable source and runtime. Never stage `.runs/`. No new loose logs,
dated roots, direct TASK folders or separate Land tree. Runtime state and logs do not replace canonical records. Keep build logs in the assigned TASK run directory. Apply the owning path rules separately:

- **Review:** Do not follow symlinks in the canonical report path. Reject a symlink in any directory component
  below the verified base or at `review.md` itself, even if it points inside the base.
- **QA:** Follow `QA.md`, including rejecting symlinked output paths that escape the owned ignored directory.
- **Work and Land:** Preserve the original handoffs and exact revision. Record new results in the TASK run.
  Check the live PR and remote branch before repeating any publication action. Resume interrupted retirement
  with the original installation and locator. Retain older receipts as references.

Check the registered checkout, exact revision, active writers and matching evidence before resuming.
Use fresh agents or direct handoffs for independent Standards and Spec reviews, then independent QA.
A failed launch supplies no verdict. Start the missing assessment directly without a dispatcher or session receipt.

Independent Review and QA own their canonical reports. Preserve earlier results and publish updates atomically.
Work, Build and Land cannot supply or change independent verdicts.

## Match the handoff before advancing

Match the canonical report and its referenced evidence to this repository, TASK and requirements revision,
branch, full assessed base/head OIDs and working-tree state. For a dirty subject, verify the recorded file
versions and any referenced ignored evidence. Read the independence declaration, findings, limitations and
verdict, and confirm QA actually references the applicable technical review. A matching ID, clean status, old
PASS, green build or worker exit is not acceptance. A missing report is normal at first Work intake;
it cannot satisfy a later role's evidence prerequisite.

When the candidate changes, follow the provider's `docs/engineering/LANDING.md` advancing-base, reconciliation
and closeout contracts with local proof requirements. Record any applicable bridge separately: exact old/new
base and head, intervening and effective changes, preserved intent and checks, and which original evidence still
applies. A different OID alone does not require new acceptance, and tree equality alone does not establish a
bridge. Unproved applicability holds progress for the evidence owner; new behavior or a confirmed defect
requires authorized Work and applicable reassessment. Leave the original reports and findings intact.

Committed, verified Work hands off to a fresh independent Review. Applicable technical acceptance with QA
outstanding goes to independent QA. Applicable Review acceptance and QA PASS (or justified overall N/A) go to
Land only within delivery authority and subject to the TASK's proof requirements. Confirmed defects use the
canonical findings; missing evidence or QA INCOMPLETE names the exact prerequisite and owner before resuming. Apply [Laravel's QA ownership rule](../CONVENTIONS.md#qa-ownership-and-unavailable-evidence):
shared human-preview procedures are optional and cannot supply missing QA evidence. Keep QA with the agent
once an access or environment owner resolves a prerequisite.
Land checks exact live identity, proof and cleanup under local rules and records results in ignored delivery
evidence and the actual PR. It does not infer publication or acceptance from offline views.

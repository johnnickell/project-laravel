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

Resolve each skill and its relative references from the actual harness-supplied metadata, trusted stage binding,
or an exact resource supplied by the operator. Resource names below identify what to resolve, not where it's
installed. An explicit-only skill can be absent from the advertised model list. If availability, a needed
reference, trusted role or checkout identity cannot be established, name the missing capability or fact, affected
action and owner (operator, harness or evidence owner), and stop that action. Do not guess paths, scan private
runs, copy skills, install tools, switch executors or silently substitute Work for Build.

| Need | Provider capability, when available and authorized |
| --- | --- |
| Recommend what's next | `next` if supplied; use Laravel's Board-first entry even without a skill invocation. |
| Resolve a Wayfinder decision or decompose approved scope | `wayfinder` for the map's decision; `grill` for an approved EPIC destination, `to-tickets` for an approved EPIC's requirements, `to-tasks` for accepted TICKET requirements. `fix` prepares a bounded standalone bug TASK for approval, not implementation. Follow the selected skill's inputs and local approvals. |
| Coordinate approved implementation or confirmed repair | `/skill:build TASK-NNNNN` with an actual TASK ID, when the operator selects it and the supported stage engine can bind fresh roles. The coordinator owns stage continuation and the original ledger, subject lock, model pins and shared revision allowance; resume those rather than starting a nested Build or resetting usage. |
| Implement alone, or carry out an assigned Engineer stage | `work` with the exact TASK; deliver a committed candidate and gate/resource handoff, not independent acceptance. |
| Independently assess the committed candidate | `review` with the exact TASK; publish the canonical technical report. |
| Independently exercise applicable behavior | The `qa` agent with the exact TASK after technical acceptance runs the checks and collects evidence for the canonical QA report. Executable instructions can need QA without a UI. |
| Deliver accepted work | `land` with the exact TASK and delivery authority; [bind the live target](../CONVENTIONS.md#bound-target-and-required-retirement) through the supplied provider's Land guidance and follow [local delivery pre-submit](../CONVENTIONS.md#delivery-pre-submit-and-final-handoff). Human merge is separate. |

Use [implementation routing](../CONVENTIONS.md#implementation-routing) for the next action supported by the
actual evidence, not the default recommendation alone. The local lifecycle is EPIC → TICKET → TASK:
`EPIC-NNNNN`, `TICKET-NNNNN` and `TASK-NNNNN` live in `planning/epics/NNNNN-EPIC.md`,
`planning/tickets/NNNNN-TICKET.md` and `planning/tasks/NNNNN-TASK.md`. Preserve numeric IDs and dependency edges;
TICKETs are requirements, not execution subjects. [Standalone bugs](issue-tracker.md) retain `kind: bug` and an
empty `ticket:`. Do not use retired aliases or a provider's Board. Delegated runs pass the resolved target and
provider resources, TASK/requirements revision, selected checkout, canonical base and exact candidate in the
private project context under the provider's `docs/engineering/PROJECT_CONTEXT.md`; a context file is not a role binding.

## Use Laravel's commands and proof

- Use Laravel and Eloquent, Pint, `App\` in `app/`, and native framework providers, routing, HTTP, console,
  persistence and other entrypoints. Keep the approved MySQL direction; consult the selected requirement for
  any scoped persistence decision. Consume Fight Common and Fight AccessControl through published Composer
  contracts. Their Domain/Application code remains upstream; do not add a Fight Laravel package or adapter.
- `./bin/build` is the canonical local and [hosted gate](../../.github/workflows/build.yml). Use normal cache
  behavior, the [applicable comparison](../../docs/engineering/LOCAL_TOOLING.md#select-verification) and the
  detached pre-submit check in [AGENTS.md](../../AGENTS.md#pre-submit-gate). Report planning-only selection,
  fresh application checks and reused application evidence separately. Use `./bin/phpunit`,
  `./bin/composer`, `./bin/artisan` and `./bin/exec` for focused work. Follow [local tooling](../../docs/engineering/LOCAL_TOOLING.md)
  for `./bin/up`, `./bin/down`, exact registered worktree selection and `./bin/runtime finish`. Keep tool caches
  in `var/cache/`. Use offline `./bin/planning-check --write` and `./bin/planning-check` for authorized planning
  changes. Do not import the provider's application commands, services, build passes or CI defaults.
- Preserve the current exact 100% statement gate over all owned `app/` source and the separate
  [Unit-only line policy and enforcement gap](domain.md#test-quality-and-suite-balance). The
  [approved successor-gate policy](../tickets/00011-TICKET.md#approved-gate-policy) is planned, not implemented.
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
Resume the exact registered path and recover the run by project, TASK, run ID and revision. Land uses that path
and its locator for teardown. The canonical evidence below does not move with source or runtime.

Use only these canonical locations, under that base:

| Evidence | Owner and provider contract |
| --- | --- |
| `.runs/reviews/<TASK-ID>/review.md` | Independent Review, `docs/engineering/REVIEW.md` (Review v3). |
| `.runs/qa/<TASK-ID>/qa.md` | Independent QA, `docs/engineering/QA.md` and `QA_REPORT_TEMPLATE.md` (QA v1). Per-run reports/artifacts are under the TASK's `runs/<run-id>/`. |
| `.runs/build/<TASK-ID>/active/` | Build/Sync's exclusive TASK lock; only the owning coordinator releases it. |
| `.runs/build/<TASK-ID>/<run>/` | Build/Sync's private ledger, context and stage attempts; not independent verdicts. |
| `.runs/tasks/<TASK-ID>/runs/<run>/` | Work, Sync integration and Land handoffs, task logs, probes, manifests and delivery/cleanup receipts. |
| `.runs/handoffs/<scope>/` | Genuine cross-task or package handoffs and their necessary attachments. |
| `.runs/notes/<scope>/` | Working notes that do not belong to a TASK run. |

Keep this evidence outside both disposable source and runtime. Never stage `.runs/`. No new loose logs,
dated roots, direct TASK folders or separate Land tree. The local gate and Compose state retain their
[own paths and readers](../../docs/engineering/LOCAL_TOOLING.md#two-caches-with-different-lifetimes); they do not
replace canonical records. Apply the owning path rules separately:

- **Review:** Do not follow symlinks in the canonical report path. Reject a symlink in any directory component
  below the verified base or at `review.md` itself, even if it points inside the base.
- **QA:** Follow `QA.md`, including rejecting symlinked output paths that escape the owned ignored directory.
- **Build/Sync:** Use the same `<run>` for the ledger and TASK evidence. Use the run bound by the trusted stage
  and give each attempt its own entry or file. Keep paths to the Work, Land and independent handoffs in the
  ledger. Verify current lock ownership when continuing; reading a run does not claim it or release its lock.
- **Work:** Use the assigned TASK run. Standalone Work allocates a unique run for new work and reuses that exact
  run when continuing. Preserve the earlier attempts and record the candidate and gate evidence.
- **Land:** Write TASK delivery and cleanup receipts in the same run as the assigned Work/Build/Sync handoff.
  For a new standalone Land with no owning run, allocate a unique TASK run before writing. For a retry,
  follow the exact original receipt and revision, including after source removal; keep an older linked receipt
  readable in place. For a new write on a legacy continuation, record the historical link in the verified
  TASK run rather than appending to a legacy tree or replacing the old receipt. If the original run cannot be
  verified, hold for the evidence owner; do not choose the newest directory or invent a new run.

A fresh session starts from canonical Git metadata and the exact project, TASK, run and candidate. Follow the
bound ledger or recorded handoff links, even if the source checkout no longer exists. Older receipt paths are
read-only references and do not authorize cleanup. For Sync a legacy integration handoff is usable only if the
provider verifies the settled Engineer attempt and exact integrated candidate for that run. Do not backfill a
legacy path to get a new attempt admitted. An ambiguous, unwritable, aliased or unsafe base/path means an
incomplete handoff to the repository/evidence owner, not a duplicate copy in the worktree or a chat verdict.

### Adopt a compatible provider

Laravel has no tracked `.pi/skills` overrides. The shared Harness binds the SDK evidence directory and exact
Sync handoff; these Laravel instructions govern local writers, including standalone and manual handoffs. For a
new or updated local override, use the table above and keep the shared role, authority and recovery checks.
Do not copy the shared skills into Laravel or redirect their output with symlinks.

Use a reviewed Fight Agent OS revision containing [PR #495](https://github.com/johnnickell/fight-agent-os/pull/495)
and the historical [pilot #498](https://github.com/johnnickell/fight-agent-os/pull/498), or a compatible successor.
An operator at a safe boundary should follow the provider's
[install instructions](https://github.com/johnnickell/fight-agent-os/blob/17e6b612ce470c971008e2735c296de30e3c5570/harness/pi/README.md#install)
and [adoption checks](https://github.com/johnnickell/fight-agent-os/blob/17e6b612ce470c971008e2735c296de30e3c5570/harness/pi/WORKFLOW.md#safe-boundary-adoption).
For the provider's personal installation, run `./bin/install-harness` and `./bin/install-harness --check`
from the reviewed Agent OS root. Select the matching shared skills as described in the provider guide; never
load two engines. Then start a fresh client and verify the installed pair with a disposable run. Continue
active older runs with their original compatible
copy or hold the affected stage if it is unavailable. Do not migrate registrations, restart workers, or change
shared configuration to clear a hold. A provider source revision or this document alone does not verify rollout.

Review and QA each coordinate one canonical writer for that TASK, preserve history, publish by same-directory
temporary file and atomic rename, and verify read-back under their provider contracts. QA preserves the prior
report in run history and publishes INCOMPLETE at rerun start, before replacing it with the completed report.
Keep existing numbered Review history; a canonical Review v2 remains usable if valid for the subject under the
shared compatibility rules. Do not convert history or choose old files over a newer failed or incomplete report.
Engineers, coordinators and Land consume reports; they do not write, repair or relabel independent verdicts.

## Match the handoff before advancing

Match the canonical report and its referenced evidence to this repository, TASK and requirements revision,
branch, full assessed base/head OIDs and working-tree state. For a dirty subject, verify the recorded file
versions and any referenced ignored evidence. Read the independence declaration, findings, limitations and
verdict, and confirm QA actually references the applicable technical review. A matching ID, clean status, old
PASS, green build or completed SDK run is not acceptance. A missing report is normal at first Work intake;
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

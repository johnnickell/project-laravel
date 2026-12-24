# AGENTS.md

## Work routing

For “What's next?”, `next`, or an unqualified `/ask-matt`, go straight to the [Board](planning/tasks/BOARD.md)
before general project orientation. Read its current human decision and active work; otherwise select the first
executable ready TASK in Board order. Use the [Wayfinder index](planning/wayfinder/README.md) for map status and current frontier pointers.
Follow [lightweight work routing](planning/CONVENTIONS.md#lightweight-work-routing) for validation,
bounded evidence reads and planning handoffs. Historical publication checkpoints do not create current merge
actions or recurring post-merge planning work. Recommend and stop; load execution guidance when work is invoked.
This routing path does not require reading README, architecture, full project context, task history or receiving skills.

For new implementation and confirmed implementation/QA defects, recommend `/skill:build TASK-NNNNN` by default
with the actual TASK ID. Use `/skill:work TASK-NNNNN` only for explicit implementation-alone requests.
Follow [implementation routing](planning/CONVENTIONS.md#implementation-routing) for evidence-specific routes.
Use the [Laravel workflow binding](planning/agents/workflow-binding.md) to resolve provider capabilities,
local substitutions and canonical evidence. Recommending a workflow does not invoke it.

## Project guidance

The QA agent owns independent checks and evidence, including manual browser and terminal steps. For TASK
wording, unavailable prerequisites and voluntary previews, follow [QA ownership](planning/CONVENTIONS.md#qa-ownership-and-unavailable-evidence).

Keep verification proportional to the changed behavior. Each added check must cover a concrete risk that
existing checks do not already cover. Do not duplicate dependency installation, validation, test suites or
release lanes for unchanged inputs. Reuse qualifying build evidence; run dependency preparation only on a
cache miss. Validate tooling with its owning commands, without adding tests of wrappers, checks or release
machinery. Investigate flaky failures; do not hide them with retries or accept a warm rerun as proof that a
clean build works. Expand release certification only for an explicitly approved compatibility requirement.

For execution or substantive planning changes, load the applicable guidance below. The read-only routing
path above takes precedence over broad orientation reads; it does not waive engineering or delivery rules.

For Docker preparation/teardown, isolated worktrees, guarded source removal and build-cache evidence, follow
[local tooling](docs/engineering/LOCAL_TOOLING.md). Use normal `./bin/build` for fresh planning and qualified
application reuse; use `--force` for deliberate fresh application execution.

For local HTTPS changes, follow the [supplier boundary](docs/engineering/LOCAL_TOOLING.md#automatic-local-domain-registration).
Keep registry interpretation in Fight and checkout/runtime safeguards here. Use disposable fixtures to qualify
changes; follow [TASK-00042](https://github.com/johnnickell/project-laravel/blob/1f0534e7b0f3effc770ea5e0f97b7cd9c51dd2ca/planning/tasks/00042-TASK.md) for the pending v3 adoption and its prerequisites.

Read `CONTEXT.md`, `planning/CONVENTIONS.md`, and `planning/agents/` before changing behavior. Land owns
[publication closeout](planning/CONVENTIONS.md#publication-closeout): accepted TASK/current-doc closure, exact live
own-PR/default/head/remote validation and eligible owned local Git/Docker/storage retirement. Human merge and
open-PR remote-head preservation remain separate; no tracked queue or recurring post-merge bookkeeping. Work in independently
verifiable vertical slices. Use the repository-owned `./bin/build`, `./bin/phpunit`, `./bin/up`, `./bin/down`,
`./bin/composer`, `./bin/artisan`, and `./bin/exec` commands; `./bin/build` is the single noninteractive local and hosted gate.

Fight Common and Fight AccessControl are consumed only as Composer packages. Do not copy their Domain or Application source, and do not add a Fight Laravel package or framework adapter. Laravel owns its providers, container, routing, middleware, handlers, HTTP, security, persistence, queues, realtime, presentation, and operational composition.

For maintained PHP changes and reviews, use the [PHP checks and boundary guide](docs/engineering/PHP_CHECKS.md).

Use `var/cache/` for Laravel and developer-tool cache artifacts. `.runs/` is ignored scratch space and must not be staged. Create feature branches from `develop`; do not commit directly to `develop`.

## Run and Worktree Isolation

Use the [worktree layout rules](docs/engineering/LOCAL_TOOLING.md#worktree-layout-support) for fresh sibling
allocations and exact registered checkout reuse. Never move a bound worktree. Keep workflow coordination,
locks and independent reports in [canonical `.runs/`](planning/agents/workflow-binding.md#resolve-canonical-evidence),
outside disposable source and runtime. TASK scratch and Land receipts belong to the exact TASK run, not a
new dated root, direct TASK folder or separate Land tree. All `.runs/` paths are ignored and must never be staged.

## Branch Conventions

Create feature branches from `develop` as `feature/<description>`. Never commit directly to `develop` or `main`.

## Pre-Submit Gate

Use the verified [Agent OS tooling installation](docs/engineering/LOCAL_TOOLING.md#shared-php-rollout-boundary)
for offline planning and archive checks. For CI, maintainers select the [immutable supplier kit](docs/engineering/LOCAL_TOOLING.md#hosted-tooling-setup)
outside this checkout. Do not bypass setup, use another pair to resume a pending operation, or count local
Linux setup as hosted TASK proof.

Before committing or creating a PR, run `./bin/build` with the [applicable comparison](docs/engineering/LOCAL_TOOLING.md#select-verification).
Planning-only verification is sufficient only when the shared selector confirms it. Use `--full` to select the
application gate explicitly and `--force` to run it fresh. Preserve the full implementation comparison and
required hosted proof at both A and B for prospective deliveries.

For a long non-interactive build, run `screen -dmS <task>-build /bin/zsh -lc './bin/build > /private/tmp/<task>-build.log 2>&1; print -r -- $? > /private/tmp/<task>-build.exit'`, then inspect the log and require an exit file containing `0`; never treat foreground timeout output as a build result.

## Planning

See `planning/CONVENTIONS.md` for the canonical EPIC → TICKET → TASK lifecycle, TASK Board execution frontier,
Wayfinder maps, optional supporting PRDs, complete-migration provenance, templates, and explicit-only archive operations. Never
archive planning records as a completion side effect; run `./bin/archive-planning` only on an explicit request,
review its dry run, and then apply it.

### Pre-PR Sync Checklist

For final delivery of a feature or bug fix, Land owns the accepted-record closeout below. Work records its own
implementation and gate handoff and does not mark the TASK `done`. For explicit adopters, apply
[prospective acceptance and closeout](planning/CONVENTIONS.md#prospective-acceptance-and-closeout) to
implementation acceptance, draft publication, final delivery proof and cleanup.

1. Record verified TASK acceptance, evidence, and actual review state; mark `done` only when its criteria are met
2. Apply automatic parent completion and reconcile parent progress in the same operation
3. Recalculate the Board's "What's Next?" contract and authored human-decision/Wayfinder pointers
4. Update affected supporting PRDs, `planning/ROADMAP.md`, README/context and current record handoffs when progress changed
5. Preserve dependency edges and derive which blockers remain unfinished
6. Refresh generated views with `./bin/planning-check --write`
7. Run `./bin/planning-check`; retain the canonical build requirement above
8. For Land/publication follow [delivery pre-submit](planning/CONVENTIONS.md#delivery-pre-submit-and-final-handoff):
   exact live own-PR/default/head/remote checks at intake, before publication and final handoff;
   reconcile affected authored handoffs as well as generated sections

When completing a TASK, apply [Automatic parent completion](planning/CONVENTIONS.md#automatic-parent-completion)
in the same operation; do not leave a separate parent assessment or closeout action for the user.

## Certification retirement

Test owned application behavior and meaningful package integrations. Do not create or restore framework-support
certification files, receipt readers/generators, dependency certification matrices, or tests of those mechanisms.
Validate build, configuration and planning tools directly with their owning commands, outside product suites.
Historical certification notes remain history, not current gates.

## Clear communication

Lead human-facing replies, plans, reports, handoffs, PR descriptions and documentation with the result or
needed action. Use familiar words, short sentences and enough context to explain why. Explain necessary
technical terms; remove repetition and detail that does not help the reader. Preserve facts, uncertainty,
decisions, requirement strength, domain names, code and quoted evidence. Make factual corrections explicit.
Check clarity before sending; no separate rewriting pipeline or rigid word limit is required. Agent-facing
instructions still need precise conditions and boundaries.

Follow the local [testing guidance](planning/agents/domain.md#test-quality-and-suite-balance) for coverage, useful tests and suite balance.

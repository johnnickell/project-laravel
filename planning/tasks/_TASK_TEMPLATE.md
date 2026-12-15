---
id: TASK-NNNNN
ticket: TICKET-NNNNN
kind: feature
title: Brief independently reviewable outcome
status: needs-triage
order:
blocked_by:
pr:
---

# Brief independently reviewable outcome

## Outcome

State the bounded observable slice and the parent acceptance criteria it satisfies. For an approved standalone
bug, use kind: bug with an empty ticket field and state the repair outcome instead. A TASK normally owns one PR.

## Scope

- In scope:
- Out of scope:

## Use cases and contracts

| Use case | Commands | Queries | Events | Expected effects |
| --- | --- | --- | --- | --- |
| Describe the interaction | Contract or justified N/A | Contract or justified N/A | Contract or justified N/A | Observable changes |

## Validation and permissions

State the trusted actor/target, validation, authorization, rejection, and failure contracts. Explain N/A concerns.

## Acceptance criteria

- [ ] Independently verifiable outcome tied to the parent requirement.

## Verification and evidence

Name Work's focused checks and the canonical `./bin/build` gate. For bugs, reproduce the failure with a regression
before repair where possible; record why not when impossible. Test actual behavior; inspect tooling and guidance
through their owning commands without adding product-suite meta-tests.

For the independent QA agent, name the required fixture and prerequisites, interface, action, expected result,
rejection cases and sanitized evidence to retain. Follow [QA ownership](../CONVENTIONS.md#qa-ownership-and-unavailable-evidence)
for manual steps, unavailable prerequisites and optional previews. State genuine access or product decisions
separately; do not assign testing or evidence collection to an operator.

## Decisions and coordination

Record settled decisions and prerequisite TASK IDs. Missing decisions keep this TASK out of execution readiness.
For new TASKs, replace this prompt with the explicit decision: “This TASK adopts the
[prospective acceptance and closeout contract](../CONVENTIONS.md#prospective-acceptance-and-closeout).” Name the
required hosted/public-contract proof for implementation A and closeout B and any stricter source-head rules.
If an approved TASK-specific decision uses different rules, state them and link that decision instead.
Ignored `.runs/` notes may coordinate work but do not replace durable acceptance or expand scope.
For new implementation or confirmed implementation/QA defects, recommend `/skill:build TASK-NNNNN` by default;
use `/skill:work TASK-NNNNN` only for an explicit implementation-alone request. Replace the placeholder with
this record's ID and follow [routing boundaries](../CONVENTIONS.md#implementation-routing).

## Completion notes

Record actual evidence, independent review state, and the PR if known. `done` is not merge, release, or deployment.
Reconcile parent progress and affected current Board/Roadmap/README handoffs, then refresh generated views.
Land validates the exact live own PR/default/head/remote and retires eligible owned local resources during
delivery. Keep results in ignored evidence and the actual PR, not a persistent pending-merge queue or recurring
post-merge planning chore. Human merge stays separate; preserve historical acceptance/publication checkpoints.

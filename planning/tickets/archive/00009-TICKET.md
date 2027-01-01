---
id: TICKET-00009
epic: EPIC-00001
title: Persist Authoritative AccessControl State and Required Effects
status: done
blocked_by: TICKET-00006, TICKET-00008
---

# Persist Authoritative AccessControl State and Required Effects

## Problem and outcome

Authorization and package use cases need authoritative persisted state and explicit transaction guarantees,
not only in-memory principals or a demonstration that a service resolves. Provide bounded Laravel/Eloquent
integration for the foundation journey selected with TICKET-00008 and TICKET-00010.

## Scope

- In scope: PostgreSQL service/driver readiness and disposable integration data; necessary Eloquent records,
  migrations, mappings and public repository implementations; authoritative User, Role, Permission and session
  state for admin session list/revoke; one owning transaction, required audit and post-commit fact publication;
  applicable uniqueness and concurrency checks.
- Out of scope: MySQL compatibility, Doctrine, exhaustive aggregate persistence, framework objects in Domain,
  retired UnitOfWork scaffolding, mail or realtime work not needed by this proof, or exactly-once external claims.
  The durable invitation/reset integration belongs to TICKET-00015, reusing these transactional guarantees.

## Use cases and contracts

| Use case | Commands | Queries | Events | Expected effects |
| --- | --- | --- | --- | --- |
| Read current permission/identity/target authority | N/A for a pure read | Supported package contracts selected under TICKET-00006/TICKET-00008 | N/A: reads do not create business facts | Current persisted authority controls the result |
| Execute the selected authorized mutation | Actual selected package command | Only required authoritative lookups | Preserve the package-owned facts | State, required audit, and required delivery intent commit atomically |
| Reject invalid, conflicting, or failed changes | Same real command failure paths | Required lookups only | No success event for rolled-back state | No partial committed business state or pre-commit external publication |
| Publish a successful revocation fact | Released handler owns the revocation | N/A: no mail or external delivery is needed for this proof | Existing committed revocation fact | No success publication for rolled-back state; post-commit failure does not imply rollback |

## Validation and permissions

Persist and reconstruct package aggregates through public contracts. Eloquent records do not become Domain
entities. Preserve package validation and intrinsic invariants; map database conflicts through approved safe
application contracts instead of leaking SQL or bypassing policy.

Supply current state for TICKET-00008's request admission; do not add a request-wide catalog guard or application
permission recheck before commit. Preserve the released handler's target, predecessor, revision and conflict rules.
Record the trimmed administrative reason only in restricted audit, with trusted attribution. Never add secret
material to public Views, diagnostics or fixtures to simplify evidence.

## Acceptance and evidence

- [x] The exact records/mappings and repository capabilities needed by the approved journey are specified and
      exercised against disposable PostgreSQL, without copying Domain/Application source or inventing unused adapters.
      Prove local driver/service readiness and keep the test database separate from persisted development data.
- [x] The selected public transaction capability and repositories participate on one connection; commit,
      rollback, nesting behavior, relevant uniqueness, stale-write, and concurrency outcomes are explicit.
- [x] Real persistence tests prove current, revoked, and invalid authority outcomes required by TICKET-00008.
      Tests do not infer authoritative behavior from a cached token claim or an in-memory stub alone.
- [x] Revocation and its required audit commit atomically; an audit failure rolls both back. Verify no success
      publication before commit and preserve truthful outcomes after a publication error. No delivery intent is
      required for this revocation proof; invitation/reset recovery is separately qualified under TICKET-00015.
- [x] If a selected read or mutation has no event/external effect, record that explicitly; do not invent an
      outbox or event solely to satisfy an architectural diagram or coverage percentage.
- [x] Child TASK evidence includes meaningful unit/integration tests, exact owned-production coverage, and
      the canonical application gate, not a reinstated package certification lane.

## Decisions and dependencies

Depends on [TICKET-00006](00006-TICKET.md) and [TICKET-00008](00008-TICKET.md). Coordinate
[WF-004](../../wayfinder/tickets/archive/WF-004-persistence-and-transaction-model.md) and
[WF-006](../../wayfinder/tickets/archive/WF-006-queues-scheduling-and-mail.md). Put PostgreSQL setup in a separate child
TASK if needed, not a duplicate requirement owner or a prerequisite on a general build rewrite.

The [v0.11.1 repository contract](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/src/Domain/AccessControl/RefreshSession/RefreshSessionRepository.php)
requires an exact session lookup, owner-and-usability-scoped pages and an atomic replacement of the expected
predecessor by its next revision. The principal resolver also needs User ID/state/authentication version and Role
assignments, session ownership/version/usability, exact Roles, and their exact Permission records. Define the
concrete mappings against those released records and the [WF-004 writer map](../../wayfinder/research/WF-004-authority-records-and-writers.md).
Count and page the same owner/usable dataset using the same clock instant and deterministic ordering.

The handler owns the transaction. Match the session's actual owner to the admitted target there, retain the
predecessor/revision check on replacement and always supply the same-connection `AuditEvidenceRepository` for
admin revoke, even though the package constructor allows none. Do not wrap the handler in another transaction.
Prove rollback on audit failure, conflict on competing replacement and publication only after commit. The package
failure event carries the command payload: do not serialize it to logs, queues or external notifications. A
post-commit notification failure cannot undo revocation and must not lead to blind retry.

### Approved PostgreSQL mapping for the first proof

Use one Laravel `pgsql` connection with package UUIDs as native `uuid`, native booleans and `timestamptz(6)` for
instants, and bounded integer counters matching the package. Keep the migrations and Eloquent records in Laravel.
Hydrate complete package objects explicitly, using public factories or thin adapter subclasses of the package's
protected constructors where needed; do not use reflection, synthesize missing revisions or copy Symfony objects.

| Records | Mapping and constraints |
| --- | --- |
| Users and assigned Roles | UUID key, canonical unique email, lifecycle, password hash, timestamps, authentication version and all authority/assignment/email revisions; persist nullable pending email state. Store unique User–Role edges with foreign keys and a reverse Role index. This slice does not expose pending-email writers. |
| Roles and Permissions | UUID keys, exact unique canonical names, managed flags, timestamps, Permission tier, full Role revision token, and unique Role–Permission edges with foreign keys. Seed only the managed definitions and grants required by the proof through an explicit trusted setup path; no admin catalog API here. |
| Refresh sessions | UUID key, User foreign key, created/activity/rotation/idle/absolute instants, authentication version, remembered/revoked flags and revision. Store one-way current and historical digests in one globally unique lookup table, with a per-session history ordinal and at most one current digest. Hydrate the ordered history. No raw refresh credentials. |
| Restricted audit | UUID key and the complete canonical `AuditEvidence` record in `jsonb`, preserving typed actor/subject, exact timestamp, facts and correlation. The package port only appends in this slice; no public audit read, extraction index or duplicate outbox. |

List with a shared owner/usable predicate and one statement snapshot for records and totals, ordered by
`created_at ASC, id ASC`, including empty and out-of-range pages. Index sessions for the owner/order lookup.
Revoke by conditional update of the exact session ID, owner and expected revision; success advances revision once
and changes only revocation state. All future writers must respect predecessor semantics. No general catalog lock,
extra permission check or mail/realtime work for this proof.

[TASK-00015](../../tasks/archive/00015-TASK.md) owns PostgreSQL setup and disposable test database qualification.
[TASK-00016](../../tasks/archive/00016-TASK.md) owns the account mappings and transaction proof.
The real Laravel/PostgreSQL runs in the child acceptance evidence prove storage round-trips, one-connection audit
rollback and competing writes. The earlier synthetic WF-004 fixture did not exercise these handlers.

## Approved pagination follow-up

For [TASK-00030](../../tasks/archive/00030-TASK.md), use standard Eloquent pagination. Keep the same owner and usable-session
filters for the count and rows, stable order, and empty/out-of-range page behavior. The count and page can differ
if sessions change between the two reads; a single snapshot is no longer required. This replaces only the
pagination requirement for the refactor. The accepted PostgreSQL proof above remains historical evidence.

## TASKs

<!-- planning:children -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TASK-00015](../../tasks/archive/00015-TASK.md) | Provide Checkout-Local PostgreSQL and a Disposable Test Database | done | [TICKET-00009](00009-TICKET.md) | — |
| [TASK-00016](../../tasks/archive/00016-TASK.md) | Persist Admin Session Authority and Revoke with Atomic Audit | done | [TICKET-00009](00009-TICKET.md) | [TASK-00014](../../tasks/archive/00014-TASK.md), [TASK-00015](../../tasks/archive/00015-TASK.md) |
<!-- /planning:children -->

## Progress

TASK-00015 verified checkout-local PostgreSQL and the guarded disposable database and remains accepted.
TASK-00016's original acceptance covered the approved mappings, current admission, owner-scoped reads, one
winning conditional revoke, audit rollback and durable state after a post-commit publication fault. Its
[validation placement revision](../../tasks/archive/00016-TASK.md#revised-acceptance-and-closeout-checkpoint) passed
independent Review and QA: when PostgreSQL refuses the required JSONB audit, the session update rolls back
and tested application diagnostics omit the reason. List is read-only; revoke publishes the existing success
fact after commit. No outbox, external delivery or HTTP behavior is part of this proof.

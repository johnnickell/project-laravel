# Persistence and transaction model

**Labels:** `wayfinder:prototype`, `area:persistence`
**Mode:** HITL
**Status:** Closed
**Gate:** Persistence and request-admission boundaries accepted; real consumer proof pending
**Map:** [Complete Laravel AccessControl API and SPA](../../archive/maps/complete-access-control-api-and-spa-map.md)
**Depends on:** [WF-002](WF-002-access-control-capability-inventory.md)

## Question

How does Laravel persist and transact Fight AccessControl aggregates through Eloquent without turning Eloquent
records into Domain models or weakening security-critical consistency?

## Must decide

- Record schemas, migrations, indexes, foreign keys, uniqueness rules, and mapping boundaries for Users,
  Roles, Permissions, Sessions, Managed Policy, Agents, and security-audit records.
- Repository adapters that reconstruct package aggregates from Eloquent records and persist aggregate state
  without copying Domain/Application source or leaking framework objects across the package boundary.
- Use the selected Common `TransactionalUnitOfWork` and preserve the released handler's transaction ownership.
  Separate application request admission from package-required mutation checks. Preserve repository connection
  identity, commit and rollback behavior, and publication order.
  Do not reintroduce the retired `UnitOfWork` API or assume Laravel savepoints are supported by the package adapter.
- Optimistic and/or pessimistic locking per mutation, stale-write conflict behavior, unique constraint mapping,
  and concurrent administrator operations.
- Refresh-session storage, hashed token material, family/rotation state, expiry, revocation, reuse detection,
  cleanup, and transactional relationship to access credentials.
- Atomic security-audit behavior: which state changes and audit facts must commit together, what may occur only
  after commit, and how failed delivery is recovered without falsifying audit history.
- Disposable PostgreSQL verification for mapping, migration, locking, uniqueness, and concurrency. Do not add a
  MySQL compatibility lane or a database portability abstraction.

## Required evidence

- Unit tests cover pure record-to-aggregate and aggregate-to-record mapping code exactly.
- Integration tests cover migrations, repositories, transaction rollback/commit, uniqueness, locking,
  refresh rotation and reuse, audit atomicity, and concurrent conflicts against PostgreSQL.
- Failure injection proves no event, queue dispatch, realtime invalidation, or security mail is published before
  the owning database transaction commits.
- The design identifies and documents deliberate PostgreSQL-specific behavior at the adapter boundary.

## Resolution boundary

This ticket settles Laravel persistence and transaction semantics. It does not redefine AccessControl
aggregates/use cases, choose HTTP schemas, configure Horizon supervisors, or design client state.

## Resolution

The maintainer selected PostgreSQL for Laravel application persistence and integration evidence, superseding the
previous MySQL direction. Keep Eloquent and Laravel-native composition. The existing SQLite test does not qualify
PostgreSQL; retain useful tests without treating SQLite as a second supported application database. Do not add MySQL
as a stepping stone or touch existing data. Symfony's MySQL evidence still informs observable behavior, not
PostgreSQL locking, migrations, isolation, SQL, or failure mapping.

Laravel already defines a `pgsql` connection, but the current Compose model has no PostgreSQL service and the PHP
images' explicit database extension check is for `pdo_sqlite`. Qualify `pdo_pgsql`, local PostgreSQL service/readiness,
and a disposable test database before PostgreSQL evidence. Plan an independently verifiable runtime/setup TASK later
if needed; no database migration or TASK was approved here. Reconcile the previous MySQL-specific requirements in
[EPIC-00001](../../../epics/archive/00001-EPIC.md) and [TICKET-00009](../../../tickets/archive/00009-TICKET.md) before decomposition.

The provisional [Common `1.5.3` transaction contract](https://github.com/johnnickell/fight-common/blob/v1.5.3/src/Application/Repository/TransactionalUnitOfWork.php)
exposes `commitTransactional(callable)` and `isClosed()`. Its [Laravel adapter](https://github.com/johnnickell/fight-common/blob/v1.5.3/src/Adapter/Persistence/Laravel/LaravelTransactionalUnitOfWork.php)
uses the injected connection and rejects an already-active transaction. Laravel's current test proves ordinary
commit and rollback on SQLite, not PostgreSQL locking or authoritative account state. AccessControl `0.11.1` uses the
same public transaction contract for [admin session revocation](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/src/Application/AccessControl/RefreshSession/CommandHandler/RevokeSessionHandler.php)
and invitation issuance. Do not wrap an already-transactional handler in an outer `DB::transaction()`.

[Symfony's accepted guard](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/src/Adapter/Account/Http/AccountAdministrationCommit.php)
rechecks live actor/session authority and any applicable target constraint inside the handler's transaction, using
MySQL locks. Its [transaction adapter](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/src/Adapter/Account/Persistence/GuardedAccountCommit.php)
keeps the check inside the transaction rather than wrapping published effects. This is reference evidence, not a
requirement to copy Symfony's additional recheck, DBAL implementation, lock granularity, or request-state storage.
A rejected or rolled-back write must not emit a success event. An event/delivery failure after commit must not be reported as rollback. Required durable delivery
intent still belongs on the owning transaction; queue publication after commit alone is not crash recovery.

### Approved first proof: administrative session revocation

A disposable PostgreSQL 17.12 fixture ran nine assertions through Laravel's `PostgresConnection` and the Common
Laravel transaction adapter. The installed adapter and interface matched the Common `1.5.3` tag byte for byte. Two
independent PDO connections proved, for synthetic rows, that nested transactions are refused, a stale authority
check writes no revocation or audit, and a held actor row lock blocks a competing authority update until release.
A failing audit constraint rolled back the session update. The peer saw neither write before commit and both
writes afterward, including the trimmed audit reason. The isolated containers were removed; no ports or persistent
volumes were used. The disposable script, replay instructions and result are in ignored `.runs/wayfinder/WF-004/`.

The fixture proves selected database mechanics, not a requirement to recheck application permission before commit.
It did not run the released AccessControl handler, real Eloquent mappings, self/admin or reason-disclosure checks,
or actual event publication. Retain its commit, rollback and audit evidence without adopting its synthetic guard
as production policy.

Invitation/mail recovery remains a separate proof of committed delivery intent, interruption and safe retry. The
prototype does not select the first production TASK or establish production package or runtime qualification.

### Accepted: check permission when the request starts

The maintainer confirmed the shared application rule: evaluate current permission at request admission. Removing
permission after a request is admitted does not cancel that request; the next request reads current authority and
fails. Do not add a request-wide catalog guard or an extra application permission check at commit time. Keep any
existing package-required authorization, target, state, revision, and conflict checks. An admitted request is not
entitled to succeed if a package check or database invariant fails.

Use the [record and writer map](../../research/WF-004-authority-records-and-writers.md) for Eloquent/PostgreSQL design.
Keep atomic state and required audit/delivery intent and use only the coordination required by each package
invariant, such as session rotation or a Role/Permission reference race. The real handler and mappings still need
PostgreSQL evidence. WF-005 takes the request-admission rule forward; WF-006 takes the durable delivery boundary.

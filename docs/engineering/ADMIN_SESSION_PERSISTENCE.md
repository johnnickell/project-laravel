# Admin session persistence

The trusted in-process `AdminSessions` entry uses the selected Laravel PostgreSQL connection. Its caller
supplies a trusted `AuthenticationContextProvider`, a `Clock` and an `EventDispatcher` through the container.
This slice does not add HTTP routes, authentication endpoints, user/session provisioning or a catalog API.

### Runtime flow

Existing implementation at the same Git revision as this document, revising published head
`c9552342037921f9b38ef767db398caca2b2ca53`. Arrows show runtime flow, not class inheritance.
The transaction path starts after admission.

```mermaid
flowchart TD
    entry["Laravel AdminSessions"] --> admit["AdminSessionAdmission: read current PostgreSQL authority"]
    admit -->|Denied| no["No list or mutation"]
    admit -->|List allowed| list["AccessControl ListActiveSessionsHandler"]
    list --> page["PostgreSQL: one owner-scoped page and total"]
    admit -->|Revoke allowed| revoke["AccessControl RevokeSessionHandler"]
    revoke --> tx["Common transaction on one Laravel PostgreSQL connection"]
    tx --> update["Check owner and eligibility, then conditionally update the revision"]
    update -->|Replacement wins| audit["Append restricted audit"]
    update -->|Rejected or stale| rollback["No committed revoke or audit, no success event"]
    audit -->|Append fails| rollback
    audit -->|Append succeeds| commit["Commit revocation and audit together"]
    commit --> pub["Laravel dispatches the reason-free success event"]
    pub -->|Publication fails| durable["Revocation and audit remain committed"]
```

Source trace: [`AdminSessionDispatch`](../../app/Adapter/AccessControl/AdminSessionDispatch.php) selects the package
handlers and forwards the committed success event. [`FightServiceProvider`](../../app/Providers/FightServiceProvider.php)
selects one connection for the repositories and Common transaction. The
[`PostgresRefreshSessions`](../../app/Adapter/AccessControl/Postgres/PostgresRefreshSessions.php) and
[`PostgresAudit`](../../app/Adapter/AccessControl/Postgres/PostgresAudit.php) adapters own the query, conditional
update and restricted append. The view omits HTTP, deployment, database logging settings and external delivery.

Revocation never checks the grant twice. The trusted entry passes the package's typed reason to the handler
without HTTP input validation. The future [revoke Action](../../planning/tasks/00017-TASK.md) will validate
HTTP input through an attribute checked before `handle()`, including rejecting NUL (U+0000).

Inside the transaction, the handler verifies the actual owner and session eligibility. Only the expected ID,
owner and revision can advance. If the audit cannot be stored in PostgreSQL JSONB, for example because the
reason contains NUL, the write rolls back and the application error omits the reason. A failed publication
after commit does not roll back either record. After a publication error, reconcile current state under fresh
admission rather than retrying blindly. The restricted audit append does not send its bindings through
Laravel query listeners, and the entry does not dispatch the package's command-failure payload externally.
Restrict database audit access; do not enable payload/parameter logging or row details for that storage
in production diagnostics. The success event and list views do not contain the administrative reason.

## Explicit setup and verification

For initial setup on a deliberately selected PostgreSQL database, migrate, then run:

```sh
./bin/artisan db:seed --class=AdminSessionAuthoritySeeder
```

This one-time, trusted seeder creates only the managed Super Admin definition and its `READ_SESSIONS` and
`DELETE_SESSIONS` grants. It does not create an administrator or session, run at boot, or overwrite existing
policy. Running it again against the same catalog fails without changes.

Run the real PostgreSQL proof serially in the selected worktree. Its temporary schemas and generated test data
belong only to the guarded disposable database, not the development database:

```sh
./bin/runtime docker compose --profile postgres-test up -d --no-recreate --wait postgres-test
TEST_DB_HOST=postgres-test TEST_DB_DATABASE=fight_test ./bin/phpunit tests/Postgres
```

See [local tooling](LOCAL_TOOLING.md#explicit-disposable-integration-database) for identity checks and teardown.
The normal local and hosted build do not run the opt-in PostgreSQL tests; their coverage is separate.

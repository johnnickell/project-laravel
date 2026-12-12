# Admin session persistence

The trusted in-process `AdminSessions` entry uses the selected Laravel PostgreSQL connection. Its caller
supplies a trusted `AuthenticationContextProvider`, a `Clock` and an `EventDispatcher` through the container.
The protected HTTP paths share that application boundary. Neither entry provisions users or sessions.

### Protected request flow

Existing implementation at `d4066e29969a5afc059e147273e4fe5d975e1bc4`. Arrows show runtime steps, not
static dependencies. The non-HTTP path joins at the shared application policy and has no HTTP response.

```mermaid
flowchart TD
    route["GET or DELETE serving route"] -->|1. Authenticate and admit| perm["AdminSessionRequestAdmission + AccessControl PermissionMiddleware"]
    perm -->|Refused| deny["Safe failure before protected binding or validation"]
    perm -->|2. Keep admission for this request and route| action["Laravel binding and validation, then named Action"]
    action -->|3. Consume admission once| shared["AdminSessions + AdminSessionAdmission target policy"]
    caller["Trusted non-HTTP caller"] -->|Fresh admission| shared
    shared -->|4a. List| list["AccessControl ListActiveSessionsHandler"]
    shared -->|4b. Revoke| revoke["AccessControl RevokeSessionHandler"]
    list -->|Read safe page and total| db[("Laravel PostgreSQL adapters")]
    revoke -->|Exact owner and revision checks| tx["Common unit of work: revoke and restricted audit"]
    tx -->|Atomic write| db
    tx -->|After commit| event["AdminSessions publishes reason-free success fact"]
    list -->|HTTP success via Action| response["Named Responder: safe JSend, no-store, no cookie"]
    event -->|HTTP success via Action| response
```

| Steps | Source trace |
| --- | --- |
| 1–2 | [`routes/api.php`](../../routes/api.php) binds the actual routes. [`bootstrap/app.php`](../../bootstrap/app.php) orders admission before protected bindings. [`AdminSessionRequestAdmission::handle()`](../../app/Adapter/Http/Middleware/Api/V1/Users/Sessions/AdminSessionRequestAdmission.php) checks the released middleware result and clears request scope on exit. |
| 3 | [`AdminSessions`](../../app/Adapter/Services/AdminSessions.php) consumes the active HTTP result once or calls fresh admission for a trusted non-HTTP invocation. [`AdminSessionAdmission`](../../app/Application/AccessControl/Admission/RefreshSession/AdminSessionAdmission.php) owns the target policy. |
| 4 | `AdminSessions` invokes the released handlers. [`FightServiceProvider`](../../app/Providers/FightServiceProvider.php) supplies the PostgreSQL repositories and Common transaction. [`ListAdminSessionsAction`](../../app/Adapter/Http/Action/Api/V1/Users/Sessions/ListAdminSessionsAction.php) and [`RevokeAdminSessionAction`](../../app/Adapter/Http/Action/Api/V1/Users/Sessions/RevokeAdminSessionAction.php) return their named responders' results. |

The source trace omits transport configuration and intermediate failure mapping. If publication fails after
commit, return a safe server error and reconcile with a newly authorized read; do not replay the revoke blindly.

### Original persistence proof

Historical non-HTTP flow retained from [TASK-00016](../../planning/tasks/00016-TASK.md#revised-acceptance-and-closeout-checkpoint),
implementation `40a1b9cecd61ef5dd44afda494b7dbed9e150b76`. Arrows show runtime flow, not class inheritance.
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

Current source: [`AdminSessions`](../../app/Adapter/Services/AdminSessions.php) selects the package handlers
and forwards the committed success event. [`FightServiceProvider`](../../app/Providers/FightServiceProvider.php)
selects one connection for the repositories and Common transaction. The
[`PostgresRefreshSessions`](../../app/Adapter/Persistence/Postgres/PostgresRefreshSessions.php) and
[`PostgresAudit`](../../app/Adapter/Persistence/Postgres/PostgresAudit.php) adapters own the query, conditional
update and restricted append. The view omits HTTP, deployment, database logging settings and external delivery.

Revocation never checks the grant twice. The trusted entry passes the package's typed reason to the handler
without HTTP input validation. The [revoke Action](../../app/Adapter/Http/Action/Api/V1/Users/Sessions/RevokeAdminSessionAction.php)
declares HTTP reason validation before `handle()`, including NUL (U+0000) rejection.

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

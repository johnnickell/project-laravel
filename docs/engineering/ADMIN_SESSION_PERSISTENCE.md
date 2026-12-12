# Admin session persistence

HTTP and trusted in-process callers use the configured Fight Common buses. The Laravel entries admit the
actual User, operation and target before dispatch; AccessControl owns the handlers. Neither entry provisions
Users, sessions or Agents.

### Protected request flow

This view describes [TASK-00032](../../planning/tasks/00032-TASK.md) in the same source revision as this file.
Arrows describe runtime calls, not static dependencies. The request ends through the existing safe JSend
response; a trusted in-process caller receives the package result or exception instead.

```mermaid
flowchart TD
    route["GET or DELETE serving route"] -->|1. Authenticate and admit| middleware["AdminSessionRequestAdmission and package PermissionMiddleware"]
    middleware -->|Refused| deny["Safe failure before protected binding or validation"]
    middleware -->|2. Bind and validate| input["ValidateAdminSessionInput"]
    input -->|3. Check target and revoke ownership| target["AdminSessionAdmission"]
    target -->|Checked message and admitted actor| action["Named Laravel action"]
    action -->|4a. Fetch through QueryBus| query["AccessControl ListActiveSessionsHandler"]
    action -->|4b. Execute through CommandBus| command["AccessControl RevokeSessionHandler"]
    query -->|5a. Fetch owner-scoped page and total| database[("Eloquent on PostgreSQL")]
    command -->|5b. Conditional update and restricted audit| transaction["Common unit of work on one connection"]
    transaction -->|Atomic write| database
    command -->|6. After commit| events["Configured dispatcher: RefreshSessionRevoked"]
```

| Steps | Source trace |
| --- | --- |
| 1–2 | [The API routes](../../routes/api.php) bind both actions. The actions declare their permissions and middleware. [Bootstrap](../../bootstrap/app.php) orders [admission](../../app/Adapter/Http/Middleware/Api/V1/Users/Sessions/AdminSessionRequestAdmission.php) before binding and protected input validation. |
| 3 | [Input middleware](../../app/Adapter/Http/Middleware/Api/V1/Users/Sessions/ValidateAdminSessionInput.php) consumes the matching request admission and prepares the package message. [The shared admission policy](../../app/Application/AccessControl/Admission/RefreshSession/AdminSessionAdmission.php) rejects self-management and checks the route owner before revoke dispatch. Trusted callers use the same policy with their actual authentication provider. |
| 4 | [List](../../app/Adapter/Http/Action/Api/V1/Users/Sessions/ListAdminSessionsAction.php) calls `QueryBus`; [revoke](../../app/Adapter/Http/Action/Api/V1/Users/Sessions/RevokeAdminSessionAction.php) calls `CommandBus`. [Composition](../../app/Adapter/Providers/FirstAdminServiceProvider.php) routes both directly to the published handlers. [The operation scope](../../app/Application/AccessControl/Admission/RefreshSession/AdmittedSessionOperation.php) exposes the admitted actor to the package handler's authorization port without rerunning entry admission. |
| 5–6 | [The Eloquent session repository](../../app/Adapter/Persistence/Repository/EloquentRefreshSessionRepository.php) returns domain snapshots and replaces only the exact revocation successor. [The restricted audit repository](../../app/Adapter/Persistence/Repository/PostgresAuditEvidenceRepository.php) writes on the owning transaction. The package handler dispatches its events directly. |

The list uses `paginate()` with owner and usability filters and stable creation-time and ID order. The page and
count use separate statements; newly visible rows never make the result exceed the earlier count, and an
empty or out-of-range page keeps the total. Each data statement retains
its own snapshot for session digests and for authority membership projections. PostgreSQL ordered array
projections preserve that snapshot without separate relationship reads. The audit append uses prepared PDO
to keep restricted values out of Laravel query listeners and query exceptions.

The entry checks the requested owner once. The handler checks eligibility and authorization, then replaces
only the expected ID, owner and revision. A required-audit failure rolls back both writes. A publication
failure after commit leaves both durable; reconcile with a fresh authorized read, not a blind retry. HTTP
validation rejects NUL in a reason. Trusted callers use the package reason type; if PostgreSQL cannot store
audit data, the application error omits the reason.

Ordinary failure events stay in-process. The locked package failure event can hold the original Command;
never serialize it, forward it to a queue, or log its payload. Public responses and diagnostics omit the
reason and raw failure details. The success event and list Views omit the reason.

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

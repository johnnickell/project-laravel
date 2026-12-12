# Admin session persistence

HTTP and trusted in-process callers use the configured Fight Common buses. The Laravel entries admit the
actual User, operation and target before dispatch; AccessControl owns the handlers. Neither entry provisions
Users, sessions or Agents.

### Protected request flow

Existing HTTP implementation for [TASK-00032](../../planning/tasks/00032-TASK.md), traced at the same Git
revision as this document. Solid arrows advance the request or show downstream work; dotted arrows show the
admission service call and return. The trace omits response rendering: HTTP uses the existing safe JSend
response, while trusted in-process callers receive the package result or exception.

```mermaid
flowchart TD
    route["GET, HEAD or DELETE session route"] -->|1. Verify identity and the action grant| middleware["AdminSessionRequestAdmission via AccessControl PermissionMiddleware"]
    middleware -->|Refused| deny["Safe failure before binding or protected validation"]
    middleware -->|2. Record admission and call next| binding["Laravel SubstituteBindings"]
    binding -->|2a. Query for list, JSON field for revoke| validation["ValidateInput: enforce the action's Validation rules"]
    validation -->|Invalid input| invalid["Safe 400 response"]
    validation -->|2b. Attach checked fields and call next| input["ValidateAdminSessionInput: map typed input and consume matching admission"]
    input -.->|3a. Check| target["AdminSessionAdmission"]
    target -.->|3b. Return| input
    input -->|3c. Attach message and call next inside operation scope| action["Laravel list or revoke action"]
    action -->|4a. Fetch through QueryBus| query["AccessControl ListActiveSessionsHandler"]
    action -->|4b. Execute through CommandBus| command["AccessControl RevokeSessionHandler"]
    query -->|5a. Fetch owner-scoped page and total| database[("Eloquent on PostgreSQL")]
    command -->|5b. Conditional update and restricted audit| transaction["Common unit of work on one connection"]
    transaction -->|Atomic write| database
    command -->|6. After commit| events["Configured dispatcher: RefreshSessionRevoked"]
```

| Steps | Source trace |
| --- | --- |
| 1–2 | [The API routes](../../routes/api.php) register both actions. `AdminSessionRequestAdmission::handle()` delegates identity and the action's declared grant to AccessControl `PermissionMiddleware`. On success, [the Laravel admission middleware](../../app/Adapter/Http/Middleware/Api/V1/Users/Sessions/AdminSessionRequestAdmission.php) saves the context for the matched request and calls `$next($request)`. [Bootstrap](../../bootstrap/app.php) puts admission before `SubstituteBindings`. |
| 2a–2b | After binding, [`ValidateInput::handle()`](../../app/Adapter/Http/Middleware/Api/V1/ValidateInput.php) reads the selected action's `#[Validation]`: list declares pagination query rules; revoke declares its one JSON reason field. The middleware checks the raw source before values can be collapsed, attaches the validated fields, and calls `$next($request)`. |
| 3a–3c | [`ValidateAdminSessionInput::handle()`](../../app/Adapter/Http/Middleware/Api/V1/Users/Sessions/ValidateAdminSessionInput.php) uses [`AdminSessionInput`](../../app/Adapter/Http/Input/Api/V1/Users/Sessions/AdminSessionInput.php) to map the route IDs, pagination or audit-safe reason to package types and consumes the matching admission. It calls [`AdminSessionAdmission`](../../app/Application/AccessControl/Admission/RefreshSession/AdminSessionAdmission.php) to check the admitted operation and target, reject self-management, and on revoke confirm the session belongs to that target. The service returns list identity or a revoke command to the input middleware. The middleware attaches the package message and calls `$next($request)` inside `AdmittedSessionOperation::run()`, so Laravel invokes the action. Trusted callers use the same admission policy with fresh authority from their authentication provider. |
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

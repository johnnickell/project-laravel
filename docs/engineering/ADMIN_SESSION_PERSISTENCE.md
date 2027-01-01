# Admin session persistence

HTTP and trusted in-process callers use the configured Fight Common buses. The Laravel entries admit the
actual User, operation and target before dispatch; AccessControl owns the handlers. Neither entry provisions
Users, sessions or Agents.

### Protected request flow

**Existing implementation** at `639bb0e6080e2577b29f8b774264dc6281ba86ce`. The tests-and-docs repair
that labels this view does not change the represented production source. The links below name the files;
use `git show 639bb0e6080e2577b29f8b774264dc6281ba86ce:<path>` to inspect the pinned source.

Arrows show ordered runtime steps, not static dependencies. Dotted arrows show indirect calls through a bus
or repository. This source trace covers the two admin HTTP routes, not the trusted in-process entry. It omits
unrelated Laravel middleware, the outer `ApiTransport` cleanup, intermediate authority lookups and port calls,
Responder return paths, and transaction and publication failure branches. It is not a runtime observation.

```mermaid
flowchart TD
    route["GET, HEAD or DELETE session route"] -->|1. Verify identity and the action grant| middleware["AccessControl PermissionMiddleware"]
    middleware -->|Refused| deny["Safe failure before binding or protected validation"]
    middleware -->|2. Attach admitted identity| binding["Laravel SubstituteBindings"]
    binding -->|3. Query for list, JSON field for revoke| validation["Laravel ValidateInput: enforce the Action's Validation rules"]
    validation -->|Invalid input| invalid["Safe 400 response"]
    validation -->|Attach checked fields| action["Laravel list or revoke Action: check exact target and build message"]
    action -.->|4a. Indirect via QueryBus| query["AccessControl ListActiveSessionsHandler"]
    action -.->|4b. Indirect via CommandBus| command["AccessControl RevokeSessionHandler"]
    query -.->|5a. Indirect via repository: fetch page and total| database[("Eloquent on PostgreSQL")]
    command -->|5b. Run transactional work| transaction["Common unit of work on one connection"]
    transaction -.->|Indirect via repositories: update and restricted audit| database
    command -->|6. After commit| events["Configured dispatcher: RefreshSessionRevoked"]
```

| Steps | Source trace |
| --- | --- |
| 1–2 | [The API routes](../../routes/api.php) register both Actions with AccessControl `PermissionMiddleware`. It checks the selected Action's grant against fresh bearer User authority and sets the request's `SecurityContext`. [Middleware priority](../../bootstrap/app.php) places it before `SubstituteBindings`. |
| 3 | [`ValidateInput`](../../app/Adapter/Http/Middleware/Api/V1/ValidateInput.php) reads the Action's `#[Validation]` rules and attaches only validated fields. The Action consumes the admitted identity, checks its route and original parameters, and maps those fields and IDs using [`AdminSessionInput`](../../app/Adapter/Http/Input/Api/V1/Users/Sessions/AdminSessionInput.php). [`AdminSessionAdmission`](../../app/Application/AccessControl/Admission/RefreshSession/AdminSessionAdmission.php) verifies the managed grant's identity/tier and the exact other User. Revoke also checks the selected session belongs to that User before dispatch. [`ApiTransport`](../../app/Adapter/Http/Middleware/Api/V1/ApiTransport.php) clears any unconsumed context on exit. |
| 4 | [List](../../app/Adapter/Http/Action/Api/V1/Users/Sessions/ListAdminSessionsAction.php) builds `ListActiveSessions` and calls `QueryBus`; [revoke](../../app/Adapter/Http/Action/Api/V1/Users/Sessions/RevokeAdminSessionAction.php) builds `RevokeSession` and calls `CommandBus`. Both messages use the admitted User and current session. [Bus registration](../../app/Adapter/Providers/FirstAdminServiceProvider.php) routes each message to its published handler. The handler consumes the exact actor and target through its own [operation scope](../../app/Application/AccessControl/Admission/RefreshSession/SessionOperationAuthorization.php). Each Action hands the result or confirmed completion to its Responder. An administrative handler call without that scope is denied. |
| 5–6 | [The Eloquent session repository](../../app/Adapter/Persistence/Repository/EloquentRefreshSessionRepository.php) returns domain snapshots and replaces only the exact revocation successor. [The restricted audit repository](../../app/Adapter/Persistence/Repository/PostgresAuditEvidenceRepository.php) writes on the owning transaction. The package handler dispatches its events directly. |

**AccessControl v0.13.0 boundary.** `PermissionAdmission` checks permission names but its User snapshot does
not carry the managed definition tier. The starter verifies the definition and checks its ID against the
admitted grant; it does not reload the principal. `SessionAdministrationAuthorization` receives only actor
and target User IDs. For revoke, the target ID supplied by the handler is the session's actual owner; the
port receives neither the requested owner, operation, current session nor session ID. The starter keeps
separate one-call bindings for list and revoke and builds the messages from the admitted identity and route.
The pre-dispatch owner check is still needed because the handler's self-service branch does not call the
administrative port. A package admin-specific contract binding the admitted operation and exact target to the
handler's message, plus a snapshot carrying the managed definition, could replace this local policy.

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

Historical non-HTTP flow retained from [TASK-00016](../../planning/tasks/archive/00016-TASK.md#revised-acceptance-and-closeout-checkpoint),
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

Start the [opt-in PostgreSQL test service](LOCAL_TOOLING.md#explicit-disposable-integration-database),
then run `TEST_DB_HOST=postgres-test TEST_DB_DATABASE=fight_test ./bin/phpunit tests/Postgres` in that checkout.
The same runbook describes fixture identity checks and teardown.
The normal local and hosted build do not run the opt-in PostgreSQL tests; their coverage is separate.

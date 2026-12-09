# Admin session persistence

The trusted in-process `AdminSessions` entry uses the selected Laravel PostgreSQL connection. Its caller
supplies a trusted `AuthenticationContextProvider`, a `Clock` and an `EventDispatcher` through the container.
This slice does not add HTTP routes, authentication endpoints, user/session provisioning or a catalog API.

```text
Trusted caller -> shared admission -> current User, Role, Permission, and session records
                      |
                      +-> ListActiveSessions -> owner-scoped page and total from one statement
                      |
                      +-> RevokeSession -> Common transaction -> conditional session update + restricted audit
                                                                          |
                                                                         commit -> success event
```

Revocation never checks the grant twice. After admission and before the transaction, Laravel rejects NUL
(U+0000) in the reason because PostgreSQL JSONB cannot store it. The error does not include the reason.
Inside the transaction the handler verifies the actual owner and session eligibility. Only the expected ID, owner and revision can advance. A failed audit aborts the write;
a failed publication after commit does not. After a publication error, reconcile current state under fresh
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

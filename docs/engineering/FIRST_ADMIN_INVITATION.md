# Bootstrap the first administrator

Run bootstrap once from a trusted operator shell. Startup never migrates the database, creates an administrator,
or sends an invitation. Shell access to this deployment and the explicit confirmation are the authority for this
command; the package system identity is audit attribution, not an authorization grant.

## Local setup

Set `FIGHT_LOCAL_APP_URL` to the **selected checkout's** already-enrolled HTTPS preview origin before running
`./bin/up --worktree "$PWD"`. The loopback default intentionally cannot send credential mail. Reuse installed
Composer dependencies or prepare them with `./bin/composer install --no-interaction --prefer-dist --no-progress`.
Run `./bin/artisan migrate --force` explicitly after verifying the selected database. Never run the following
against a shared or production installation as a test:

```sh
./bin/artisan access:bootstrap-first-admin first-admin@example.test --confirm-bootstrap
./bin/runtime docker compose exec -T horizon php scripts/artisan horizon:status
```

PostgreSQL, Redis, Horizon, cron and Mailpit are private to the checkout. Redis and Mailpit data persist across
ordinary down/up. Mailpit captures mail at `mailpit:1025`; its inspection API is `http://mailpit:8025/api/v1/`
inside the checkout network only. Inspect only the test message needed, and report counts or format checks, not
bodies, secrets, activation fragments or screenshots containing them. This slice does not add public Mailpit or
Horizon routes, change shared ingress, or provision tool hostnames. Use the private Horizon CLI for queue health.

## Committed state and operator recovery

The command accepts no pre-existing user on a fresh bootstrap. Under a PostgreSQL session lock it reserves one
UUID and mailbox, then reconciles and checks initial managed policy, issues the pending invitation, and assigns
`ROLE_SUPER_ADMIN` using released package commands. These steps can commit separately. The invitation, its
hashed authority and encrypted delivery material, and its restricted audit commit together. `committed` means
invitation and assignment exist, not that SMTP delivered anything.

If the process fails or exits after reserving a UUID, use that UUID for inspection. From the trusted database
session, inspect `access_first_admin.user_id`, the matching `access_users.state` and `access_user_roles.role_id`,
and the matching `access_activation_grants.delivery_id` and `revision`. Do not select the grant digest or the
protected `state` document for support output; safe delivery state is `state->'delivery'->>'status'` only. If the
UUID was not printed, inspect the singleton reservation first. Unknown storage or conflicting user/role/policy
state requires operator investigation, not another bootstrap. Do not remove a reservation or replay a write to
force success. If the UUID and mailbox are verified and this is the same incomplete operation, explicitly resume:

```sh
./bin/artisan access:bootstrap-first-admin first-admin@example.test --confirm-bootstrap --resume=RESERVED_UUID
```

A resume can issue only for the exact reservation if no user exists, or finish the missing role assignment for
its already committed pending invitation. A completed operation cannot issue another credential. Installed
policy drift, an expired undelivered invitation and ordinary invite/reissue are not repaired by this command.
Use PostgreSQL session pooling (or a direct connection), not transaction pooling, for the console advisory lock.

## Delivery and deployment settings

The released invitation event wakes up Horizon after commit with a reference-only command. PostgreSQL owns the
claim, retry and expiry state; no credential, mailbox or rendered message is on the queue. Redis failure does not
undo a committed invitation. Each minute, separate cron runs `scripts/artisan schedule:run`. Redis scheduler
locks keep scheduled passes from overlapping; each pass signals up to 20 expired and 20 due records. To request
an early manual pass, use `./bin/artisan access:recover-invitations`, not the bootstrap command. The same package
claims arbitrate duplicate signals. Horizon retires each worker after one job; workers idle for work rather than
restarting on a timer. The SMTP socket timeout is 10 seconds, the job timeout is 30 seconds, Redis visibility is
90 seconds and the package delivery claim lasts up to five minutes. A lost worker is retried only once package
work is eligible again. An ambiguous SMTP reply can still result in a duplicate of the same mail, never an
exactly-once guarantee or a new credential.

Outside Compose, set `APP_URL` to the deployment HTTPS origin, provide a strong application encryption key and
keep needed previous keys available until their deliveries are no longer pending. Select Redis queue/cache with
`QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`, the `REDIS_*` settings and, if needed, `HORIZON_WORKERS`.
Choose the SMTP mailer with `MAIL_MAILER=smtp` and inject the provider's `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT`,
`MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_FROM_*`. Use a provider that requires encrypted transport in production.
Leave `MAIL_URL` unset for credential mail so a DSN cannot override the configured timeout. Non-SMTP mailers
(including `log`, `array` and `failover`) cannot send invitation material. Mailpit and the local
container encryption defaults are development-only. Keep queue and logs private, and disable stack traces and
query/protocol debug listeners on these processes.

The link is `/activate` on the configured HTTPS origin, with a delivery reference and opaque credential in the
fragment so they are not sent in an HTTP request URL. TASK-00019 owns browser redemption: resolve the exact
activation delivery to its User and submit proof only on explicit user intent. Mailpit capture proves mail
rendering and transport, not redemption, external provider acceptance or real inbox arrival.

```text
trusted CLI -> PostgreSQL reservation -> package policy and invitation transactions
                                      -> after-commit Redis reference -> Horizon -> SMTP
minute cron -> bounded PostgreSQL due/expired work -> same Redis worker path
```

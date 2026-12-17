# Bootstrap the first administrator

Run bootstrap once from a trusted operator shell. Startup never migrates the database, creates an administrator,
or sends an invitation. Shell access to this deployment and the explicit confirmation are the authority for this
command; the package system identity is audit attribution, not an authorization grant.

## Planned bootstrap

The [planned AccessControl baseline](ACCOUNT_WORKSPACE.md#planned-accesscontrol-baseline) replaces this staged
flow only after the shared operation and Laravel wiring are verified. The target is `bin/artisan access:bootstrap:admin`,
using native Artisan admission and the package's atomic `BootstrapSuperAdmin` operation. It commits the pending User,
both Role grants, activation grant and bootstrap evidence together; delivery follows commit. An uncertain result
requires checking the original User ID, not retrying against a new reservation. Until cutover, use the current command
and recovery steps below.

## Local setup

Export `FIGHT_LOCAL_APP_URL` as the **selected checkout's** enrolled app origin before running
`./bin/up --worktree "$PWD"` and the one-off Artisan commands below. The loopback default intentionally cannot
send credential mail. Tool-enabled startup sets the enrolled app origin for its long-running services, but not
for later one-off shell commands. Reuse installed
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
bodies, secrets, activation fragments or screenshots containing them. Use the private Horizon CLI for queue health.

For the trusted HTTPS destinations approved in [WF-001](../../planning/wayfinder/tickets/WF-001-development-runtime-topology.md#accepted-local-developer-tool-destinations),
follow [private browser tools](LOCAL_TOOLING.md#private-browser-tools). Main and worktrees can opt in to their
own Mailpit inbox; only main can opt in to Horizon. These tools trust the local front door, not an app login.
Never publish Mailpit ports, share app session cookies with the tools, or enable Horizon on the application host.
Container inspection remains diagnostic only.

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
work is eligible again. A claim is due again at its lease boundary if the grant has not expired. Grant expiry
instead clears the encrypted material. If a retryable provider failure leaves no time for the next attempt,
the worker records that failure and clears the material immediately. An ambiguous SMTP reply can still result
in a duplicate of the same mail, never an exactly-once guarantee or a new credential.

Outside Compose, set `APP_URL` to the deployment HTTPS origin, provide a strong application encryption key and
keep needed previous keys available until their deliveries are no longer pending. Select Redis queue/cache with
`QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`, the `REDIS_*` settings and, if needed, `HORIZON_WORKERS`.
Choose the SMTP mailer with `MAIL_MAILER=smtp` and inject the provider's `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT`,
`MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_FROM_*`. Use a provider that requires encrypted transport in production.
Leave `MAIL_URL` unset for credential mail so a DSN cannot override the configured timeout. Non-SMTP mailers
(including `log`, `array` and `failover`) cannot send invitation material. Mailpit and the local
container encryption defaults are development-only. Keep queue and logs private, and disable stack traces and
query/protocol debug listeners on these processes.

New invitation mail links to `/activate` on the configured HTTPS origin with `user_id` and `credential` in the
fragment. The mail worker resolves the actual User ID from the exact persisted delivery, not from the recipient's
email or by reusing the delivery ID. The fragment is not sent in the HTTP request URL; redemption must be an
explicit form submission. Configure the [account workspace](ACCOUNT_WORKSPACE.md) before sending a live invitation.
Older mail containing `delivery` and `credential` is not supported by the new browser
contract. Use a fresh synthetic invitation for local verification; do not treat this format cutover as authority to
reissue credentials or change eligibility. Mailpit capture proves mail rendering and transport, not redemption,
external provider acceptance or real inbox arrival.

## Invitation flow

Existing runtime flow. Arrows show ordered operations, not static dependencies. The diagram omits private tool
HTTP access, browser redemption and the mail provider's downstream delivery.

```mermaid
sequenceDiagram
    participant CLI as Laravel trusted CLI
    participant Bus as AccessControl via command bus
    participant PG as Checkout PostgreSQL
    participant Redis as Redis queue
    participant HW as Horizon worker
    participant SMTP as Configured SMTP
    participant Cron as Minute cron
    CLI->>PG: 1. Lock and reserve exact user and mailbox
    CLI->>Bus: 2. Reconcile policy and request invitation
    Bus->>PG: 3. Commit pending user, grant, intent and restricted audit
    Bus-->>Redis: 4. Signal reference only after commit
    CLI->>Bus: 5. Reconcile and commit role assignment separately
    Redis-->>HW: 6. Run reference job
    HW->>Bus: 7. Dispatch released delivery command
    Bus->>PG: 8. Commit guarded claim
    alt Worker stays alive
        Bus->>SMTP: 9. Send outside transaction
        Bus->>PG: 10. Commit guarded outcome and restricted audit
    else Worker stops after claim
        Note over Bus,PG: Same generation remains claimed until lease or grant expiry
    end
    Cron->>PG: 11. Scan bounded due work and expired grants
    Cron-->>Redis: 12. Signal delivery or expiry by reference
    Redis-->>HW: 13. Run the same delivery path or dispatch expiry
    HW->>Bus: 14. Dispatch the applicable released command
    Bus->>PG: 15. Reclaim the same generation or clear expired material
```

- **1–5:** The [Laravel CLI](../../app/Adapter/Console/BootstrapFirstAdminCommand.php) admits the reservation,
  dispatches the package commands through the configured synchronous bus, and
  [inspects persisted progress](../../app/Application/AccessControl/Bootstrap/FirstAdminProgress.php).
  The wakeup and worker can run before role assignment completes.
- **6–10:** [Laravel composition](../../app/Adapter/Providers/FirstAdminServiceProvider.php) binds the released handler
  to [PostgreSQL storage](../../app/Adapter/Persistence/Repository/EloquentActivationGrantRepository.php) and
  [configured SMTP](../../app/Adapter/Mail/LaravelInvitationMail.php). Horizon replaces the child after the job.
- **11–15:** The [minute schedule](../../routes/console.php) invokes [bounded recovery](../../app/Adapter/Console/RecoverInvitationsCommand.php).
  [Stored delivery projection](../../app/Adapter/Persistence/Postgres/StoredActivationGrant.php) exposes the
  lease boundary for due work and expiry for still-recoverable encrypted material. Recovery cannot reissue a grant.

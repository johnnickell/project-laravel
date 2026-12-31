# Bootstrap the first administrator

Run bootstrap once from a trusted operator shell. Startup never migrates the database, creates an administrator,
or sends an invitation. Bootstrap requires a trusted local shell, fresh-install provenance from provisioning,
and the operator's explicit confirmation. The package System ID provides audit attribution.

## Local setup

Start the [selected checkout](LOCAL_TOOLING.md#select-the-checkout) through Agent OS and verify its returned
enrolled HTTPS origin before using Artisan. Credential mail requires the configured HTTPS origin.
After verifying that the target PostgreSQL database was newly provisioned and never restored, have provisioning
set `FIGHT_BOOTSTRAP_FRESH_INSTALL=true` in the selected Artisan environment. This setting defaults to false.
Keep it outside the database and out of all backup and restore inputs. Configure
`FIGHT_BOOTSTRAP_SYSTEM_ID=00000000-0000-0000-0000-000000000000` for AccessControl System attribution.
If the selected runtime caches Laravel configuration, clear or rebuild that cache from the provisioned
environment before running Artisan. Apply migrations explicitly. Use disposable data to check this procedure.

```sh
./bin/artisan migrate --force
./bin/artisan access:bootstrap:admin first-admin@example.test --confirm
./bin/artisan horizon:status
```

Save the printed Bootstrap User ID. A successful command prepares a pending Super Admin with `ROLE_USER` and
`ROLE_SUPER_ADMIN`. PostgreSQL commits the User, both memberships, the marked activation grant and permanent
installation evidence in a single transaction. Delivery starts after commit. The User still has to redeem
the invitation before signing in. Remove the fresh-install setting after bootstrap and refresh any cached
configuration. If the outcome is uncertain, close bootstrap and inspect the original User ID before taking
further action.

PostgreSQL, Redis, Horizon, cron and Mailpit are private to the checkout. Redis and Mailpit data persist across
pause and restart. Mailpit captures mail at `mailpit:1025`; its inspection API is `http://mailpit:8025/api/v1/`
inside the checkout network only. Inspect only the test message needed, and report counts or format checks, not
bodies, secrets, activation fragments or screenshots containing them. Use the private Horizon CLI for queue health.

For the trusted HTTPS destinations approved in [WF-001](../../planning/wayfinder/tickets/WF-001-development-runtime-topology.md#accepted-local-developer-tool-destinations),
follow [private browser tools](LOCAL_TOOLING.md#private-browser-tools). Grant Mailpit and Horizon separately to
the selected main checkout or worktree. These tools trust the local front door, not an app login.
Never publish Mailpit ports, share app session cookies with the tools, or enable Horizon on the application host.
Container inspection remains diagnostic only.

## Inspect and recover the original invitation

If bootstrap exits without a confirmed result, use the printed User ID to inspect the original attempt. The
same inspection gives the current User state, delivery ID, delivery status and expiry after a confirmed setup.

```sh
./bin/artisan access:bootstrap:invitation "$USER_ID"
```

Copy the delivery ID from that inspection. Retry makes the same unexpired retryable delivery due again. Resend
replaces an unexpired permanent failure with a new delivery for the same User and mailbox. Both require explicit
confirmation and the exact currently reported delivery ID.

```sh
./bin/artisan access:bootstrap:invitation "$USER_ID" retry --delivery="$DELIVERY_ID" --confirm
./bin/artisan access:bootstrap:invitation "$USER_ID" resend --delivery="$DELIVERY_ID" --confirm
```

After either recovery operation, inspect again before acting on its result. The installation evidence always
keeps the original delivery ID. An expired invitation, missing User, conflicting state, or a legacy staged
reservation requires operator investigation. Preserve all evidence and do not rerun setup, clear a reservation,
or change a mailbox to bypass eligibility. Once bootstrap commits, removing the account or invitation leaves
the installation closed to another bootstrap.

## Keep bootstrap closed during a restore

Before restoring PostgreSQL, pause automation that invokes bootstrap or invitation recovery. Unset
`FIGHT_BOOTSTRAP_FRESH_INSTALL` or set it to `false` in the selected Artisan environment, and clear or rebuild
any cached Laravel configuration from that closed environment. Keep the setting disabled throughout the restore
and on the restored installation. Artisan refuses setup before dispatch even with `--confirm`.

Back up and restore the complete account store, including the permanent row in
`access_bootstrap_installation`. Preserve the original System ID, User ID, delivery ID and recorded timestamp.
The record must survive deletion of the User or grant. A migration can create an empty row when Users and legacy
reservations are absent. That row alone cannot establish whether the installation was ever bootstrapped.

If you cannot verify that the complete account store and its permanent evidence were retained, keep bootstrap
closed and leave retry and resend paused. Use read-only invitation inspection with the original User ID if
available, and ask the installation maintainer to verify the restore before resuming recovery.

## Delivery and deployment settings

The bootstrap command wakes Horizon after commit with a reference-only delivery command. Package events use
the same path for retry and resend. PostgreSQL owns the claim, retry and expiry state. The queue carries
references, and Redis failure leaves the committed invitation available for recovery. Each minute, separate
cron runs `scripts/artisan schedule:run`. Redis scheduler locks keep scheduled passes from overlapping; each pass signals up to 20 expired and 20 due records. To request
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

Existing implementation at
[`c8b1afa00a823601ce1c85dfe093ce358f199a81`](https://github.com/johnnickell/project-laravel/tree/c8b1afa00a823601ce1c85dfe093ce358f199a81).
The view shows successful setup, worker delivery, exact-generation recovery and the minute scan. Ordinary
invitations, error branches, redemption and downstream mail acceptance are outside its scope.

Solid arrows show calls or effects, and dashed arrows show returns or asynchronous signals. “Indirect” marks
a hop through a registered bus, scheduler or adapter. Messages read from top to bottom.

```mermaid
sequenceDiagram
    participant CLI as Trusted Artisan shell
    participant Bus as AccessControl package
    participant PG as Checkout PostgreSQL
    participant Redis as Redis queue
    participant HW as Horizon worker
    participant SMTP as Configured SMTP
    participant Cron as Minute cron
    CLI->>Bus: Indirect command bus dispatch with the confirmed User ID
    Bus->>PG: Indirect through repositories, guard eligibility and commit User, roles, grant and evidence
    PG-->>Bus: Commit succeeds
    Bus-->>CLI: Return confirmed setup
    CLI-->>Redis: Indirect queue adapter wakeup for the exact User and delivery ID
    Redis-->>HW: Run reference job
    HW->>Bus: Indirect command bus dispatch for exact delivery
    Bus->>PG: Indirect repository write, commit guarded claim
    Bus->>SMTP: Indirect Laravel mail adapter send outside transaction
    Bus->>PG: Indirect repository write, record outcome
    CLI->>Bus: Indirect query bus reads of original User and current invitation
    opt Explicit retry or resend of the exact current delivery
        CLI->>Bus: Indirect command bus dispatch for confirmed recovery
        Bus->>PG: Indirect repository write, commit guarded recovery
        Bus-->>Redis: Indirect event subscriber and queue adapter wakeup after commit
    end
    Cron->>PG: Indirect scheduler and repository scan of due work and expired grants
    Cron-->>Redis: Indirect bounded recovery queue signals for delivery or expiry
```

[Artisan bootstrap](https://github.com/johnnickell/project-laravel/blob/c8b1afa00a823601ce1c85dfe093ce358f199a81/app/Adapter/Console/BootstrapSuperAdminCommand.php) calls the package operation
synchronously. Its [PostgreSQL adapter](https://github.com/johnnickell/project-laravel/blob/c8b1afa00a823601ce1c85dfe093ce358f199a81/app/Adapter/Persistence/Repository/PostgresBootstrapEvidenceRepository.php)
guards admission and records permanent evidence. [Operator recovery](https://github.com/johnnickell/project-laravel/blob/c8b1afa00a823601ce1c85dfe093ce358f199a81/app/Adapter/Console/BootstrapInvitationCommand.php)
inspects the same User and targets only the selected generation.

[Laravel composition](https://github.com/johnnickell/project-laravel/blob/c8b1afa00a823601ce1c85dfe093ce358f199a81/app/Adapter/Providers/FirstAdminServiceProvider.php) binds package delivery to
[PostgreSQL storage](https://github.com/johnnickell/project-laravel/blob/c8b1afa00a823601ce1c85dfe093ce358f199a81/app/Adapter/Persistence/Repository/EloquentActivationGrantRepository.php) and
[SMTP](https://github.com/johnnickell/project-laravel/blob/c8b1afa00a823601ce1c85dfe093ce358f199a81/app/Adapter/Mail/LaravelInvitationMail.php). The [minute schedule](https://github.com/johnnickell/project-laravel/blob/c8b1afa00a823601ce1c85dfe093ce358f199a81/routes/console.php)
runs [bounded recovery](https://github.com/johnnickell/project-laravel/blob/c8b1afa00a823601ce1c85dfe093ce358f199a81/app/Adapter/Console/RecoverInvitationsCommand.php) for due and expired work.

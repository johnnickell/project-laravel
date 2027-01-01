# Queues, scheduling, and mail

**Labels:** `wayfinder:grilling`, `area:queues`, `area:mail`
**Mode:** HITL
**Status:** Closed
**Gate:** Prompt queued delivery and scheduled recovery accepted; consumer proof pending
**Map:** [Complete Laravel AccessControl API and SPA](../../archive/maps/complete-access-control-api-and-spa-map.md)
**Depends on:** [WF-001](WF-001-development-runtime-topology.md), [WF-004](WF-004-persistence-and-transaction-model.md), [WF-005](WF-005-http-and-security-conventions.md)

## Question

How are AccessControl's asynchronous delivery, retry, expiry, recovery, and security-email behaviors composed
with Redis, Horizon, Laravel scheduling, and Mailpit without violating transaction or audit guarantees?

## Must decide

- Queue/job boundaries for package events and operational commands, payload/version rules, serialization
  boundaries, idempotency keys, deduplication, timeout, retry, backoff, and terminal-failure handling.
- Redis queue names and version-controlled Horizon supervisors, process counts, balancing, memory/time limits,
  graceful termination, metrics, failure visibility, and local dashboard access.
- The durable credential-work and wake-up boundary: never act on rolled-back state or lose committed work if
  Redis publication fails. Realtime publication belongs to WF-007.
- Scheduler ownership for session/token expiry, failed-delivery retry, recovery, cleanup, and lock/overlap
  policy using Cron-triggered `schedule:run` and Redis-backed scheduler locks.
- Security-email templates, localization boundary, recipient resolution, privacy-safe logging, retry behavior,
  Mailpit SMTP/UI defaults, and which delivery failures change command outcomes versus recover asynchronously.
- Recovery behavior after Redis, worker, scheduler, or mail outages, including poison jobs and operator-visible
  evidence.

## Required evidence

- Integration tests prove no pre-commit work, bounded claims/retries, failure capture, recovery and scheduler
  overlap protection. Prove duplicate jobs do not duplicate eligible work or reissue credentials; do not claim
  exactly-once external mail across an ambiguous provider acknowledgement.
- Horizon journeys show each supervisor consuming its intended queue and exposing meaningful failure metrics.
- Scheduled recovery tests prove due work resumes after interruption and does not run early or concurrently.
- Mailpit journeys prove the complete security-email delivery and retry path using meaningful rendered content,
  without tests that merely inspect queue, mail, or Compose configuration text.

## References

- [Laravel Horizon](https://laravel.com/framework/docs/13.x/horizon)
- [Laravel scheduling](https://laravel.com/framework/docs/13.x/scheduling)

## Resolution boundary

This ticket settles Laravel asynchronous processing, scheduled operations, and local email behavior. It does
not define production process orchestration, the external HTTP contract, or browser realtime state handling.

## Resolution

[EPIC-00001](../../../epics/archive/00001-EPIC.md#approved-amendment--shared-react-account-adoption) already requires
Twelve-Factor mail configuration. Laravel's configured transport sends mail; local Mailpit is sufficient for
acceptance, not a production fallback or evidence of real inbox delivery. Use the configured HTTPS application
origin for credential links, never an untrusted request host. Preserve distinct deployment secrets, safe status and
operator diagnostics, and the approved [WF-001](WF-001-development-runtime-topology.md) Mailpit/Horizon boundaries.

### Reference and durable boundary

- The selected [AccessControl credential delivery contract](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/docs/credential-delivery.md)
  persists eligible invitation/reset work with its owning command. The worker claims and records its outcome in
  separate guarded transactions; decryption and transport happen outside the database transaction. Reuse the
  package's claims, generation checks, due time, retry and expiry. Do not layer a second retry policy over it.
- [Symfony's accepted delivery command](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/src/Adapter/Account/Console/DeliverAccountCredentialsCommand.php)
  reads bounded due and expired work, then calls the released delivery and expiry commands. It proves a recovery
  pattern with local Mailpit, not Laravel's Redis/Horizon, scheduler, or configured production transport.
- For Laravel, PostgreSQL owns committed work and safe status. Redis jobs carry only non-secret references or a
  bounded scan signal; never put raw grants, email payloads, or credentials on the queue. Horizon runs the work.
  A bounded scheduled recovery pass finds due or expired package work after a lost enqueue or interrupted worker.
  Use the package's claim checks even when the scheduler prevents overlapping launches. Do not add a second
  credential outbox or use logs, Horizon status, or queue acknowledgement as proof of delivery.
- A failed enqueue or provider call does not undo committed issuance. Report committed/uncertain status truthfully;
  recover the exact generation rather than reissuing an invitation. Avoid an exactly-once guarantee for SMTP.
  Feature and wider credential maintenance are separate from this first invitation/reset delivery boundary.

### Accepted: prompt jobs, Horizon workers, and minute cron

Dispatch async Commands and Events promptly to Laravel Queue. Invitation and password-reset **delivery** are async:
record their durable intent with the request, then signal the exact eligible work after commit. The HTTP request
never waits for the mail provider or for cron. Use Fight Common's released [Laravel messaging provider](https://github.com/johnnickell/fight-common/blob/v1.5.3/docs/messaging.md#laravel-queue-capability-provider)
and its queued envelopes where applicable; both job types request after-commit dispatch. Queue references to work,
not raw credentials or rendered messages. Keep synchronous request results, validation and Queries on their owning
paths. Prove that the real connection and dispatcher honor after-commit behavior.

- Use Redis for Laravel Queue and one always-running Horizon service to manage the initial queue and worker pool.
  Use the existing `default` queue for the first bounded async workload, one worker as the initial default,
  and configurable worker count as needed. Set Horizon `maxJobs=1`: each child waits for a job, processes it and
  exits, and Horizon replaces it. Do not also have `supervisord` manage the same worker children. This is the Laravel
  counterpart to the one-message workers in Fight CMS Legacy and Omphalos. Avoid a tight restart loop on an empty
  queue. Local operators use the already accepted Horizon host and access rule.
- Run `php artisan schedule:run` once per minute from a separate cron container. Use a bounded, non-overlapping
  recovery pass over due and expired PostgreSQL work. Schedule recovery as a backstop, not the normal first send.
  If Redis is down, durable work remains discoverable when scheduling/dispatch can resume. Alert on overdue work or
  a stuck queue without logging sensitive payloads. Handle manual recovery through the same package claim rules.
- Configure finite transport/job timeouts and a queue visibility timeout longer than the worker timeout. Distinguish
  queue/worker interruption from provider results. The queue must not insert its own provider retry schedule or
  resend outside the package's eligibility, expiry and lease rules. Keep bounded failure reporting and worker
  shutdown; qualify chosen timings and concurrency against the selected package at implementation.

Prove prompt delivery without waiting for cron, and force a missed enqueue or interrupted worker to show scheduled
recovery of the same generation. Verify that replayed references do not issue a new credential, rolled-back work is
never sent, and captured invitation/reset links complete the real journeys. Verify the configured production mail
transport without requiring inbox delivery. This is a planning decision; no Horizon, cron, queue or provider work
has been implemented or qualified here.

---
id: TICKET-00015
epic: EPIC-00001
title: Sign In, Recover an Account, and Manage Personal Sessions
status: done
blocked_by: TICKET-00010
---

# Sign In, Recover an Account, and Manage Personal Sessions

## Problem and outcome

An operator can invite the first administrator. That person can activate, sign in, resume a session, recover or
change a password, manage their own sessions, and sign out in the production-ready Laravel account workspace.
This is the first browser slice of [Agent OS TASK-00601](https://github.com/johnnickell/fight-agent-os/blob/a03dcfd71e1f6de6a3ed815c2d93b0e048eaccda/planning/tasks/00601-TASK.md),
not completion of the skeleton adoption.

## Scope

- Lock public `@fight-systems/react-foundation@0.4.1` and compatible React peers. Use its public runtime, type and
  style exports. Retain Vite and one package session owner. Laravel owns the brand, navigation, and host page.
  Serve browser pages through a bounded HTML catch-all and React in-page routing. Remove superseded Tailwind use
  only after replacing needed behavior; preserve unrelated routes and data.
- Use the approved `/api/v1` account transport with a safe current principal, deliberate public form and CSRF
  entries, cookie-backed continuity, password change/reset and own-session operations. Use production-capable
  HTTPS/origin, key and backing-service configuration. Keep credentials out of persisted browser state.
- Provide an explicit invitation-led operator bootstrap, activate through captured mail, and reuse durable
  package invitation/reset work. Queue promptly after commit; Horizon runs one job per worker process and minute
  cron recovers due work. Deployment configuration selects the Laravel mail transport. Keep private OpenAPI
  generation and permission-checked in-app Swagger within the approved host boundary; no public spec artifact.
- Exclude public registration, admin invitation management and catalog administration, inbound Agents/HMAC, wider realtime,
  real inbox verification, deployment, and a generic build or framework rewrite.

## Use cases and contracts

| Use case | Commands | Queries | Events | Expected effects |
| --- | --- | --- | --- | --- |
| Bootstrap and activate the first admin | Trusted CLI invitation and released activation service | Safe readiness or invitation status as admitted | Canonical committed invitation and activation facts | Persist authority and eligible delivery intent; redeem the one-use link explicitly |
| Sign in, resume, and sign out | Released authentication and session lifecycle services | Safe current-principal View | Existing package lifecycle facts where supplied | Rotate/retire credentials with no persistence of access tokens in the browser |
| Recover or change a password | Reset request and released password management service | No public account-existence query | Canonical committed reset/change facts | Capture eligible mail, redeem once, and retire affected sessions |
| Manage personal sessions | Revoke an admitted additional own session | Paged usable own-session Views | Released revocation fact | Exact owned session ends; current session is handled by logout |

## Validation and permissions

Require exact browser Origin/CSRF and trusted request-start authority under [WF-005](../../wayfinder/tickets/archive/WF-005-http-and-security-conventions.md).
Enforce separate own-session permissions, current-session protection, rate limits, and no account-existence leak in
reset acknowledgement. Acknowledge committed intent, not mail arrival; recover an exact eligible generation without
blind reissue or mutation replay. Keep secrets and captured links out of logs and public diagnostics.

## Acceptance and evidence

- [ ] A clean Laravel checkout resolves the pinned npm artifact, builds via public exports, and renders a branded,
      accessible workspace using shared controls and no remaining Tailwind behavior. Internal links retain the SPA
      document; direct links, reload and Back/Forward work. API errors, wrong methods and missing assets do not return
      the HTML shell. Activation and reset credentials are redeemed only after explicit user intent.
- [ ] Real browser/API and PostgreSQL evidence covers all scoped account journeys, session rotation/revocation,
      failed admission and safe recovery. Captured invitation/reset links complete the flows. Show timely normal
      delivery and recovery of committed work after missed enqueue or interruption, without duplicate issuance.
- [ ] Private OpenAPI is generated reproducibly and served only where allowed. Swagger uses current `READ_SWAGGER`;
      Try it out uses normal operation admission. Document setup, production configuration and verification limits.
- [ ] Run the current `./bin/build`, targeted browser/API and persistence checks, planning checks and diff checks;
      prove exact Unit-only owned-production coverage separately from combined-suite coverage. Retain independent
      Review and applicable QA. Reuse matching shared component evidence rather than rerunning its suite.

## Decisions and dependencies

Follows [TICKET-00010](00010-TICKET.md) and reuses its policy, PostgreSQL, and HTTP boundary. Apply
[WF-003](../../wayfinder/tickets/archive/WF-003-openapi-and-release-handshake.md), [WF-006](../../wayfinder/tickets/archive/WF-006-queues-scheduling-and-mail.md),
and [WF-008](../../wayfinder/tickets/archive/WF-008-portable-react-spa.md). Recheck provisional Composer versions and actual
Laravel middleware compatibility before execution. Symfony's earlier pack is behavior evidence, not target acceptance.

[TASK-00043](../../tasks/archive/00043-TASK.md) switched the operator procedure after independent Artisan parity.
[TASK-00050](../../tasks/archive/00050-TASK.md) carries the shared validation adoption for the existing account forms.

## TASKs

<!-- planning:children -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TASK-00018](../../tasks/archive/00018-TASK.md) | Bootstrap the First Admin and Deliver Their Invitation | done | [TICKET-00015](00015-TICKET.md) | [TASK-00017](../../tasks/archive/00017-TASK.md) |
| [TASK-00019](../../tasks/archive/00019-TASK.md) | Activate and Sign In to the Branded Laravel Workspace | done | [TICKET-00015](00015-TICKET.md) | [TASK-00018](../../tasks/archive/00018-TASK.md), [TASK-00030](../../tasks/archive/00030-TASK.md), [TASK-00032](../../tasks/archive/00032-TASK.md) |
| [TASK-00043](../../tasks/archive/00043-TASK.md) | Adopt atomic Super Admin bootstrap through Artisan | done | [TICKET-00015](00015-TICKET.md) | [TASK-00048](../../tasks/archive/00048-TASK.md) |
| [TASK-00050](../../tasks/archive/00050-TASK.md) | Use Fight Common for Laravel account input and form validation | done | [TICKET-00015](00015-TICKET.md) | [TASK-00043](../../tasks/archive/00043-TASK.md) |
| [TASK-00051](../../tasks/archive/00051-TASK.md) | Simplify first administrator setup to one Artisan command | done | [TICKET-00015](00015-TICKET.md) | [TASK-00043](../../tasks/archive/00043-TASK.md) |
<!-- /planning:children -->

## Progress

[TASK-00018](../../tasks/archive/00018-TASK.md) covers the independently accepted operator bootstrap, durable invitation
and recovery, and private HTTPS tools. [TASK-00019](../../tasks/archive/00019-TASK.md) covers the independently accepted
branded activation, sign-in, session restoration and logout slice. [TASK-00043](../../tasks/archive/00043-TASK.md) covers
the accepted atomic bootstrap. [TASK-00051](../../tasks/archive/00051-TASK.md) simplifies that command to an email
and confirmation while keeping uncertain restores closed to bootstrap. TASK-00050 completes validation adoption for the existing forms.
All tracked child TASKs are terminal. This rollup does not assert delivery of the remaining historical scope. [TASK-00020](https://github.com/johnnickell/project-laravel/blob/1f0534e7b0f3effc770ea5e0f97b7cd9c51dd2ca/planning/tasks/00020-TASK.md)
still needs the paired AccessControl password and own-session evidence. [TASK-00021](https://github.com/johnnickell/project-laravel/blob/1f0534e7b0f3effc770ea5e0f97b7cd9c51dd2ca/planning/tasks/00021-TASK.md) remains a distinct Laravel docs and
Swagger UI slice; it still needs the delivered TASK-00020 routes for its initial contract.

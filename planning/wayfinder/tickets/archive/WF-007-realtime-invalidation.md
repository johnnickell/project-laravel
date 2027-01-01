# Realtime invalidation

**Labels:** `wayfinder:grilling`, `area:realtime`, `area:security`
**Mode:** HITL
**Status:** Closed
**Gate:** Private event and subscription boundaries accepted; live hub qualification pending
**Map:** [Complete Laravel AccessControl API and SPA](../../archive/maps/complete-access-control-api-and-spa-map.md)
**Depends on:** [WF-001](WF-001-development-runtime-topology.md), [WF-005](WF-005-http-and-security-conventions.md), [WF-006](WF-006-queues-scheduling-and-mail.md)

## Question

How does Mercure securely notify authorized browsers of committed AccessControl changes while keeping HTTP
refetch authoritative and remaining correct across reconnects and credential renewal?

## Must decide

- Private topic taxonomy and names for self-service state and authorized administrative scopes, including
  subscription cardinality and tenant-independent information-leak boundaries.
- Server-side subscription authorization, JWT/refresh interaction, CSRF/Origin behavior, authorization revocation,
  and protection of Horizon/Mercure operational endpoints.
- Minimal invalidation event schemas, stable event names/versioning, affected-resource identifiers, correlation
  metadata, and explicit exclusion of authoritative sensitive state from broadcast payloads.
- Post-commit publication and retry semantics, ordering and duplicate tolerance, and the relationship to the
  queue/outbox decisions in WF-004 and WF-006.
- Client reconnect, missed-event, credential-expiry/renewal, subscription replacement, backoff, and offline
  behavior; every signal leads to an authoritative HTTP refetch rather than direct local mutation.
- Mercure hub/JWT composition and local proof without prematurely deciding production topology.

## Required evidence

- Authorization tests prove a user can subscribe only to permitted private channels and loses access after
  relevant revocation or policy change.
- Transaction tests prove rolled-back mutations never broadcast and committed events contain only the approved
  invalidation data.
- A two-browser journey proves an authorized mutation in one browser invalidates and refetches state in the
  other without treating the SSE event as source of truth.
- Reconnect journeys cover missed events, duplicate messages, expired credentials, single renewal, resubscribe,
  and authoritative reconciliation.

## References

- [Mercure](https://mercure.rocks/docs/mercure)

## Resolution boundary

This ticket settles Mercure private-topic authorization and invalidation semantics. It does not carry full resource
state over realtime, replace HTTP consistency, define production hub deployment, or add inbound Agent HMAC.

## Resolution

This is for the wider map. The [approved React adoption](../../../epics/archive/00001-EPIC.md#approved-amendment--shared-react-account-adoption)
works without Mercure; HTTP authorization, refetch and committed state do not depend on it. Keep the local same-origin
hub path selected in WF-001 for the wider runtime. Do not treat queue or credential-delivery status as a catalog feed.

### Reference limits

[Symfony WF-007](https://github.com/johnnickell/project-symfony/blob/develop/planning/wayfinder/tickets/WF-007-async-scheduling-realtime-contract.md)
approves separate private Users, Roles and Permissions topics, and narrowly scoped membership topics, with selected
existing domain-event payloads and HTTP refetch. The approved payloads include some User emails and record IDs on
permission-restricted topics. It requires actual hub expiry/reconnect qualification; it is a planning reference,
not runtime proof. The [accepted shared account integration](https://github.com/johnnickell/project-symfony/pull/40)
excluded broader realtime. [Agent OS TASK-00389](https://github.com/johnnickell/fight-agent-os/blob/develop/planning/tasks/00389-TASK.md)
is a separate planned Workflow stream, not accepted AccessControl catalog evidence. No verified external realtime
implementation is required to settle Laravel's boundary.

### Accepted direction: existing domain events on permission-scoped private topics

Follow the Symfony design rather than inventing generic catalog change strings. Publish only explicitly allowlisted
existing event and audience pairs after the transaction commits. Use the Common canonical event type and the exact
serialized payload, not the outer bus envelope or a truncated payload under the same event name. Check each field
against what everyone on that topic may read. A topic's permissions are enforced at subscription admission; the
message itself grants no permission.

Use the Symfony allowlist as the starting candidate set. The tagged `0.11.0` to `0.11.1` diff does not change the User,
Role, Permission or Managed Policy event source. Allow approved individual Users/Roles/Permissions events only on
private topics gated by the corresponding catalog read permission. Role–Permission membership requires both
`READ_ROLES` and `READ_PERMISSIONS`; User–Role membership requires both `READ_USERS` and `READ_ROLES`. No wildcard
or catalog-wide substitute with broader disclosure. The Laravel field/audience review must particularly account
for actor IDs, invitation metadata/email, and session record IDs in the Symfony list. A candidate whose complete
payload doesn't fit an approved audience stays unpublished. No raw Managed Policy plan, login, credential, delivery,
or audit feed; don't invent a standalone Permission lifecycle event when the release supplies none.

The first realtime UI uses the payload to identify affected data, then refetches through its ordinary authorized
HTTP path. It never updates protected authority from an event or imports Symfony client source. Reconnect refetches
authoritative state even if the stream lost or duplicated an event.

### Accepted: existing subscriptions expire with the access token

Match the private subscription token's expiry to the access JWT used to obtain it, at most that token's remaining
lifetime. After permission loss, an already-open stream may receive allowlisted messages until expiry; the next HTTP
request and any new or renewed subscription must check current permissions. The server does not promise immediate
termination on permission loss. Before enabling publication, prove that the actual hub closes already-open streams
by expiry. If that bound cannot be proved, keep payload publication disabled.

Use the same-origin local hub path `/.well-known/mercure` with a separate hub key and exact topic scope. Do not
reuse the API access token as the hub credential or put secrets in URLs, logs, or persistent browser storage.
Keep publisher access private. Renew only through the current authenticated context; retire old listeners on
logout, identity change, terminal denial or credential replacement. Use bounded reconnect backoff and an
authorized refetch to reconcile gaps or duplicates; avoid a second authority store or business-mutation replay.

Publication is best-effort and after commit. Loss or duplication changes timeliness, not the source of truth.
Do not make a successful database write depend on hub readiness or add a separate durable event queue just for UI
refetch. If delivery is unavailable, report that honestly and retain ordinary authorized reads.

For the first wider realtime proof, qualify one explicit event/audience pair, such as `CustomRoleRenamed` for
`READ_ROLES`, after its full payload passes Laravel's field and audience review. Show authorized two-browser
refetch, denied subscription, cutoff of an open stream, and reconnect after a missed or duplicate event. Do not
turn this into a dependency of the first account adoption. These checks remain unrun.

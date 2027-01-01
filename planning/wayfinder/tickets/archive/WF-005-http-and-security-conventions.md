# HTTP and security conventions

**Labels:** `wayfinder:grilling`, `area:security`, `area:http`
**Mode:** HITL
**Status:** Closed
**Gate:** HTTP and admission boundaries accepted; first journey verified in TASK-00017
**Map:** [Complete Laravel AccessControl API and SPA](../../archive/maps/complete-access-control-api-and-spa-map.md)
**Depends on:** [WF-002](WF-002-access-control-capability-inventory.md), [WF-003](WF-003-openapi-and-release-handshake.md), [WF-004](WF-004-persistence-and-transaction-model.md)

## Question

What Laravel-native HTTP and security composition implements the approved AccessControl capabilities with
consistent authentication, authorization, validation, CQRS dispatch, and JSend responses?

## Must decide

- JWT issuer/audience/subject and authorization claims, signing and verification key configuration, access
  lifetime, clock skew, revocation checks, and the boundary between JWT identity and authoritative state.
- Refresh transport and rotation, cookie attributes where used, CSRF and Origin policy, logout/revocation, reuse
  response, and behavior when credentials expire or policy changes mid-session.
- Global and route middleware ordering for trusted proxies/hosts, CORS/Origin, content negotiation, request IDs,
  authentication, throttling, validation, authorization, transaction scope, and exception handling.
- Named `/api/v1` routes matching the published shared account contract and container-resolved single-action handlers. Each operation pairs an
  Action with its named Responder, including `InvitePendingUserAction` → `InvitePendingUserResponder`.
  The serving route explicitly registers `[Action::class, 'handle']`, not an implicit `__invoke()`;
  `handle()` translates validated input for package commands/queries and the paired `respond()` owns HTTP presentation.
- Form Request or equivalent validation conventions, authorization policy/gate boundaries, resource lookup
  order that avoids information leaks, idempotency where required, and conflict semantics.
- Central exception-to-JSend mapping for validation, unauthenticated, forbidden, missing resource, conflict,
  throttling, unavailable dependency, and unexpected failure responses, including safe logging/correlation.
- Which browser requests use bearer credentials versus protected cookies, and how the choice composes with the
  SPA bootstrap and refresh flow.
- Short-lived access tokens remain in client memory; rotating refresh credentials remain in Secure, HttpOnly
  cookies; cookie-backed operations require CSRF/Origin defenses; reuse, revocation, expiry, and concurrent rotation
  fail closed; authentication is rate-limited and secret-bearing logs are forbidden.

## Required evidence

- HTTP tests cover every operation's success envelope plus validation, authentication, authorization, conflict,
  missing-resource, throttling where applicable, and sanitized unexpected-failure behavior.
- Security tests prove JWT claim enforcement, expiry, revocation, refresh rotation/reuse response, CSRF and
  Origin policy, route-level authorization, local dashboard/spec restrictions, and information-leak resistance.
- Structural or behavior-focused checks enforce one named Action/Responder pair per operation without testing
  route/configuration text as an end in itself.
- The design maps each operation to its CQRS command/query, persistence transaction, audit result, and
  post-commit side effects.

## References

- [Laravel controllers and route registration](https://laravel.com/docs/13.x/controllers)

## Resolution boundary

This ticket settles inbound HTTP and browser security composition. Inbound Agent HMAC authentication, MCP,
worker retry policy, realtime channel mechanics, and production dashboard authorization remain outside it.

## Resolution

The published React package fixes the shared same-origin `/api/v1` paths. Use the
[accepted Symfony route source](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/config/routes.php)
for the shared account wire, not its local-only exposure or framework components. [WF-003](WF-003-openapi-and-release-handshake.md)
owns the wire document. [WF-004](WF-004-persistence-and-transaction-model.md) fixes request-start permission admission:
removal after admission does not cancel that request; the next request reads live authority and denies. Keep package
mutation checks and never serialize application permission checks with a request-wide catalog guard.

### Reference boundaries to preserve

- Symfony issues a 15-minute access token and uses the Common JWT encoder/decoder. Its
  [bearer adapter](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/src/Adapter/Account/Http/BearerAuthenticationContext.php)
  checks access type, subject, session, authentication version and strict times. This is identity, not permissions.
  Laravel's installed JWT primitives are not wired as browser admission. Use an explicit verification algorithm and
  distinct per-deploy signing material; never treat role or permission claims, a route, or browser state as authority.
- Keep bearer access in browser memory and refresh credentials in a host-only Secure, HttpOnly, SameSite=Strict
  cookie scoped to `/api/v1/auth`, following the [reference cookie behavior](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/src/Adapter/Account/Http/AccountCookies.php).
  Use same-origin HTTPS, exact Origin and nonce-bound `X-CSRF-Proof` for cookie mutations, and same-origin Fetch
  Metadata when present. Keep rotation conflict distinct from terminal replay/revocation; do not replay business
  mutations automatically. Match the released session service's idle/absolute deadlines and remember-me behavior.
- Use the [released Laravel Permission middleware](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/docs/laravel-permission-admission.md)
  on the actual serving routes with explicit access classification and trusted request-scoped authority. Fail closed
  for unbound routes. Verify effective middleware priority before protected binding, validation and dispatch;
  installation alone is not integration. Reuse one application policy for alternate callers and keep target checks
  separate from the presence of a Permission. Do not treat a post-binding check as proof of early denial.
- Keep trusted host/proxy configuration, safe correlation, and centralized no-store JSON/JSend handling around the
  API. Register each serving route as `[Action::class, 'handle']`. The named Action's `handle()` translates input
  and invokes the existing package boundary; the paired named Responder's `respond()` owns HTTP presentation.
  Verify exact client-consumed headers, safe 401/403/409 behavior, and handling of an uncertain committed result.

### Accepted: signing key rotation

Follow [Agent OS's access-token design](https://github.com/johnnickell/fight-agent-os/blob/develop/docs/engineering/ACCESS_TOKENS.md)
for deployment-configured HS256, a fixed issuer/audience and a 15-minute token lifetime. Sign only with the active
key. During planned rotation, allow one previous verification-only key for tokens issued before retirement and only
until the end of their original validity window. Remove a compromised key immediately. Keep keys independent by
deploy and purpose, reject invalid configuration and claims, and never derive permission from the token. This is an
operational contract, not an instruction to import Agent OS code or configuration names.

### Accepted first protected HTTP journey

[TICKET-00008](../../../tickets/archive/00008-TICKET.md), [TICKET-00009](../../../tickets/archive/00009-TICKET.md), and
[TICKET-00010](../../../tickets/archive/00010-TICKET.md) use the approved first proof: list and revoke another User's sessions: `GET /api/v1/users/{userId}/sessions` and
`DELETE /api/v1/users/{userId}/sessions/{sessionId}`. This follows the [Symfony reference](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/scripts/account-openapi-contract.php)
and extends [WF-004](WF-004-persistence-and-transaction-model.md)'s disposable proof into a real application boundary.

Use a trusted authenticated actor, separate `READ_SESSIONS` and `DELETE_SESSIONS` admission, exact other-user target
checks and an independently gated self-service boundary. Return a safe paged session View; require a reason for
admin revocation, retain it only in restricted audit, and commit audit and revocation together before the success
response/event. Prove a new request after permission loss is denied, and refuse a wrong-owner or stale session
without leaking its existence or changing state. The application boundary is also exercised outside HTTP with
trusted actor context, not a test-only production route. Do not require mail or new public registration for this
first protected slice. Invitation issuance/recovery remains a separate delivery proof.

[TASK-00017](../../../tasks/archive/00017-TASK.md#accepted-implementation-checkpoint) records independent Review and QA
for the first serving journey. This does not qualify the wider cookie, sign-in, refresh or account flows.

### Full skeleton acceptance remains required

The session list/revoke pair is the first foundation proof, not the finish line or permission to omit routes. Adoption
under [EPIC-00001](../../../epics/archive/00001-EPIC.md#approved-amendment--shared-react-account-adoption) must still deliver
and qualify every scoped journey: sign-in and current principal; invitation issuance, correction, retry and
activation; password reset/change; refresh, logout and self/admin session management; and Users, custom Roles and
read-only Permissions administration, including Role assignments and permission grants/revokes. Retain the published
client's settings and paginated list behavior without Access Control search. Wider WF-002 capabilities remain
separate from the first adoption.

Use a dedicated Laravel API pipeline for this contract, not parallel Laravel session-cookie authority. Resolve the
trusted host/proxy and same-origin transport at the edge, establish safe correlation/error handling, then use
explicit route admission with fresh trusted authority before protected binding, detailed validation and dispatch.
Apply operation-specific throttling. CSRF bootstrap and public-safe form schemas are deliberately public; login,
activation, refresh, logout and reset use the defined browser proof/cookie rules. `/me` and password change use the
current bearer, and protected account/admin operations use the exact operation and target permissions. Rebuild
permission bindings from the actual serving routes; do not enable an unqualified compiled route-cache path.

Use [the accepted Symfony operation contract](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/scripts/account-openapi-contract.php)
and the published client to check the shared operation permissions, fields, headers, success status and safe error
shape. Use one Common-backed safe exception boundary with Laravel-owned response mapping. Distinguish invalid input,
missing authority, denied scope, deliberate absence, stale or conflicting state, throttling, and unconfirmed or
unavailable outcomes. Keep `WWW-Authenticate` on applicable 401s and safe retry information on applicable 429s.
Preserve committed outcome reconciliation rather than returning a misleading success or encouraging blind retry.
Verify these on actual requests through the owning Kernel and PostgreSQL integration; no source, dependencies,
route or runtime qualification follows from closing this decision.

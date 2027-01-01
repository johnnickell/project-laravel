# Account workspace

An invited User opens the HTTPS `/activate` link and submits a new password to redeem it. The page removes the
fragment on startup and does not send an activation request until the User submits. A later invitation fragment
in the same document clears the mounted form without replacing its credential; open the new invitation in a new
tab. Confirmed activation clears the password and invitation and offers Continue to the workspace, where the
shared session owner restores the ordinary session before showing account data. A User with an active account can also sign in from `/login` and reach `/workspace` and `/account`.
The React host owns navigation; the published React Foundation account package owns session restoration, volatile
access credentials and the current principal. Laravel checks current authority on every protected request.

## Planned AccessControl baseline

[AccessControl TASK-00263](https://github.com/johnnickell/fight-access-control/blob/develop/planning/tasks/00263-TASK.md)
does not change today's workspace flow. The unpublished `planning/starter-api-and-adapters.md` draft keeps native
Laravel routes, typed validation, middleware, service providers and Eloquent while moving shared account behavior
into AccessControl. For future adoption, bodyless refresh and logout with an exact trusted Origin check supersede
JSON requests and separate CSRF proof for those operations only. Current clients still follow the contract below.
The unpublished `planning/permission-matrix.md` draft replaces the two session Permission seed paths with one fixed
ID per shared definition without silently rewriting installed authority.
The [operator runbook](FIRST_ADMIN_INVITATION.md) describes the current Artisan bootstrap and invitation recovery.

## How an invitation becomes an admitted session

Existing implementation at `ce5ad2df1926d181497a8e87229934c0b9b7d00f`. Arrows are runtime requests or
results, read from top to bottom. The Laravel host owns navigation and the serving boundary; the published
React Foundation package owns browser session state, and AccessControl owns activation and session operations.

```mermaid
sequenceDiagram
    actor User
    participant Browser as Laravel workspace and React Foundation
    participant API as Laravel account routes
    participant Access as AccessControl services and Laravel PostgreSQL adapters
    User->>Browser: Open invitation, remove fragment without redeeming
    User->>Browser: Submit activation explicitly
    Browser->>API: Get form rules and CSRF proof before activation POST
    API->>Access: Admit browser proof, activate invited User
    Access-->>API: Commit grant consumption and issue session
    API-->>Browser: Confirm activation and set scoped refresh cookie
    User->>Browser: Continue in the same document, or reload later
    Browser->>API: Restore once with refresh cookie and CSRF proof
    API->>Access: Rotate refresh authority
    API-->>Browser: Rotated cookie and in-memory bearer
    Browser->>API: Read current principal with bearer
    API->>Access: Check live User, session and grants
    API-->>Browser: Safe principal view on admission, denial otherwise
    User->>Browser: Sign out
    Browser->>API: Clear local access and request logout
    API->>Access: Attempt retirement if credential supplied
    alt Retired or no credential supplied
        API-->>Browser: Clear cookies and confirm sign-out
    else Refused credential
        API-->>Browser: Clear cookies, sign-out not confirmed
    end
```

| Step | Source trace |
| --- | --- |
| Capture, explicit submit and Continue | [`workspace.tsx`](../../client/src/js/workspace.tsx) takes the fragment into memory and gives it to `ActivationJourney`. Continue enters the same document's account routes. |
| Activate and restore | [`routes/api.php`](../../routes/api.php) binds `AccountFormAction`, `CsrfBootstrapAction`, `ActivateInvitationAction` and `RefreshAction`. [`AccountTransport`](../../app/Adapter/Http/Authentication/Api/V1/AccountTransport.php) checks browser proof. [`AccountServiceProvider`](../../app/Adapter/Providers/AccountServiceProvider.php) wires the released operations to Laravel persistence. |
| Live admission | The `me` route runs `PermissionMiddleware` with `BearerAuthentication` and AccessControl's `CurrentPrincipalProvider`; [`CurrentPrincipalAction`](../../app/Adapter/Http/Action/Api/V1/Me/CurrentPrincipalAction.php) projects an admitted, active identity. A cookie alone never admits this read. |
| Retire or warn | [`LogoutAction`](../../app/Adapter/Http/Action/Api/V1/Auth/LogoutAction.php) and [`SessionResponse`](../../app/Adapter/Http/Responder/Api/V1/Auth/SessionResponse.php) distinguish retirement from refusal. `SessionView` renders the package's unconfirmed notice rather than claiming the server retired the session. |

This source trace shows a successful activation and restoration, then the distinct logout outcomes. It omits
separate password sign-in, invitation delivery, expired or competing refresh, transport failures, and later
recovery, private docs and administration. It is not a deployment or a runtime test result.

## Configure the serving boundary

- Set `APP_URL` to the exact public HTTPS origin, including a non-default port if used. Do not append a slash or
  path. Terminate HTTPS at a trusted edge, allow only the configured host, and do not expose PHP-FPM. Pass the
  validated HTTPS scheme, Host and peer address through trusted server metadata. Strip untrusted forwarded and
  method-override headers at the edge. Do not enable cross-origin access or a blanket trusted-proxy setting.
  The [private local HTTPS gateway](LOCAL_TOOLING.md#private-browser-tools) provides this boundary for development;
  the plain HTTP development port still serves the homepage, but cannot be used for account operations.
- Set `FIGHT_ACCESS_ISSUER`, `FIGHT_ACCESS_AUDIENCE` and `FIGHT_ACCESS_ACTIVE_KEY`. The issuer is a fixed HTTPS
  identifier and the audience is fixed for this API. The active key is 32–64 random bytes encoded as lowercase
  hex. Signing and verification pin HS256. During planned rotation set `FIGHT_ACCESS_PREVIOUS_KEY` and its
  `FIGHT_ACCESS_LAST_ISSUED_AT` Unix second; retain it only as a verifier during the original 15-minute lifetime.
  Remove compromised keys immediately. Do not reuse keys across installs, environments, or credential purposes.
- Set `FIGHT_ACCOUNT_CSRF_KEY` to an independent 32–64 random bytes in lowercase hex. Inject the settings privately
  via deployment configuration. For the selected local checkout use its ignored `.env`; do not commit it, copy
  it between checkouts or include it in evidence. Do not print environment values to diagnose admission failures.
- Use the PostgreSQL account store, the shared Redis cache for rate limits (`CACHE_STORE=redis`), and the
  [configured private SMTP transport](FIRST_ADMIN_INVITATION.md). Do not clear rate-limit keys or reissue a link
  to mask a failed or unconfirmed operation. Apply migrations explicitly to the intended PostgreSQL database.
  Do not compile Laravel route caches: permission declarations bind to the actual serving Route objects at boot.
- Serve the Vite manifest and hashed assets under `public/build/`. Send missing assets and operational requests
  through their own behavior, not through a blanket proxy fallback to the SPA. In Laravel, eligible unknown HTML
  routes render a client not-found view; an HTTP 200 shell for such paths is expected.

## Package the form rules

The login and invitation activation Actions declare their rules once. Startup and `./bin/build` export the
public rules to `resources/validations/` using Fight Common. Package that generated directory alongside the
application and keep the document root at `public/`. The build checks the copied files against the Actions
using production dependencies. Laravel reads the files; it does not generate browser rules during requests.

### How declared rules reach the browser and gate submissions

Existing implementation at `5f5c0beb1772e09551ba3e6d7603b972a26bd2cf`. Solid arrows show data flow;
the package export and request-time validation are separate paths.

```mermaid
flowchart TD
    A["Laravel Actions: declared validation"] -->|public rules| E["Common ValidationExporter at build time"]
    E -->|write or check| F["Packaged JSON under resources/validations"]
    F -->|read| R["Laravel AccountFormResponder: public schema"]
    Q["Admitted matching request"] -->|decode once| D["Common JsonObjectDecoder"]
    D -->|validate once against matched Action| V["Common ValidationService"]
    V -->|rejected input| X["Laravel: published field errors or generic failure"]
    V -->|validated data| Y["Laravel Action dispatch"]
```

| Path | Source trace |
| --- | --- |
| Declare → export → package | [`LoginAction`](../../app/Adapter/Http/Action/Api/V1/Auth/LoginAction.php) and [`ActivateInvitationAction`](../../app/Adapter/Http/Action/Api/V1/Auth/ActivateInvitationAction.php) declare `#[Validation]`. [`form-validations.php`](../../scripts/form-validations.php) discovers route Actions and calls Common's `export()` or `check()`. |
| Packaged file → schema | [`AccountFormResponder::respond()`](../../app/Adapter/Http/Responder/Api/V1/Validations/AccountFormResponder.php) reads the named local JSON through Laravel File. Only login and activation are exported. |
| Admitted request → error or dispatch | [`ValidateInput::handle()`](../../app/Adapter/Http/Middleware/Api/V1/ValidateInput.php) selects the matched Action and calls `validateDeclared()` on decoded input. [`AccountTransport::object()`](../../app/Adapter/Http/Authentication/Api/V1/AccountTransport.php) handles browser admission and Common decoding; Laravel keeps attempt limits. `AccountFormResponder::failure()` limits field feedback to the packaged public messages; only validated data reaches the Action. |

This source trace omits admission internals, separate query parsing, and downstream AccessControl and session
operations. It does not depict deployment or measure runtime behavior.

## Request and session contract

```text
React (one live account session owner)
    GET /api/v1/auth/csrf       -> nonce cookie + short-lived proof
    GET /api/v1/validations/*  -> public login/activation field rules only
    POST /api/v1/auth/{activate,login,refresh,logout}
        -> exact Origin, JSON, matching nonce/proof, same-origin Fetch Metadata when present
        -> declared Action input rules -> Laravel Action -> published AccessControl service -> PostgreSQL commit
        <- paired Responder: access token and refresh cookie, or a safe outcome
    GET /api/v1/me with bearer -> live User, session, Roles and Permissions -> safe identity View
```

Both account cookies are host-only, `Secure`, `HttpOnly`, `SameSite=Strict`, and scoped to `/api/v1/auth`.
Access tokens last 15 minutes in memory. Ordinary sessions use a browser-session cookie with one day idle and
two days absolute server authority. Explicit remembered login uses 30 days idle and one year absolute; the
cookie does not extend that deadline. Refresh rotates once and preserves absolute expiry. Recent competing
rotation is a `409` and does not clear the current cookie. Terminal stale or revoked authority refuses access.
Logout clears both cookies. It confirms success when no refresh credential was supplied or the current session
was retired. A refused credential returns a generic `401` without using rotation history as logout authority.
The browser clears local access and warns if the server did not confirm sign-out.

The API sends JSON/JSend with `Cache-Control: no-store` on account responses and a server-generated correlation
ID. A stale or missing bearer is `401` with `WWW-Authenticate: Bearer`. A failed origin or proof is `403`.
Invalid input is `400`. Only messages published in the form schema can appear as field feedback; other input
failures keep the generic response. Unknown forms are `404`; throttled endpoints send `429` and `Retry-After`.
Use the correlation ID without copying request bodies, tokens, proof values, cookies, invitation links or other
private payloads. Request handling does not enable public registration, recovery, or administration screens.

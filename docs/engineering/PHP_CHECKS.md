# Check maintained PHP

Use `./bin/build` from the selected checkout for the [applicable local gate](LOCAL_TOOLING.md#select-verification).
Maintained PHP changes select the application gate, which prepares locked dependencies on a cache miss. For a focused check before the gate on a clean checkout,
first run `./bin/composer install --no-interaction --prefer-dist --no-progress`. With the checkout's build image
and `vendor/` already prepared, run these from the same checkout; no running application stack is needed:

```sh
php_check() {
    ./bin/runtime docker run --rm --user "$(id -u):$(id -g)" --env HOME=/tmp \
        --volume "$PWD:/app" --workdir /app "$(./bin/runtime image-name build)" php "$@"
}
php_check vendor/bin/pint --test . scripts/artisan
php_check vendor/bin/phpcs
php_check vendor/bin/deptrac analyse --config-file=deptrac.php --fail-on-uncovered --report-uncovered --no-cache
php_check vendor/bin/deptrac debug:unassigned --config-file=deptrac.php --no-cache --no-ansi
php_check vendor/bin/deptrac debug:layer Adapter --config-file=deptrac.php --no-cache --no-ansi
```

| Check | Source and expected result |
| --- | --- |
| Pint and PHPCS | Maintained `.php` files across the checkout, including Laravel scaffolding, configuration, providers, routes, public PHP, migrations, tests and tools, plus the explicit extensionless `scripts/artisan`. Both must exit 0. `vendor/`, Git metadata, `node_modules/`, local scratch/caches and regenerated output are not source. Blade templates use Blade syntax; review PHP expressions in `resources/views/home.blade.php` separately. |
| Deptrac | Class-like dependencies reported by Deptrac from `app/` (`App\` in Composer). No vendor, tests, migrations, bootstrap or route files are scanned as production source; review their composition separately. Analysis must exit 0 with no violations or uncovered dependencies. `debug:unassigned` must print `There are no unassigned tokens.` The Adapter layer must include both `App\Adapter\Providers` service providers. |
| Coverage | `./bin/coverage` runs the existing exact 100% gate over all `app/`, with no exclusions inside it, using PCOV and all configured suites (`Unit`, `Integration`, `Feature`). This does not establish Unit-only coverage or exercise the opt-in PostgreSQL suite. Use the separate check below for Unit-only evidence. |

[Pint](../../pint.json) is the formatter; [PHPCS](../../phpcs.xml) checks the locked Fight Common standard. Pint
leaves Fight spacing, property groups, anonymous-class formatting, docblock tag separation and trailing commas
to PHPCS. PHPCS checks strict types, aligned array arrows and no trailing commas in arrays, calls or parameter
lists. To fix one file, run `php_check vendor/bin/pint config/fight.php` then
`php_check vendor/bin/phpcbf config/fight.php`. Inspect changes and rerun both read-only checks on that path.
For convergence, run both fixers again and confirm the file bytes do not change. PHPCBF is an optional fixer,
not the gate; read its fix summary and use PHPCS to confirm the result. It may require a manual correction, such as splitting a
multiline fixture array to one pair per line before aligning it.

For a harmless formatting probe in a disposable checkout, add a trailing comma after the provider class
in `bootstrap/providers.php`. PHPCS should report a trailing array comma even if Pint passes. Restore the file
and recheck; do not commit probes. For an architecture probe, add an interface under `app/Application/` in
namespace `App\Application` with a method returning `\Psr\Log\LoggerInterface`. Analysis should accept it;
changing just the return type to `\Psr\Log\LogLevel` should fail. Delete the probe and repeat the clean check.

## Where owned classes live

Use Laravel roles under `App\Adapter` and bounded contexts under `App\Application` and `App\Domain`.
Keep Laravel container and framework composition in `App\Adapter\Providers`; Deptrac checks it as Adapter.

- HTTP Actions, Responders and middleware use `App\Adapter\Http\{Action,Responder,Middleware}\{Api,Mcp,Web}`.
  Add the version when the surface has one, then the static URL groups in order. Skip route parameters.
  `DELETE /api/v1/users/{userId}/sessions/{sessionId}` maps to
  [`Action/Api/V1/Users/Sessions/RevokeAdminSessionAction.php`](../../app/Adapter/Http/Action/Api/V1/Users/Sessions/RevokeAdminSessionAction.php).
  The [list Action](../../app/Adapter/Http/Action/Api/V1/Users/Sessions/ListAdminSessionsAction.php) shares that group;
  the [list](../../app/Adapter/Http/Responder/Api/V1/Users/Sessions/ListAdminSessionsResponder.php) and
  [revoke](../../app/Adapter/Http/Responder/Api/V1/Users/Sessions/RevokeAdminSessionResponder.php) Responders mirror it under `Responder`.
  `Mcp` here means HTTP-facing MCP only; there is no MCP entry today.
- Put middleware at the narrowest scope it serves, not in each endpoint's folder. `ApiTransport` is registered
  globally but acts only on `/api/v1/*`, so it lives in `Middleware/Api/V1`. Both session Actions use
  `AdminSessionRequestAdmission` and `ValidateAdminSessionInput` in `Middleware/Api/V1/Users/Sessions`.
  Between admission and typed mapping, shared `Middleware/Api/V1/ValidateInput` enforces each Action's
  `#[Validation]` rules on its selected input source. `Http/Authentication/Api/V1` holds the bearer identity
  provider, not Laravel middleware. `Http/Input/Api/V1/Users/Sessions` holds the typed input mapper.
  `Http/Error` contains the globally bound failure presentation and redacted diagnostics. The public Blade
  homepage is registered in `routes/web.php`; it does not need an API-style Action or Responder.
- Eloquent records live in [`Adapter/Models`](../../app/Adapter/Models) and repository implementations live in
  [`Adapter/Persistence/Repository`](../../app/Adapter/Persistence/Repository). Rebuild domain objects through
  the package contracts. Keep Eloquent models, paginator types and row shapes inside Adapter. Explain why
  each raw SQL exception is needed. The unused `App\Models\User` auth fallback is Laravel configuration,
  not an owned model or part of admin-session authentication.
- Application uses bounded context, responsibility, then aggregate, such as
  `App\Application\AccessControl\Admission\RefreshSession`. Domain groups the aggregate, typed identity,
  values, repository port and messages under the owning bounded context. There is no owned Domain aggregate
  yet. Composer packages keep ownership of their published contracts.

## Messages and handlers

Use names that describe the responsibility (`$connection`, `$permissionRepository`, `$commandMessage`), not
accidental abbreviations. Keep conventional terms such as `$id` and `$url`, and honor published parameter
names when named callers depend on them.

- Commands request change. At entry to an owned handler, extract the typed command from `payload()` and
  use its accessors before the operation `try` block. Report failure exactly once using the supported
  `CommandFailedEvent` and rethrow the original failure even if reporting fails. Required audit belongs in
  the transaction; dispatch the success event after commit. A post-commit exception does not imply rollback.
- Queries return typed Views from domain data. At entry extract the typed query from `payload()`. Do not
  add a catch unless the query owns a specific recovery or translation behavior.
- Subscribers extract the typed event from `payload()` at the start of their named subscriber method.
  Keep subscriptions and effects separate from dispatch. The invitation worker decorator is a transport
  boundary: it forwards the package envelope unchanged and sanitizes worker errors, while the published
  handlers own typed extraction and failure reporting.
- Unit-test each owned message, including accessors, validation, defaults and meaningful conversions.
  For serializable messages, encode to JSON and reconstruct with the supported decoder. Assert expected
  JSON keys and values separately from round-trip equality. Do not serialize sensitive synchronous inputs.

The [locked Common and AccessControl versions](../../CONTEXT.md) supply the routed buses, message envelopes,
subscriber contract and failure event. `execute()` and `fetch()` build in-process envelopes; neither needs
JSON. `CommandFailedEvent` can hold its original Command, so do not forward, serialize or log it. Laravel
owns no first-party Command, Query or Event payload in this slice; the two admin actions dispatch the
published AccessControl types through the application buses.

## Boundary review

[Deptrac](../../deptrac.php) enforces dependency directions, not domain design or correct behavior. Domain may
use itself, Fight Common, AccessControl Domain and PHP internals. Application may also use its own Application
code, AccessControl Application and installed PSR interfaces (from Composer's optimized class map). A PSR
namespace alone is not an interface. Adapter may also use its own Adapter code, AccessControl Adapter, Laravel
and required third-party classes. Providers compose these layers from Adapter; Domain and Application cannot depend on them.
Composer packages keep ownership of their published Domain/Application contracts.

Record a disposition for each applicable rule: **aligned**, **gap**, **scoped exception** or **unverified**.
Use the following starting points; inspect the affected file and its tests rather than inferring a result from a
clean tool run.

| Rule | Current disposition and review step |
| --- | --- |
| Fight style and local exceptions | **Aligned** for the enforced formatting subset. **Scoped exceptions:** snake-case methods in `tests/`; `public/index.php` and `scripts/artisan` both define the start constant and boot Laravel. **Gap:** the 120-column limit and required class/method docblocks are not enforced here. |
| SOLID, DDD, CQRS and hexagonal ownership | Follow an admin Action through Application admission and the configured bus to the package handler, then follow its repository port back to the Laravel adapter. Inspect the safe View separately from the Eloquent record. |
| Encapsulation, explicit injection, and helpers | Check the private readonly collaborators in the admin Actions. **Scoped exception:** Eloquent records use Laravel property visibility and casting. Do not expose them as domain values. Import namespaced Fight helpers with `use function`. |
| Permission, dispatch, and typed create ID | Keep separate list and revoke grants. Prove admission precedes dispatch and consumes one scope. For ordinary creates, generate the typed ID at entry. The first-admin CLI uses an explicit trusted operator and eligibility check, not an existing administrator grant. |
| HTTP route, permission, input and response | **Scoped exception:** `routes/web.php` registers the public Blade homepage, not a CQRS API Action. **Aligned** for the two [TASK-00017](../../planning/tasks/00017-TASK.md) routes and their named responders. For API changes, inspect OpenAPI operation metadata, adapter validation, the actual route `[Action::class, 'handle']` and named Responder `respond()`. Check `RequiresPermission`, live route admission before protected binding/validation, and denial/dispatch behavior in real Kernel requests. On the selected prepared runtime, `./bin/artisan route:list --path=api/v1 -vv` should show each `Action@handle` and its middleware; it is not a substitute for request tests. |
| Unit-only lines and suite balance | **Gap:** the canonical gate does not enforce a separate Unit-only result. Measure Unit alone using all `app/` source, including unexecuted files. Use the [test quality guidance](../../planning/agents/domain.md#test-quality-and-suite-balance) for classification and suite balance. |
| PHP for scripts | **Aligned** for `scripts/artisan`, `scripts/production-autoload-check.php` and `./bin/build`'s managed host adapter. **Gap:** `scripts/local_tooling/` still owns Python lifecycle paths. The successor gate has its own [requirements](../../planning/tickets/00007-TICKET.md); do not replace the scripts or alter runtime selection in a formatting repair. |

For separate PCOV Unit evidence, run `./bin/coverage --testsuite=Unit --coverage-clover var/cache/phpunit/unit.xml`.
Use its Clover report for covered/total executable statements per class and overall; a nonzero exit with less
than 100% reports a gap, not a passing gate. Check the report includes all `app/` classes and report any
missing denominator rather than assuming it is covered. Keep real Integration and Functional results separate.

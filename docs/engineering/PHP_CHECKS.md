# Check maintained PHP

Run `./bin/build` from the selected checkout for the required local gate. It prepares locked dependencies on a
cache miss; see [local tooling](LOCAL_TOOLING.md). For a focused check before the gate on a clean checkout,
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
php_check vendor/bin/deptrac debug:layer Composition --config-file=deptrac.php --no-cache --no-ansi
```

| Check | Source and expected result |
| --- | --- |
| Pint and PHPCS | Maintained `.php` files across the checkout, including Laravel scaffolding, configuration, providers, routes, public PHP, migrations, tests and tools, plus the explicit extensionless `scripts/artisan`. Both must exit 0. `vendor/`, Git metadata, `node_modules/`, local scratch/caches and regenerated output are not source. Blade templates use Blade syntax; review PHP expressions in `resources/views/home.blade.php` separately. |
| Deptrac | Class-like dependencies reported by Deptrac from `app/` (`App\` in Composer). No vendor, tests, migrations, bootstrap or route files are scanned as production source; review their composition separately. Analysis must exit 0 with no violations or uncovered dependencies. `debug:unassigned` must print `There are no unassigned tokens.` The Composition layer must include `App\Providers\FightServiceProvider`. |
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
Keep Laravel container and framework composition in `App\Providers`; Deptrac checks it as a separate layer.

- HTTP Actions, Responders and middleware use `App\Adapter\Http\{Action,Responder,Middleware}\{Api,Mcp,Web}`.
  Add the version when the surface has one, then the static URL groups in order. Skip route parameters.
  `DELETE /api/v1/users/{userId}/sessions/{sessionId}` maps to
  [`Action/Api/V1/Users/Sessions/RevokeAdminSessionAction.php`](../../app/Adapter/Http/Action/Api/V1/Users/Sessions/RevokeAdminSessionAction.php).
  The [list Action](../../app/Adapter/Http/Action/Api/V1/Users/Sessions/ListAdminSessionsAction.php) shares that group;
  the [list](../../app/Adapter/Http/Responder/Api/V1/Users/Sessions/ListAdminSessionsResponder.php) and
  [revoke](../../app/Adapter/Http/Responder/Api/V1/Users/Sessions/RevokeAdminSessionResponder.php) Responders mirror it under `Responder`.
  `Mcp` here means HTTP-facing MCP only; there is no MCP entry today.
- Put middleware at the narrowest scope it serves, not in each endpoint's folder. `ApiTransport` is registered
  globally but acts only on `/api/v1/*`, so it lives in `Middleware/Api/V1`. Both routes share
  `AdminSessionRequestAdmission` in `Middleware/Api/V1/Users/Sessions`; the revoke-only `ValidateRevocationReason`
  lives there and is declared on the revoke Action. `Http/Authentication/Api/V1` holds the bearer identity
  provider, not Laravel middleware. `Http/Input/Api/V1/Users/Sessions` holds the shared input mapper.
  `Http/Error` contains the globally bound failure presentation and redacted diagnostics. The public Blade
  homepage is registered in `routes/web.php`; it does not need an API-style Action or Responder.
- Eloquent records live in [`Adapter/Models`](../../app/Adapter/Models). SQL repositories, record hydration
  and the session repository decorator belong in `Adapter/Persistence`, with database-specific code in `Postgres`.
  The shared HTTP and non-HTTP invocation service `AdminSessions` lives in `Adapter/Services`.
  Its event bridge and rejection type live in `Adapter/Events` and `Adapter/Exceptions`; the shared time source
  belongs in `Adapter/Clock`, not the HTTP transport. The unused `App\Models\User` auth fallback is existing
  Laravel configuration, not an owned model or part of admin-session authentication.
- Application uses bounded context, responsibility, then aggregate, such as
  `App\Application\AccessControl\Admission\RefreshSession`. Domain groups the aggregate, typed identity,
  values, repository port and messages under the owning bounded context. There is no owned Domain aggregate
  yet. Composer packages keep ownership of their published contracts.

## Boundary review

[Deptrac](../../deptrac.php) enforces dependency directions, not domain design or correct behavior. Domain may
use itself, Fight Common, AccessControl Domain and PHP internals. Application may also use its own Application
code, AccessControl Application and installed PSR interfaces (from Composer's optimized class map). A PSR
namespace alone is not an interface. Adapter may also use its own Adapter code, AccessControl Adapter, Laravel
and required third-party classes. Composition wires these layers; production layers cannot depend on providers.
Composer packages keep ownership of their published Domain/Application contracts.

Record a disposition for each applicable rule: **aligned**, **gap**, **scoped exception** or **unverified**.
Use the following starting points; inspect the affected file and its tests rather than inferring a result from a
clean tool run.

| Rule | Current disposition and review step |
| --- | --- |
| Fight style and local exceptions | **Aligned** for the enforced formatting subset. Compare `config/fight.php` and `bootstrap/providers.php` before/after this repair. **Scoped exceptions:** snake-case methods in `tests/`; `public/index.php` and `scripts/artisan` both define the start constant and boot Laravel. **Gap:** the 120-column limit and required class/method docblocks are not enforced here. Review and migrate long calls in `AdminSessionAdmission.php` and incomplete commentary in `AdminSessions.php` without changing signatures or inventing redundant descriptions. |
| SOLID, DDD, CQRS and hexagonal ownership | **Aligned** in the sampled direction from `Adapter/Persistence/Postgres/PostgresPermissions.php` to the package's permission port and from `Adapter/Services/AdminSessions.php` to `Application/AccessControl/Admission/RefreshSession/AdminSessionAdmission.php`. `app/Providers/FightServiceProvider.php` owns Laravel composition. Inspect namespace, imports, dependencies and tests; do not add local copies of package aggregates. |
| Encapsulation, explicit injection, and helpers | **Aligned** for `AdminSessions`' private readonly injected dependencies. **Scoped exception:** `UserRecord.php` and its sibling Eloquent records use Laravel's visibility and record access contracts; do not privatize them or expose them as Domain values. **Gap:** `AdminSessionAdmission` constructs `PermissionAdmission` and the documented package principal resolver internally. Qualify injected equivalents against the trusted admission and lifetime tests before changing bindings. When using a namespaced Fight helper, import it with `use function`; inspect the calling file, not just the namespace. |
| Permission, dispatch, and typed create ID | **Aligned** for the in-process target check in `AdminSessionAdmission` and the separate list/revoke grants; inspect `tests/Integration/AdminSessionHandlersTest.php`. **Gap:** `AdminSessions` invokes the package handlers directly rather than dispatching once through the applicable bus. Keep its per-operation authorization and committed event/error semantics if moving to bus wiring; do not add a second permission decision. The current entries do not create an aggregate. For new ordinary creates generate the owner's typed ID before dispatch and carry it in the command. `routes/console.php`'s `inspire` is framework scaffolding with no protected operation; the planned [first-admin CLI](../../planning/tasks/00018-TASK.md) uses trusted operator and first-admin eligibility, not an existing administrator grant. There is no local MCP entry to verify. |
| HTTP route, permission, input and response | **Scoped exception:** `routes/web.php` registers the public Blade homepage, not a CQRS API Action. **Aligned** for the two [TASK-00017](../../planning/tasks/00017-TASK.md) routes and their named responders. For API changes, inspect OpenAPI operation metadata, adapter validation, the actual route `[Action::class, 'handle']` and named Responder `respond()`. Check `RequiresPermission`, live route admission before protected binding/validation, and denial/dispatch behavior in real Kernel requests. On the selected prepared runtime, `./bin/artisan route:list --path=api/v1 -vv` should show each `Action@handle` and its middleware; it is not a substitute for request tests. |
| Unit-only lines and suite balance | **Gap:** the canonical gate does not enforce a separate Unit-only result. `tests/Unit/AdminSessionsTest.php`, `FightServiceProviderTest.php` and `PostgresAdminSessionAdaptersTest.php` do not mirror one class per source path. Keep the unique authorization, transaction and adapter outcomes when splitting them. Measure Unit alone and inspect each class, including unexecuted source, not just the total. Use the [test quality guidance](../../planning/agents/domain.md#test-quality-and-suite-balance) to classify expanded cases by behavior and compare the rough 1000:100:10 balance without treating it as a quota. |
| PHP for scripts | **Aligned** for `scripts/artisan` and `scripts/production-autoload-check.php`. **Gap:** `scripts/build.py` and `scripts/local_tooling/` still own Python lifecycle code. The successor gate has its own [requirements](../../planning/tickets/00007-TICKET.md); do not replace the scripts or alter runtime selection in a formatting repair. |

For separate PCOV Unit evidence, run `./bin/coverage --testsuite=Unit --coverage-clover var/cache/phpunit/unit.xml`.
Use its Clover report for covered/total executable statements per class and overall; a nonzero exit with less
than 100% reports a gap, not a passing gate. Check the report includes all `app/` classes and report any
missing denominator rather than assuming it is covered. Keep real Integration and Functional results separate.

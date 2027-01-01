# OpenAPI and release handshake

**Labels:** `wayfinder:grilling`, `area:api`
**Mode:** HITL
**Status:** Closed
**Gate:** Contract and generated type boundary accepted; consumer proof remains pending
**Map:** [Complete Laravel AccessControl API and SPA](../../archive/maps/complete-access-control-api-and-spa-map.md)
**Depends on:** [WF-002](WF-002-access-control-capability-inventory.md)

## Question

What OpenAPI 3.1 and package-release contract lets Laravel expose every external AccessControl capability with
stable JSend schemas while keeping reusable components in Fight AccessControl and the complete document owned by
Laravel?

## Must decide

- Verify the selected published AccessControl package's component bootstrap, catalog and compatible generator
  on a clean Laravel install. Use `0.11.1` as the provisional research release, not an approved production lock;
  recheck package versions before implementation.
- A Laravel-native Artisan generator that builds exactly one OpenAPI 3.1 document in one pass from the package
  schemas plus Laravel-owned Actions, request/response DTOs, routes, security declarations, and local components.
- Operation IDs, resource paths, parameters, request bodies, response codes, and JSend success, fail, and error
  envelopes for every external capability from WF-002. Preserve the shared account paths under `/api/v1`;
  the earlier `/api/v1/access/*` prefix is not the published browser contract.
- Shared identifiers, timestamps, pagination, filtering, sorting, optimistic-concurrency fields, validation
  details, error codes, and security schemes needed by generated TypeScript types and HTTP tests.
- How the private Swagger viewer executes supported live requests while preserving operation-specific server
  admission, normal request checks, and local-only defaults.
- The generated TypeScript workflow and drift check that fail when the package catalog, Laravel routes, and
  generated contract disagree.

## Required evidence

- Bidirectional contract coverage proves every external WF-002 capability has one OpenAPI operation and every
  operation maps back to an approved capability.
- Every intentionally internal command is present in the classification evidence and absent from the public
  contract by design.
- OpenAPI 3.1 validation, example parsing, TypeScript generation, and local Swagger UI rendering are specified
  through their owning tools, without duplicative configuration-text tests.
- The handoff names the immutable AccessControl release input and Symfony normalized wire authority Laravel must
  consume.

## Resolution boundary

This ticket settles the transport contract and cross-repository release handshake. Fight AccessControl owns only
reusable schema components; Laravel owns and verifies the complete specification while matching Symfony's paths,
methods, operation IDs, payloads, safe errors, and authentication behavior. Release publication is out of scope.

## Resolution

The [provisional AccessControl `0.11.1` tag](https://github.com/johnnickell/fight-access-control/tree/v0.11.1/openapi)
ships opt-in metadata at `vendor/johnnickell/fight-access-control/openapi/bootstrap.php`, not `resources/openapi/`.
The bootstrap loads seven component carriers. The package contributes `Fight.AccessControl.*` schemas, not its
own document or paths. Laravel owns generation, documentation, request/response mapping and security metadata.
Verify the installed paths, versions, and consumed component references in the eventual Laravel work.

[Symfony's accepted exporter](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/scripts/account-openapi.php)
compares the registered routes to its own contract, fails on missing, extra or duplicate operations, and seeds one
OpenAPI 3.1 scan with the local document and the installed AccessControl carriers. Its output is private and
untracked. Use it as wire evidence for the common account scope, not as a Laravel spec to copy or as a production
exposure model. The published React package uses its own `/api/v1` runtime transport; generating a Laravel contract
does not replace that transport. Wider operations proposed by WF-002 remain Laravel-owned.

### Accepted: private generated document

The maintainer agreed to keep the generated JSON out of Git. Commit the generator and its inputs, not the spec.
Generate and validate the complete artifact outside the public/static root; fail on missing or stale output rather
than exporting on request or serving a stale document. Serve only through the authorized in-app Swagger boundary.

[Fight Agent OS's exporter](https://github.com/johnnickell/fight-agent-os/blob/develop/docs/api/README.md) follows
this model: `./bin/openapi export` writes ignored `var/openapi/openapi.json`, and `./bin/openapi check` verifies a
fresh regeneration matches. Its [private Swagger](https://github.com/johnnickell/fight-agent-os/blob/develop/docs/engineering/SWAGGER.md)
requires current `READ_SWAGGER` and environment eligibility for both bootstrap and document reads. The document read
returns raw OpenAPI JSON; the metadata read uses JSend. Borrow the privacy and freshness boundary, not the file path
or OpenAPI dialect: Agent OS uses 3.0.3, while Symfony's accepted account exporter and the Laravel plan use 3.1.

### Accepted: Super Admin documentation permission and Try it out

Use a Laravel-owned `READ_SWAGGER` Permission restricted to the `SUPER_ADMIN_ONLY` tier and grant it through the
managed Super Admin policy. Check the current exact permission on the viewer and private document reads, never the
Role name. The tier is a restriction on assignment, not a grant. Retain local-only eligibility by default.

Enable **Try it out**. Do not blanket-deny operations just because they are mutations or the viewer is Swagger,
and do not blanket-allow calls because the viewer is available. Each live call goes to the real same-origin
endpoint with ordinary authentication, exact permission and target checks, wire preconditions and applicable
confirmation. No privileged proxy, way around CSRF/session behavior, or automatic replay. Document operations that
cannot be safely exercised through the viewer until their normal transport is qualified; do not simulate success.
Keep credentials out of examples, generated snippets, and persisted viewer state.

### Accepted for trial: TypeScript types from Laravel's wire contract

Generate importable TypeScript types from Laravel's PHP-authored OpenAPI 3.1 responses for Laravel-owned
frontend code. Use the serialized HTTP projection, not reflected package classes: the raw `UserView` contains
`role_ids`, while the account response contains `roles` with `name` and `managed`. `ResultSet<T>` supplies the
paging shape, but types must use the actual projected record. Preserve runtime decoding of untrusted JSON;
TypeScript alone cannot validate it. Do not generate a second runtime client, replace the published React
account transport/decoders, adopt a PHP DTO framework, or add parallel hand-maintained response types.

**First proof:** Use `GET /api/v1/users` with one persisted authorized page as the representative response.
Generate types using a pinned OpenAPI 3.1-capable generator, compile one small Laravel-owned consumer that imports
the success response type, and validate the real JSON against the same schema. Cover the JSend envelope, page
and total fields, nested Role records, and required fields with both null and omission as negative cases. Do not
add a nullable field just for the proof. Check clean regeneration from identical inputs and fail on drift or
route/contract mismatch. Use the owning verification commands, not another product-suite tooling test. If the
approach adds a second schema or cannot describe the actual response accurately, record the gap before expanding it.

This is the approved proof boundary, not a completed proof or authorization to implement. WF-005 owns the exact
admission and failure mapping; WF-008 consumes the verified frontend type approach. Recheck the released package
baseline before dependent implementation.

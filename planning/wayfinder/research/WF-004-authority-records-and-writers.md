# WF-004: PostgreSQL authority records and writers

## Question

Which PostgreSQL records determine permission at request admission, and which writes still need to coordinate to
preserve package invariants? The earlier disposable proof used synthetic rows; this mapping uses the provisional
AccessControl `0.11.1` public contracts and the accepted Symfony implementation as evidence.

## Proposed record mapping

Laravel owns Eloquent records and PostgreSQL migrations. Reconstruct package aggregates through their public
contracts. The names below are descriptive, not approved migrations or browser response shapes.

| Record family | Persist and constrain | Writers that participate |
| --- | --- | --- |
| User identity and authority | Stable User ID, canonical email and lifecycle, password hash, authentication version, and exact state/revisions required by the public replacement methods. Use a database-backed unique claim for email identity, including applicable reservations; keep password and recovery material out of Views. | Invitation and first-admin creation, activation, pending-email correction, credential changes/reset and lifecycle enable/disable/restore. Lock the User when checking its live authority or mutating authentication state. |
| User–Role membership | Relational membership with foreign keys and unique `(user_id, role_id)`; preserve the package's assignment revision and replace under expected state. Index the reverse Role reference for last-admin and removal checks. | User creation with roles, assigning/removing Roles, lifecycle changes that affect the last active administrator, and managed-policy work that checks references. Direct CLI writes obey the same rules. |
| Role and Role–Permission membership | Role identity, canonical unique name, managed designation, full revision (incarnation and sequence), and unique membership edges to authoritative Permission definitions. Preserve the revision across hydration; never invent it from time. | Custom Role create/rename/remove, grants and revokes, managed reconciliation, and even no-op validations where the public contract requires an unchanged expected state. Compare the expected Role and grant eligibility inside the transaction. |
| Permission definitions and reference checks | Stable ID, canonical unique name, managed status and tier. Keep authoritative reference checks for every composed Role, Agent or Feature writer; foreign keys alone cannot protect tier eligibility or no-op validation. | Managed definition add/replace/remove, Role grants, and the later Agent grants and Feature creation/rebinding. Share the reference and tier checks with removal and promotion. Do not let uncomposed families silently report false absence for an existing reference. |
| Refresh sessions and used credentials | Session ID and owner, authentication version, current revision, activity and expiry, remembered and revoked state, and indexed one-way digests for current and used credentials. Keep digest lookup unique across both states and retain the history needed by reuse detection. Do not store the presented credential as lookup data. | Login/activation session creation, refresh rotation/reuse handling, logout, self/admin revocation, and password/lifecycle changes that retire authority. Exact predecessor and ownership checks belong inside the transaction. Per-user multi-session scans take the User guard before session rows. |
| Security audit and delivery intent | Preserve the complete typed AuditEvidence record, including actor/subject kinds, precision, revision evidence and correlation. Administrative revocation stores the trimmed reason in restricted audit only. Invite/reset persist package-owned delivery intent with the owning state when required; provider work follows commit. | Audit append joins its caller's actual connection and transaction. Failure aborts the mutation. A restricted audit read is separate from account/session Views; it cannot expose the reason via ordinary response or success event. Delivery failure is not rollback evidence. |

PostgreSQL migrations should use native identity/time and referential constraints where they preserve package
semantics. Preserve the reference's exact identifier comparison and safe list ordering/counts; do not port MySQL
collations, JSON membership queries or SQL wholesale. Specify field precision, indexes, expected-state comparisons,
and failure translation before creating a production slice. Broader Agent credentials, Feature setup, policy
and delivery record contracts qualify only when their owning slice is selected.

## Accepted: request admission, not permission locking across the request

The [principal resolver](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/src/Application/AccessControl/Authorization/Service/AuthoritativePrincipalResolver.php)
checks the current User and RefreshSession, then resolves User–Role membership, the designated managed Super Admin,
Role grants and exact Permission definitions. Use live authority at admission for every protected request. If
permission is removed after admission, do not withdraw that request's application permission mid-flight. A new
request resolves the current state and is denied. Keep the snapshot request-scoped, not in a shared service or
across requests. Do not add a general catalog guard or a second admission pass before commit.

This does not remove package-required checks. Keep the minimum database coordination needed for the actual
invariant (exact predecessor for session replacement, Role removal versus assignment, Permission reference and tier
changes, and last-admin protection). Use indexed constraints and conditional writes where sufficient, and locks or
shared database guards only among operations that can violate the same invariant. Keep the released handler's
`TransactionalUnitOfWork`, operation-specific authorization, target and state checks, and same-connection audit and
state writes. The application admission decision is not a promise that every admitted command succeeds.

## Qualification handoff

1. Exercise the actual revocation handler and PostgreSQL mappings. Show that permission removed before admission
   denies the request, that a grant removal after admission does not itself cancel the admitted request, and that
   the next request is denied. Exercise package-specific rejections and conflicts separately; losing or rolled-back
   mutations must not commit state/audit or publish a success fact.
2. Race Role removal against User assignment and Permission removal/tier promotion against a new reference. Keep
   uniqueness and exact predecessor checks even with the guard. Add applicable Agent and Feature contenders when
   those writers exist, rather than treating present-but-unmapped references as absent.
3. Prove refresh rotation and reuse with two real connections, restricted revocation audit, effect ordering, and
   separate durable invitation/reset recovery. Recheck the selected versions before implementation.

Sources: released [User repository](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/src/Domain/AccessControl/User/UserRepository.php),
[Role repository](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/src/Domain/AccessControl/Role/RoleRepository.php),
[Permission repository](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/src/Domain/AccessControl/Permission/PermissionRepository.php),
[RefreshSession repository](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/src/Domain/AccessControl/RefreshSession/RefreshSessionRepository.php),
[AuditEvidence repository](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/src/Domain/AccessControl/Audit/AuditEvidenceRepository.php),
and [Symfony's accepted catalog guard](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/src/Adapter/Account/Persistence/DbalCatalog.php).
The Symfony guard and schema target MySQL. Its additional write-time recheck is not the Laravel admission policy.
The PostgreSQL fixture proved selected database mechanics, not qualification of Laravel account persistence.

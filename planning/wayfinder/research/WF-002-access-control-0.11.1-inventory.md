# WF-002 research: AccessControl 0.11.1 operation inventory

## Baseline and scope

The maintainer selected Common `1.5.3` and AccessControl `0.11.1` **for now**, for research only. See the
[baseline comparison](WF-002-inventory-baseline.md). Recheck published versions and the release delta before
implementation. Common `2.0` and AccessControl `1.0` are future candidates, not assumed compatible, prerequisites,
or approved upgrades. If a version changes, repeat the affected contract and consumer checks, not the unchanged
inventory. The Laravel lock was not changed.

This is the handler inventory and proposed Laravel boundary, not interface approval. It separates the bounded
human-account adoption from the wider map. It uses the tagged [payload catalog](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/docs/public-payload-catalog.md),
[operation outcome guarantees](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/docs/operation-outcomes.md), and
[Symfony's accepted route source](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/config/routes.php).
Borrow wire behavior, not Symfony route names or implementation. Paths below are relative to `/api/v1`.

## Human-account HTTP handler candidates

The method and path are the Symfony reference. The rows name the package operation, required admission and the
observable result or effect. Route names, exact safe schemas, and status/exception mapping remain inputs to
[WF-003](../tickets/archive/WF-003-openapi-and-release-handshake.md) and [WF-005](../tickets/archive/WF-005-http-and-security-conventions.md).

| Tagged handlers (without the Handler suffix) | Method and path | Admission and outcome |
| --- | --- | --- |
| `InvitePendingUser` | `POST /invitations` | Admitted inviter; elevated issuance requires its own grant. Persist pending User and delivery work; response is not delivery proof. |
| `FindInvitationDeliveryStatus` | `GET /invitations/{userId}` | Authorized target read; return safe status or deliberate absence, not delivery secrets. |
| `RetryInvitationDelivery`, `ResendInvitationDelivery`, `CorrectPendingInvitation` | `POST /invitations/{userId}/retry`, `POST /invitations/{userId}/resend`, `PATCH /invitations/{userId}/email` | Re-admit actor and exact pending target for each operation. Distinguish recovery of committed work from issuing a new invitation. |
| `RequestPasswordReset` | `POST /auth/password-reset` | Explicit anonymous entry with browser admission and throttling; generic acknowledgement, without account-existence disclosure. |
| `ListActiveSessions`, `RevokeSession` | `GET /me/sessions` or `/users/{userId}/sessions`; `DELETE` on either plus `/{sessionId}` | Separate self/admin rights and bind the session to its owner. A self-service call cannot revoke the current session; protected admin revocation requires a reason, atomic restricted audit, and no reason in self-service or a success event. |
| `ListUsers`, `GetUserById` | `GET /users`, `GET /users/{recordId}` | Exact user read admission; safe paged View or authorized detail. |
| `DisableUser`, `EnableUser`, `RestoreUser` | `POST /users/{userId}/disable`, `/enable`, `/restore` | Admitted admin and eligible target/state, not a self shortcut; return a confirmed effect or safe rejection/conflict, then reread. |
| `AssignRoleToUser`, `RemoveRoleFromUser` | Respectively `PUT` and `DELETE /users/{userId}/roles/{roleId}` | Explicit membership permissions and target, role, tier and last-admin fences. The trusted `SystemId` path is not browser input. |
| `ListRoles`, `GetRoleById`, `ListPermissions`, `GetPermissionById` | `GET /roles`, `/roles/{recordId}`, `/permissions`, `/permissions/{recordId}` | Exact separate catalog permissions. Safe paged results/details; Permissions remain read-only. |
| `CreateCustomRole`, `RenameCustomRole`, `RemoveCustomRole` | `POST /roles`, `PATCH /roles/{roleId}`, `DELETE /roles/{roleId}` | `CREATE_ROLES`, `UPDATE_ROLES`, `DELETE_ROLES` respectively. No managed-role edits. Rename/remove require displayed revision; stale input is not a successful edit. |
| `GrantPermissionToCustomRole`, `RevokePermissionFromCustomRole` | Respectively `PUT` and `DELETE /roles/{roleId}/permissions/{permissionId}` | `MANAGE_ROLE_PERMISSIONS`, explicit confirmation and eligible exact Role/Permission. Report committed results safely; reread instead of replaying an uncertain write. |

All three catalogs use bounded paging with whole-result-set ordering, stable ties and matching authorized totals.
Do not conflate missing detail, invalid query, storage failure, or an empty authorized page. Do not add search or filters.

## Operational and deferred handlers

| Classification for the human slice | Tagged handlers (without the Handler suffix) | Owner or reason |
| --- | --- | --- |
| Worker | `DeliverUserInvitation`, `DeliverPasswordReset` | The delivery worker handles committed eligible work using the selected provider, exact revision and expiry. Mail acknowledgement is not inbox proof. |
| Scheduler/worker | `FindDueCredentialDeliveries`, `FindExpiredCredentialDeliveries`, `ExpireInvitationDelivery`, `ExpirePasswordResetDelivery` | Scoped discovery and expiry/recovery, not general HTTP access. Do not produce email-change work in this slice. Trigger and retries belong to WF-006. |
| CLI/composition | `PreviewManagedPolicy`, `ReconcileManagedPolicy` | Explicit authored policy and operator bootstrap/reconciliation, not an admin browser shortcut. Only compose what initial grants require. |
| Composition-only | `FindCredentialDeliveryStatus` | General delivery projection is not a public endpoint; expose only the specifically admitted invitation projection above. |
| Deferred: wider account | `DeleteUser`, `RegisterUser`, `RecoverPendingRegistration` | The reference adoption has no user deletion or public registration. Pending-registration recovery is not invitation correction. |
| Deferred: email change | `RequestEmailChange`, `CancelEmailChange`, `DeliverEmailChange`, `ExpireEmailChange` | Separate grant, authorization and notification lifecycle. |
| Deferred: human Agent administration | `ProvisionAgent`, `RotateAgentCredential`, `UpdateAgent`, `GrantPermissionToAgent`, `RevokePermissionFromAgent`, `ReplaceAgentPermissions`, `ListAgents`, `GetAgentById`, `GetAgentProfile`, `GetAgentOperation` | Wider map must classify operator/UI/API boundaries and separate retained operation outcomes from any secret access. Not inbound Agent authentication. |
| Deferred: Agent delivery and maintenance | `ListDueAgentDeliveries`, `ListAgentDeliveryMaintenance`, `CountAgentDeliveryKeyReferences` | Future operational owners only after retained-work recovery and maintenance contracts are qualified. |
| Deferred: Features | `CreateFeature`, `SetFeatureStatus`, `SetFeaturePermission`, `RemoveFeature`, `ListFeatures`, `GetFeatureById`, `ProvisionFeatures`, `ValidateFeaturePreparation` | Separate Feature management and authored preparation decisions; Feature availability is not permission. |

## Services and host entrypoints without dedicated handlers

| Boundary | Classification and consumer contract |
| --- | --- |
| `UserAuthentication` | HTTP orchestration for `POST /auth/login` and `/auth/activate`. Preserve explicit public/browser admission, credential throttling, and protected cookie delivery. Acknowledgement does not prove the mail arrived. |
| `SessionLifecycle` | HTTP orchestration for `POST /auth/refresh` and `/auth/logout`. Enforce cookie, origin and CSRF boundaries, expiry, rotation and revocation. No automatic replay of uncertain mutations. |
| `PasswordManagement` | HTTP orchestration for `POST /auth/password/change` and `/auth/password-reset/complete`. Admit the current actor or one-use recovery intent as appropriate, then preserve required revocation effects. |
| `PermissionAdmission`, `CurrentPrincipalProvider`, `AuthoritativePrincipalResolver`, `ExactPermissionResolver`, Laravel Permission middleware | Composition and trusted request authority. `GET /me` maps the safe current principal; resolve live state and exact permissions. The selected real framework order must precede protected binding, validation, and dispatch. Keep targeting and write-time fences; no duplicate policy engine. |
| CSRF bootstrap, public form schemas, role-membership projection | Host wire endpoints `GET /auth/csrf`, `/validations/{formName}`, and `/roles/{roleId}/permissions`. Do not invent package Commands/Queries just to mirror route names. Membership uses the admitted Roles and Permissions read contract. |
| Delivery ciphers, credential generators, provider and outcome contracts, clock, token issuer, login throttle, session revocation services, managed policy planner | Composition or worker dependencies. Not HTTP capabilities. Keep tokens and credentials out of logs, browser storage and serialized objects. Atomic state and enabled audit precede post-commit publication; an opaque failure is not evidence of rollback. |
| Email-change confirmation, Feature admission/availability, Agent authentication and continuation | Deferred composition for their respective capabilities. Not alternate authentication paths for the human slice. |
| First administrator | Trusted CLI bootstrap using the invitation-led operation and authored policy. Do not add a first-admin HTTP shortcut. |

## Wider map: proposed external boundaries

These boundaries are for the wider map, not the first adoption. The approved browser and operator split is recorded
in [WF-002](../tickets/archive/WF-002-access-control-capability-inventory.md). Paths and route names below are proposals
for WF-003 and WF-005, relative to `/api/v1`.

| Capability | Proposed boundary | Eligibility, result, and effects |
| --- | --- | --- |
| Human Agent catalog | Protected `GET /agents` and `GET /agents/{agentId}` (`agents.index`, `agents.show`) | Separate authorized list and exact target reads with safe Views, never credentials. `GetAgentProfile` is not a second human-admin read; the package's Agent self-service profile is a distinct deferred boundary. |
| Human Agent lifecycle | Protected `POST /agents`, `PATCH /agents/{agentId}`, `POST /agents/{agentId}/credential-rotations`, `DELETE /agents/{agentId}/credential` (`agents.create`, `agents.update`, `agents.credentials.rotate`, `agents.credentials.revoke`) | Independently re-admit the human actor and exact target for each. Provisioning and rotation return no secret; distinguish accepted dispatch from known committed outcome. Revocation uses the direct lifecycle service below, not an invented Command. Preserve credential retirement and its audit/publication boundary. |
| Agent operation status and grants | Protected `GET /agent-operations/{operationId}` (`agent-operations.show`); `PUT` or `DELETE /agents/{agentId}/permissions/{permissionId}` (`agents.permissions.grant`, `agents.permissions.revoke`); `PUT /agents/{agentId}/permissions` (`agents.permissions.replace`) | Status is a separately admitted, scoped, secret-free read, not proof of delivery. Grant changes use current target/tier guards and direct Permission assignments, not Roles. Keep rejection, state conflict, and indeterminate outcome distinct. |
| Agent credential delivery and recovery | Protected `POST /agent-operations/{operationId}/delivery` and `POST /agent-operations/{operationId}/recovery` (`agent-operations.delivery.request`, `agent-operations.recovery.request`) for retained work, with the separate operation status read above | Host actions admit the current human, exact operation and destination before requesting worker execution. They do not issue or rotate credentials, grant access to plaintext, or trigger an unscoped sweep. Acknowledgement means the request was accepted, not that delivery succeeded. Present safe current status and distinguish ineligible, unknown, or already committed results. |
| Managed Policy | Operator-only preview and reconciliation; reflect applied state through existing authorized Roles and Permissions reads | No browser actions on managed Roles or Permission definitions and no new policy mutation or preview route required. Refresh authoritative catalogs after policy changes so the UI shows current state without allowing edits. |
| Feature catalog and management | Protected `GET /features`, `GET /features/{featureId}`, `POST /features`, `PATCH /features/{featureId}/status`, `PATCH /features/{featureId}/permission`, and `DELETE /features/{featureId}` (`features.index`, `features.show`, `features.create`, `features.status.update`, `features.permission.update`, `features.remove`) | Separate admissions for reads and changes. Match `ListFeatures`, `GetFeatureById`, `CreateFeature`, `SetFeatureStatus`, `SetFeaturePermission`, and `RemoveFeature`, respectively. Show safe Views and require current revisions and references for changes. Feature availability never grants management authority. Authored provisioning and preparation remain operator-only. |
| Wider account changes | Defer public registration, pending-registration recovery, user deletion, and email change to explicit product scope | Do not substitute them for invitation onboarding or password recovery. Email change needs its own confirmation service, workers, and authority rules. |

## Wider coordinating services and operational ownership

| Tagged entrypoint | Classification and boundary |
| --- | --- |
| [`AgentCredentialLifecycleService::revoke`](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/docs/agent-credential-retirement.md#public-lifecycle-and-writer-inventory) | Protected HTTP candidate or explicitly admitted operator action. The host admits the caller; the package commits terminal replacement, original-delivery cancellation, and enabled audit together, then publishes revocation. Do not use a direct Domain change as persisted revocation. |
| `AgentCredentialDeliveryService::deliver`, `AgentDeliveryRecoveryService::recover` / `nextRunAt` | Workers execute delivery and recovery; scheduled discovery remains operational. Authorized browser actions may request work scoped to one retained operation and admitted destination. Do not use a broad recovery scan as the HTTP implementation; prove the requested scope or refuse. Recovery does not reissue credentials. See [delivery recovery](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/docs/agent-delivery-recovery.md). |
| `AgentDeliveryMaintenanceService::rewrap` / `expire` / `cleanup` | Bounded maintenance worker or operator CLI, using the existing queries for due work/key accounting. Preserve durable operation history and required key references; never expose these operations as browser routes. See [maintenance](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/docs/agent-delivery-maintenance.md). |
| `AgentPermissionAssignmentCoordinator` and operation repositories | Composition behind the named Agent handlers. Not additional entrypoints. Permission writes cannot restore retired credentials. |
| `CurrentAgentPrincipalProvider`, `AgentContinuationGuard`, Agent profile MCP adapters | Deferred request/continuation composition, separate from the future human Agent API. Inbound HMAC and MCP are not needed to implement human administration. |
| `ManagedPolicyPlanner::plan` | Composition behind operator preview/apply; not independent authority. Apply revalidates; no automatic apply on login or startup. The UI reflects committed state through existing reads. See the [tagged planner](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/src/Application/AccessControl/ManagedPolicy/Service/ManagedPolicyPlanner.php). |
| `FeatureReferenceDiscovery::discover` and `FeatureDiscoveryResult::complete` | CLI/preparation composition. Provision and validate against complete candidate discovery; retirement needs current-code reference evidence. Neither preparation nor discovery grants activation or operation authority. |
| `FeatureRequirements`, `FeatureAdmission`, `FeatureAvailability`, Laravel Feature middleware | Runtime composition if Features are selected. Evaluate effective references and availability before work; still require the independent permission rule. No general-purpose Feature evaluation endpoint. See [Feature management](https://github.com/johnnickell/fight-access-control/blob/v0.11.1/docs/feature-management.md). |
| `EmailChangeConfirmation`, email-change authorization and delivery services | Deferred with email change. If selected, the human confirmation is separate from worker delivery and expiry; grant and origin identity are not generic profile input. |

## Evidence and remaining work

Compared the handler tables to the tagged `src/Application/AccessControl` tree: 39 commands and 22 queries, each named
exactly once in the handler tables. Verified the named direct coordinating methods against the tag as well as its
release guides. Repositories, storage ports, value objects, middleware and lower-level helpers are not separately
exposed operations. This is a decision-level classification, not a member-by-member API audit.

The narrower React adoption stays approved and unchanged. The wider scope decision is settled; exact route names,
per-operation permission names, safe response/failure schemas, canonical events, and delivery triggers belong to the
corresponding wire, admission, and delivery follow-ups.
No Laravel dependency resolution, runtime behavior, or independent acceptance was proved.

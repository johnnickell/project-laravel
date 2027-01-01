# WF-002 research: Which release should Laravel inventory?

## Question

Which public package release and HTTP contract should the Laravel capability matrix describe, now that
[EPIC-00001](../../epics/archive/00001-EPIC.md#approved-amendment--shared-react-account-adoption) includes the published React adoption?

## Findings

- **Installed is not the target.** Laravel's [Composer lock](../../../composer.lock) still selects Common `1.4.0`
  and AccessControl `0.8.0`. [TASK-00006](../../tasks/archive/00006-TASK.md) owns that accepted installation. Keep it as
  migration evidence, not as the sole inventory for the new application.
- **There is a usable inventory to build on.** The [Symfony research](https://github.com/johnnickell/project-symfony/blob/develop/planning/wayfinder/research/WF-001-v0.11.0-operation-inventory.md)
  identifies 39 command handlers and 22 query handlers on AccessControl `0.11.0` (`6258682512e2c8d76a3fa655dd633167bd8f55b6`),
  plus synchronous services used by the human slice. That classification was scoped to Symfony; it is not a
  complete Laravel matrix or approval to expose the remaining capabilities.
- **A patch release avoids inventorying a superseded credential contract.** AccessControl [`0.11.1`](https://github.com/johnnickell/fight-access-control/releases/tag/v0.11.1)
  (`2fd910c7d77be645f1f33b45cb2ebc265a89ffa3`) still has 39 command and 22 query handlers. Comparing the two tags under
  `src/`, `openapi/`, and `composer.json` shows only `TokenSet` changed: it refuses native PHP serialization and redacts
  normal debug output; the explicit getters and browser wire contract are unchanged. Common [`1.5.3`](https://github.com/johnnickell/fight-common/releases/tag/v1.5.3)
  (`86f304a674a8f8a1791b4a2ed739eb9733b0b5fc`) is a candidate patch baseline: compared with Symfony's `1.5.1`, the
  source changes are confined to the HMAC authenticator and Symfony serializer documentation. Neither comparison proves
  Laravel resolves or runs the pair.
- **Preserve the release's browser paths.** The [published React guide](https://www.npmjs.com/package/@fight-systems/react-foundation/v/0.1.0)
  requires the Fight browser contract at same-origin `/api/v1`. [Symfony's accepted routes](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/config/routes.php)
  use paths such as `/api/v1/auth/csrf` and `/api/v1/roles/{roleId}/permissions`. The older WF-002 `/api/v1/access/*`
  proposal is not a replacement for that contract. WF-003/WF-005 still own exact transport and admission decisions.

## Decision and follow-up

The maintainer approved Common `1.5.3` / AccessControl `0.11.1` **for now**, as the research target only.
The [provisional matrix](WF-002-access-control-0.11.1-inventory.md) uses the tagged payload catalog, handler trees
and public service contracts to start classifying the surface. Separate
shared human-account HTTP operations, CLI/worker/composition entrypoints, and deferred capabilities. Inventory the
wider surface without adding email change, public registration, Agents/HMAC, or other broader features to the adoption.
Validate that every handler and coordinating service has a classification, and map proposed routes to real package behavior.
Recheck dependency resolution, Laravel middleware compatibility and live behavior in the eventual consumer work.

This pass compared tags and release contracts. It did not install dependencies, finish the matrix, run Laravel, or
qualify a new package combination.

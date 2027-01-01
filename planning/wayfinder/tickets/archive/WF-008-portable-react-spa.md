# Portable React SPA

**Labels:** `wayfinder:prototype`, `area:frontend`
**Mode:** HITL
**Status:** Closed
**Gate:** Catch-all SPA navigation and public package boundary accepted; Laravel consumer proof pending
**Map:** [Complete Laravel AccessControl API and SPA](../../archive/maps/complete-access-control-api-and-spa-map.md)
**Depends on:** [WF-003](WF-003-openapi-and-release-handshake.md), [WF-005](WF-005-http-and-security-conventions.md), [WF-007](WF-007-realtime-invalidation.md)

## Question

How should Laravel host the published shared React account UI under `client/` while owning assets, branding,
page composition and navigation, without importing a sibling starter's code?

## Must decide

- The public npm release, supported exports and package provenance; Symfony's accepted behavior is the reference,
  not a copy manifest or permission to import private source.
- Vite and strict TypeScript in `client/`, the Laravel asset manifest and `public/build`, plus one shared
  React/Bootstrap stylesheet and host branding overrides. Replace needed behavior before removing Tailwind.
- One session and authority owner through the package; Laravel owns routes, the public credential entry pages,
  protected page admission and layout. Use the existing same-origin transport and WF-003's generated type trial
  for Laravel-owned code, not a second runtime client.
- A bounded Laravel HTML catch-all and client-side routing, with API, asset, and operational paths kept outside
  the shell fallback.
- Responsive, accessible and truthful states for the full adopted account journeys. The wider Feature, Agent,
  read-only managed authority, and realtime work follow WF-002/WF-007; do not add them to first-adoption acceptance.

## Required evidence

- Verify the locked npm registry artifact and public exports through the actual Laravel Vite build. Qualify
  Laravel-specific types, focused behavior, and the normal `./bin/build`; do not duplicate unchanged shared tests.
- Use real browser and API evidence for all scoped account journeys, narrow/wide layouts, keyboard/focus,
  branded host composition, and truthful loading, empty, denied and failure states.
- Prove cold deep links, reload, Back/Forward and current authority. Users/Roles/Permissions list state must preserve
  paging, order, matching totals and unrelated host URL options without enabling search or filters.
- Keep WF-003's reproducible generated types and WF-007's two-browser realtime proof in their owning slices.
  Neither a working Vite build nor Symfony's packed-candidate result is Laravel behavioral acceptance.

## Resolution boundary

This ticket settles portable client architecture, Symfony-to-Laravel adoption, and complete UX scope. It does
not publish a shared frontend package, copy Symfony server infrastructure, define other framework adoptions,
or implement the SPA during this planning map.

## Resolution

Use the published React Foundation package via its public `account`, `controls`, and `styles.css` exports.
The original `0.1.0` selection from [Agent OS TASK-00599](https://github.com/johnnickell/fight-agent-os/blob/develop/planning/tasks/00599-TASK.md)
was superseded for TASK-00019 by the approved exact [`0.4.1`](https://www.npmjs.com/package/@fight-systems/react-foundation/v/0.4.1) pin. Use matching locked React peers and retain Laravel's
Vite integration, Laravel-owned shell, brand, navigation and host page composition. Use one package account session
owner per active document, with memory-only access and principal state. Public activation and reset credential pages
stay outside the protected outlet and do not redeem a link without user intent. Do not copy Symfony source, replace
Vite with esbuild, add Sass just for compiled package CSS, or depend on Agent OS's router.

[Symfony PR #40](https://github.com/johnnickell/project-symfony/pull/40) qualified the older packed candidate, not
Laravel's published dependency. Its accepted [React host](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/assets/app.tsx)
uses explicit server-served paths and normal browser navigation across sections. Shared table state still updates
in place and responds to Back/Forward. Existing Laravel Vite wiring is in `client/vite.config.js`; the asset
replacement is local and must preserve needed behavior while retiring Tailwind.

### Accepted: bounded HTML catch-all and React navigation

Use one Laravel-served SPA shell for browser pages and in-page routing, following
[Fight Agent OS's bounded fallback](https://github.com/johnnickell/fight-agent-os/blob/develop/config/routes/02-web.php).
Symfony's constrained shell routes and document navigation passed its account acceptance; they are a justified
host difference, not Laravel's navigation model. Do not import Agent OS's router or copy its route code. Use one
account session owner per SPA document, retaining the public credential journey boundary and current-principal
checks. Preserve the homepage's HTML behavior and Laravel-owned page composition.

Limit the catch-all to browser page reads and exclude reserved API, asset/build, health and operational paths from
matching, including framework-decoded equivalents. Keep native wrong-method responses and safe JSON API misses;
missing assets must not become successful HTML. An unknown UI path reaches React's not-found view, which may be
served from an HTTP 200 shell; do not claim a server 404 there. Prove direct links, reload and Back/Forward on the
actual Laravel/Vite app, including URL table state during session restoration and retirement. Do not turn this into
a wider product redesign or add a router dependency without a demonstrated need.

Production-ready account behavior remains required; Mercure, Agent/Feature expansion and broader workflow UI are
separate. This closes the planning model, not the consumer proof or implementation.

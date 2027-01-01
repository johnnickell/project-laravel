<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/assets/fight-dark.svg">
  <img src="docs/assets/fight-light.svg" alt="Fight Laravel Starter" width="440">
</picture>

# Fight Laravel Starter

[![Build](https://github.com/johnnickell/project-laravel/actions/workflows/build.yml/badge.svg?branch=develop)](https://github.com/johnnickell/project-laravel/actions/workflows/build.yml)
[![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white)](composer.json)
[![Laravel 13](https://img.shields.io/badge/Laravel-13-334155)](composer.json)

Start a Laravel application with PostgreSQL, a browser account workspace and background invitation delivery.
[Fight Common](https://github.com/johnnickell/fight-common) provides validation and messaging.
[Fight AccessControl](https://github.com/johnnickell/fight-access-control) handles identity and permissions.

[Quick start](#quick-start) · [Account setup](docs/engineering/FIRST_ADMIN_INVITATION.md) · [Local tooling](docs/engineering/LOCAL_TOOLING.md) · [Task board](planning/tasks/BOARD.md)

## Quick start

Install Docker with Compose and the [local tools](docs/engineering/LOCAL_TOOLING.md).
From the main checkout, run the following commands.

```sh
./bin/up
./bin/artisan about
./bin/build
```

Startup leaves migrations and invitations to you. Follow the [PostgreSQL setup](docs/engineering/LOCAL_TOOLING.md#checkout-postgresql) before inviting anyone. Use a unique application key outside local development.

## Invite the first local administrator

Follow the [account guide](docs/engineering/FIRST_ADMIN_INVITATION.md) to prepare the database and mail delivery.
On a fresh installation, replace the example address with your own.

```sh
./bin/artisan access:bootstrap:admin admin@example.com --confirm
```

Keep the User ID for recovery. The account stays pending until the recipient activates it.

## Development

| Command | Purpose |
| --- | --- |
| `./bin/build` | Run the selected checks |
| `./bin/phpunit` | Run PHP tests in the prepared checkout |
| `./bin/planning-check` | Check planning records offline |

See the [account workspace](docs/engineering/ACCOUNT_WORKSPACE.md) for sign-in and session handling.

# Contributing

Create a feature branch from `develop`, keep implementation within an approved local TASK under its requirements TICKET and EPIC, and run `./bin/build` before opening a pull request. After changing planning files, run `./bin/planning-check --write` and `./bin/planning-check`. See [planning conventions](planning/CONVENTIONS.md) for readiness and migrated-record provenance rules, and
[prospective acceptance and closeout](planning/CONVENTIONS.md#prospective-acceptance-and-closeout) for TASKs
that explicitly adopt separate implementation and delivery proof. Do not add copied Fight Common or Fight AccessControl source; Laravel-specific composition belongs in this repository.
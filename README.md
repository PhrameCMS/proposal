<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Proposal (`phramecms/proposal`)

AI-first Change Proposal Queue and Human Approval Workflow module for PhrameCMS.

## Installation

```bash
composer require phramecms/proposal
```

## What It Provides

`phramecms/proposal` turns PhrameCMS's deterministic `OperationBus` (`dryRun: true`, JSON Schema validation, `beforeHash` optimistic locking, canonical diffs) into a universal staging & human-review workflow across **content, schemas, and site configuration**:

- **Propose-Only Agent Workflows**: Grant AI Agent Tokens explicit `propose.<permission>` scopes (e.g. `proposal.create`, `proposal.read`, `propose.schema.modify`, `propose.config.admin.settings.write`, `propose.entity.content.article.update`) so agents can validate and submit rich diffs **without** direct live-write privileges.
- **Zero-Drift Optimistic Concurrency**: Proposals capture `beforeHash` and canonical `diff` via dry-run simulation at submission time; `proposal.approve` re-checks `beforeHash` before applying live so stale proposals fail safely (`409` / `ProposalConflictException`) unless explicitly forced after re-review.
- **Full OperationBus & Audit Trail**: `proposal.create`, `proposal.list`, `proposal.get`, `proposal.approve`, `proposal.reject`, and `proposal.cancel` are standard `OperationInterface` operations — automatically available over MCP, CLI, REST, and the Admin UI (`/admin/proposals`), and immutably audited.

## Wiring

Register `ProposalModule` alongside `DatabaseModule` on the PhrameCMS `Kernel`:

```php
<?php

declare(strict_types=1);

use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\ProposalModule;

$kernel = new Kernel([
    new DatabaseModule('sqlite::memory:'),
    new ProposalModule(),
]);
$kernel->boot();

$registry = $kernel->container()->get(OperationRegistry::class);
$repository = $kernel->container()->get(ProposalRepositoryInterface::class);
```

`ProposalModule::register()` registers `ProposalSchemaInstaller`, `DatabaseProposalRepository` (aliased to `ProposalRepositoryInterface`), and all six `proposal.*` operations (`OperationRegistry::OPERATION_TAG`). `ProposalModule::boot()` ensures the `phrame_proposals` schema is installed.

> **Note**: Executing operations through `OperationBus` also requires a module that binds `PhrameCms\Core\Contract\PolicyEnforcerInterface` (such as `PhrameCms\User\UserModule`), because `Kernel` intentionally leaves policy enforcement unbound to fail closed by default.

## Architecture

- Namespace: `PhrameCms\Proposal\` (`src/`), tests: `PhrameCms\Proposal\Tests\` (`tests/`)
- Runtime dependencies: PHP `^8.5`, `phramecms/core` (`^0.2`), `phramecms/database` (`^0.2`), `psr/clock` (`^1.0`), `psr/container` (`^2.0`)
- Database table: `phrame_proposals` (managed via `ProposalSchemaInstaller`)
- License: MIT

## Local Verification

```bash
composer check
```

Runs PHP syntax linting (`composer lint`), PHPStan at level `max` (`composer stan`), PHP-CS-Fixer in dry-run mode (`composer cs:check`), and the PHPUnit test suite (`composer test`).

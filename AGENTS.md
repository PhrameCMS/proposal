# AGENTS.md — `PhrameCMS/proposal`

## Repository Role
`phramecms/proposal` provides the AI-first **Change Proposal Queue & Human Approval Workflow** module for PhrameCMS:
- Universal staging for any mutating, dry-run-capable `OperationBus` operation (content, schemas, site config)
- `propose.<permission>` least-privilege scope model so AI agents can propose validated diffs without holding live write permissions
- Optimistic concurrency (`beforeHash` drift detection) before applying approved proposals live
- 6 `OperationInterface` operations: `proposal.create`, `proposal.list`, `proposal.get`, `proposal.approve`, `proposal.reject`, `proposal.cancel`
- Database persistence in `phrame_proposals` via `PhrameCms\Database\Contract\ConnectionInterface`

## Architecture & Strict Boundaries
- **Strictly Hexagonal & DB-Agnostic**: Use `PhrameCms\Database\Contract\ConnectionInterface` and `SchemaBuilderInterface` only — NEVER depend on `doctrine/dbal` directly or write engine-specific SQL.
- **Zero Privilege Escalation (Non-Negotiable)**:
  - `proposal.create` MUST verify that the target operation exists, has `mutatesState === true`, `supportsDryRun === true`, and is NOT a `proposal.*` operation (no recursive meta-proposals!).
  - During `proposal.create` dry-run simulation, a `propose.<perm>` scope MAY ONLY be promoted to `<perm>` strictly while `dryRun === true`. It MUST NEVER be used for live execution, and an actor lacking both `<perm>` and `propose.<perm>` MUST be denied (`AuthorizationException`) before touching or leaking any `before` state!
  - `proposal.approve` MUST require `proposal.review` AND execute the target operation live as the approving actor through `OperationBus` — so the reviewer MUST hold the target operation's live permissions, and an agent with only `proposal.create` can NEVER self-approve.
  - `proposal.approve` MUST verify `beforeHash` drift against a fresh `dryRun: true` check before applying live (throwing `ProposalConflictException` unless `force: true` is explicitly passed).
- **No Unnecessary Cross-Module Coupling**: Runtime dependencies are strictly `phramecms/core`, `phramecms/database`, `psr/clock`, and `psr/container` (no runtime dependency on `entity`, `config`, `user`, `mcp`, or `admin`).

## Dependencies
- `phramecms/core`, `phramecms/database` (`^0.2` via Packagist), `psr/clock` (`^1.0`), `psr/container` (`^2.0`)
- `phramecms/user` and `phramecms/config` may be used in `require-dev` for integration tests.

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Proposal\` -> `src/`, tests: `PhrameCms\Proposal\Tests\` -> `tests/`.
- PHPStan level `max`, PER-CS (`php-cs-fixer`), PHPUnit 13, Infection mutation testing (`>= 70%` MSI).

## Workflow & Verification
1. Pick issues with `status/ready` + zero open GitHub issue blockers.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>` (or `chore/...`), implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.

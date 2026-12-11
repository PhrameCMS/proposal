<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Tests\Storage;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Database\Schema\TableBlueprint;
use PhrameCms\Proposal\Exception\ProposalException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalQuery;
use PhrameCms\Proposal\Model\ProposalStatus;
use PhrameCms\Proposal\ProposalModule;
use PhrameCms\Proposal\Storage\DatabaseProposalRepository;
use PhrameCms\Proposal\Storage\ProposalSchemaInstaller;

final class DatabaseProposalRepositoryTest extends TestCase
{
    /**
     * @return iterable<string, array{0: callable(): ConnectionInterface}>
     */
    public static function connectionProvider(): iterable
    {
        yield 'in-memory' => [static fn(): ConnectionInterface => new InMemoryConnection()];

        if (extension_loaded('pdo_sqlite')) {
            yield 'sqlite-memory' => [static fn(): ConnectionInterface => DbalConnection::fromDsn('sqlite:///:memory:')];
        }
    }

    /**
     * @param callable(): ConnectionInterface $connectionFactory
     */
    #[DataProvider('connectionProvider')]
    public function testEnsureSchemaIsIdempotent(callable $connectionFactory): void
    {
        $connection = $connectionFactory();
        $installer = new ProposalSchemaInstaller($connection);

        self::assertSame(ProposalSchemaInstaller::TABLE_PROPOSALS, $installer->tableName());
        self::assertInstanceOf(SchemaInstallerInterface::class, $installer);
        self::assertSame(ProposalModule::NAME, $installer->name());
        self::assertSame([ProposalSchemaInstaller::TABLE_PROPOSALS], $installer->tables());
        self::assertFalse($installer->isInstalled());

        $installer->ensureSchema();
        self::assertTrue($installer->isInstalled());

        // Calling ensureSchema() and install() repeatedly must remain idempotent.
        $installer->ensureSchema();
        $installer->install();
        self::assertTrue($installer->isInstalled());
        self::assertTrue($connection->schema()->hasColumn(ProposalSchemaInstaller::TABLE_PROPOSALS, 'status'));
        self::assertTrue($connection->schema()->hasColumn(ProposalSchemaInstaller::TABLE_PROPOSALS, 'proposed_by'));
        self::assertTrue($connection->schema()->hasColumn(ProposalSchemaInstaller::TABLE_PROPOSALS, 'created_at'));
    }

    public function testSchemaInstallerRejectsInvalidTableName(): void
    {
        $this->expectException(ProposalException::class);

        new ProposalSchemaInstaller(new InMemoryConnection(), null, 'invalid-table-name');
    }

    /**
     * @param callable(): ConnectionInterface $connectionFactory
     */
    #[DataProvider('connectionProvider')]
    public function testSchemaInstallerSupportsCustomTableNameAndRunsIdempotentlyViaRunner(callable $connectionFactory): void
    {
        $connection = $connectionFactory();
        $installer = new ProposalSchemaInstaller($connection, null, 'custom_proposals');

        self::assertSame(ProposalModule::NAME, $installer->name());
        self::assertSame('custom_proposals', $installer->tableName());
        self::assertSame(['custom_proposals'], $installer->tables());

        $runner = new SchemaInstallRunner([$installer]);

        self::assertSame(
            [
                ProposalModule::NAME => [
                    'name' => ProposalModule::NAME,
                    'installed' => false,
                    'tables' => ['custom_proposals'],
                ],
            ],
            $runner->status(),
        );

        $firstReport = $runner->installAll();
        self::assertSame([ProposalModule::NAME], $firstReport->installers);
        self::assertSame(['custom_proposals'], $firstReport->tables);
        self::assertSame([ProposalModule::NAME => ['custom_proposals']], $firstReport->tablesByInstaller);
        self::assertTrue($installer->isInstalled());
        self::assertTrue($connection->schema()->hasTable('custom_proposals'));

        self::assertSame(
            [
                ProposalModule::NAME => [
                    'name' => ProposalModule::NAME,
                    'installed' => true,
                    'tables' => ['custom_proposals'],
                ],
            ],
            $runner->status(),
        );

        $secondReport = $runner->installAll();
        self::assertSame($firstReport->toArray(), $secondReport->toArray());
        self::assertTrue($installer->isInstalled());
    }

    public function testSchemaInstallerDefinesExpectedColumnsPrimaryKeyAndIndexes(): void
    {
        $spySchema = new class implements SchemaBuilderInterface {
            public ?TableBlueprint $capturedBlueprint = null;

            public int $hasTableCalls = 0;

            private bool $created = false;

            public function createTable(string $name, callable $callback): void
            {
                $blueprint = new TableBlueprint($name);
                $callback($blueprint);
                $this->capturedBlueprint = $blueprint;
                $this->created = true;
            }

            public function alterTable(string $name, callable $callback): void {}

            public function dropTableIfExists(string $name): void {}

            public function hasTable(string $name): bool
            {
                $this->hasTableCalls++;

                return $this->created;
            }

            public function hasColumn(string $table, string $column): bool
            {
                return false;
            }
        };

        $installer = new ProposalSchemaInstaller(new InMemoryConnection(), $spySchema);
        $installer->ensureSchema();
        $installer->ensureSchema();

        self::assertSame(1, $spySchema->hasTableCalls);
        self::assertInstanceOf(TableBlueprint::class, $spySchema->capturedBlueprint);
        $capturedBlueprint = $spySchema->capturedBlueprint;
        self::assertSame(['id'], $capturedBlueprint->primaryKeyColumns());

        $indexedColumns = array_map(
            static fn($index): array => $index->columns,
            $capturedBlueprint->indexes(),
        );
        self::assertSame([['status'], ['proposed_by'], ['created_at']], $indexedColumns);

        $columnsByName = [];
        foreach ($capturedBlueprint->columns() as $column) {
            $columnsByName[$column->name] = $column;
        }

        self::assertCount(18, $columnsByName);
        self::assertSame(ColumnType::String, $columnsByName['id']->type);
        self::assertSame(64, $columnsByName['id']->length);
        self::assertFalse($columnsByName['id']->nullable);
        self::assertSame(191, $columnsByName['operation']->length);
        self::assertSame(ColumnType::Text, $columnsByName['input']->type);
        self::assertTrue($columnsByName['target']->nullable);
        self::assertSame(255, $columnsByName['target']->length);
        self::assertSame(32, $columnsByName['status']->length);
        self::assertTrue($columnsByName['diff']->nullable);
        self::assertSame(128, $columnsByName['before_hash']->length);
        self::assertSame(128, $columnsByName['after_hash']->length);
        self::assertSame(191, $columnsByName['proposed_by']->length);
        self::assertSame(32, $columnsByName['proposed_by_type']->length);
        self::assertSame(191, $columnsByName['on_behalf_of']->length);
        self::assertSame(191, $columnsByName['reviewed_by']->length);
        self::assertTrue($columnsByName['review_note']->nullable);
        self::assertSame(191, $columnsByName['applied_correlation_id']->length);
        self::assertSame(64, $columnsByName['created_at']->length);
        self::assertSame(64, $columnsByName['updated_at']->length);
        self::assertSame(64, $columnsByName['reviewed_at']->length);
        self::assertTrue($columnsByName['reviewed_at']->nullable);
    }

    /**
     * @param callable(): ConnectionInterface $connectionFactory
     */
    #[DataProvider('connectionProvider')]
    public function testSaveAndFindByIdRoundTrip(callable $connectionFactory): void
    {
        $repository = new DatabaseProposalRepository($connectionFactory());

        self::assertNull($repository->findById('prop_missing'));

        $createdAt = new DateTimeImmutable('2026-11-25T11:30:15.123456+01:00');
        $updatedAt = new DateTimeImmutable('2026-11-25T11:35:00.654321+01:00');

        $proposal = new Proposal(
            id: 'prop_' . str_repeat('1', 32),
            operation: 'config.set',
            input: ['name' => 'system.site', 'data' => ['title' => 'Phrame']],
            target: 'system.site',
            status: ProposalStatus::Pending,
            diff: ['before' => ['title' => 'Old'], 'after' => ['title' => 'Phrame']],
            beforeHash: 'sha256:before_1',
            afterHash: 'sha256:after_1',
            reason: 'Refresh site title',
            proposedBy: 'agent_editor',
            proposedByType: ActorType::Agent,
            onBehalfOf: 'user_alice',
            reviewedBy: null,
            reviewNote: null,
            appliedCorrelationId: null,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            reviewedAt: null,
        );

        $repository->save($proposal);

        $loaded = $repository->findById($proposal->id);
        self::assertNotNull($loaded);
        self::assertSame($proposal->id, $loaded->id);
        self::assertSame('config.set', $loaded->operation);
        self::assertSame(['name' => 'system.site', 'data' => ['title' => 'Phrame']], $loaded->input);
        self::assertSame('system.site', $loaded->target);
        self::assertSame(ProposalStatus::Pending, $loaded->status);
        self::assertSame(['before' => ['title' => 'Old'], 'after' => ['title' => 'Phrame']], $loaded->diff);
        self::assertSame('sha256:before_1', $loaded->beforeHash);
        self::assertSame('sha256:after_1', $loaded->afterHash);
        self::assertSame('Refresh site title', $loaded->reason);
        self::assertSame('agent_editor', $loaded->proposedBy);
        self::assertSame(ActorType::Agent, $loaded->proposedByType);
        self::assertSame('user_alice', $loaded->onBehalfOf);
        self::assertNull($loaded->reviewedBy);
        self::assertNull($loaded->reviewNote);
        self::assertNull($loaded->appliedCorrelationId);
        self::assertSame('2026-11-25T10:30:15.123456Z', $loaded->createdAt->format('Y-m-d\TH:i:s.u\Z'));
        self::assertSame('2026-11-25T10:35:00.654321Z', $loaded->updatedAt->format('Y-m-d\TH:i:s.u\Z'));
        self::assertNull($loaded->reviewedAt);
    }

    /**
     * @param callable(): ConnectionInterface $connectionFactory
     */
    #[DataProvider('connectionProvider')]
    public function testSaveUpdatesExistingProposalWithReviewMetadata(callable $connectionFactory): void
    {
        $repository = new DatabaseProposalRepository($connectionFactory());

        $createdAt = new DateTimeImmutable('2026-11-25T10:00:00.000000Z', new DateTimeZone('UTC'));
        $proposal = $this->makeProposal(
            id: 'prop_' . str_repeat('2', 32),
            status: ProposalStatus::Pending,
            createdAt: $createdAt,
            diff: null,
            target: null,
        );
        $repository->save($proposal);

        $reviewedAt = new DateTimeImmutable('2026-11-25T10:15:30.250000Z', new DateTimeZone('UTC'));
        $approved = new Proposal(
            id: $proposal->id,
            operation: $proposal->operation,
            input: $proposal->input,
            target: 'entity:article:1',
            status: ProposalStatus::Approved,
            diff: ['changed' => ['title']],
            beforeHash: 'sha256:before_2',
            afterHash: 'sha256:after_2',
            reason: $proposal->reason,
            proposedBy: $proposal->proposedBy,
            proposedByType: $proposal->proposedByType,
            onBehalfOf: $proposal->onBehalfOf,
            reviewedBy: 'user_reviewer',
            reviewNote: 'Approved after review',
            appliedCorrelationId: 'corr_apply_99',
            createdAt: $createdAt,
            updatedAt: $reviewedAt,
            reviewedAt: $reviewedAt,
        );

        $repository->save($approved);

        $loaded = $repository->findById($proposal->id);
        self::assertNotNull($loaded);
        self::assertSame(ProposalStatus::Approved, $loaded->status);
        self::assertSame('entity:article:1', $loaded->target);
        self::assertSame(['changed' => ['title']], $loaded->diff);
        self::assertSame('user_reviewer', $loaded->reviewedBy);
        self::assertSame('Approved after review', $loaded->reviewNote);
        self::assertSame('corr_apply_99', $loaded->appliedCorrelationId);
        self::assertNotNull($loaded->reviewedAt);
        self::assertSame('2026-11-25T10:15:30.250000Z', $loaded->reviewedAt->format('Y-m-d\TH:i:s.u\Z'));

        $page = $repository->list(new ProposalQuery());
        self::assertSame(1, $page->total);
        self::assertCount(1, $page->items);
    }

    /**
     * @param callable(): ConnectionInterface $connectionFactory
     */
    #[DataProvider('connectionProvider')]
    public function testListFiltersPaginationOrderingAndCounts(callable $connectionFactory): void
    {
        $repository = new DatabaseProposalRepository($connectionFactory());

        self::assertSame(
            [
                'pending' => 0,
                'approved' => 0,
                'rejected' => 0,
                'cancelled' => 0,
            ],
            $repository->countByStatus(),
        );

        $p1 = $this->makeProposal(
            id: 'prop_0001',
            operation: 'config.set',
            status: ProposalStatus::Pending,
            proposedBy: 'agent_a',
            createdAt: new DateTimeImmutable('2026-11-25T10:00:01.000000Z'),
        );
        $p2 = $this->makeProposal(
            id: 'prop_0002',
            operation: 'entity.update',
            status: ProposalStatus::Pending,
            proposedBy: 'agent_b',
            createdAt: new DateTimeImmutable('2026-11-25T10:00:02.000000Z'),
        );
        $p3 = $this->makeProposal(
            id: 'prop_0003',
            operation: 'config.set',
            status: ProposalStatus::Approved,
            proposedBy: 'agent_a',
            createdAt: new DateTimeImmutable('2026-11-25T10:00:03.000000Z'),
        );
        $p4 = $this->makeProposal(
            id: 'prop_0004',
            operation: 'entity.update',
            status: ProposalStatus::Rejected,
            proposedBy: 'agent_a',
            createdAt: new DateTimeImmutable('2026-11-25T10:00:04.000000Z'),
        );
        $p5 = $this->makeProposal(
            id: 'prop_0005',
            operation: 'config.set',
            status: ProposalStatus::Cancelled,
            proposedBy: 'agent_b',
            createdAt: new DateTimeImmutable('2026-11-25T10:00:04.000000Z'),
        );

        foreach ([$p1, $p2, $p3, $p4, $p5] as $proposal) {
            $repository->save($proposal);
        }

        // Counts across all statuses.
        self::assertSame(
            [
                'pending' => 2,
                'approved' => 1,
                'rejected' => 1,
                'cancelled' => 1,
            ],
            $repository->countByStatus(),
        );

        // Counts scoped to individual proposers.
        self::assertSame(
            [
                'pending' => 1,
                'approved' => 1,
                'rejected' => 1,
                'cancelled' => 0,
            ],
            $repository->countByStatus('agent_a'),
        );
        self::assertSame(
            [
                'pending' => 1,
                'approved' => 0,
                'rejected' => 0,
                'cancelled' => 1,
            ],
            $repository->countByStatus('agent_b'),
        );
        self::assertSame(
            [
                'pending' => 0,
                'approved' => 0,
                'rejected' => 0,
                'cancelled' => 0,
            ],
            $repository->countByStatus('agent_none'),
        );

        // Default list ordered newest-first, tie-broken by id DESC.
        $all = $repository->list(new ProposalQuery());
        self::assertSame(5, $all->total);
        self::assertSame(50, $all->limit);
        self::assertSame(0, $all->offset);
        self::assertSame(
            ['prop_0005', 'prop_0004', 'prop_0003', 'prop_0002', 'prop_0001'],
            array_map(static fn(Proposal $item): string => $item->id, $all->items),
        );

        // Pagination.
        $pageOne = $repository->list(new ProposalQuery(limit: 2, offset: 0));
        self::assertSame(5, $pageOne->total);
        self::assertSame(2, $pageOne->limit);
        self::assertSame(0, $pageOne->offset);
        self::assertSame(
            ['prop_0005', 'prop_0004'],
            array_map(static fn(Proposal $item): string => $item->id, $pageOne->items),
        );

        $pageTwo = $repository->list(new ProposalQuery(limit: 2, offset: 2));
        self::assertSame(5, $pageTwo->total);
        self::assertSame(2, $pageTwo->limit);
        self::assertSame(2, $pageTwo->offset);
        self::assertSame(
            ['prop_0003', 'prop_0002'],
            array_map(static fn(Proposal $item): string => $item->id, $pageTwo->items),
        );

        $beyondEnd = $repository->list(new ProposalQuery(limit: 2, offset: 10));
        self::assertSame(5, $beyondEnd->total);
        self::assertSame([], $beyondEnd->items);

        // Filter by status.
        $pending = $repository->list(new ProposalQuery(status: ProposalStatus::Pending));
        self::assertSame(2, $pending->total);
        self::assertSame(
            ['prop_0002', 'prop_0001'],
            array_map(static fn(Proposal $item): string => $item->id, $pending->items),
        );

        // Filter by operation.
        $configOps = $repository->list(new ProposalQuery(operation: 'config.set'));
        self::assertSame(3, $configOps->total);
        self::assertSame(
            ['prop_0005', 'prop_0003', 'prop_0001'],
            array_map(static fn(Proposal $item): string => $item->id, $configOps->items),
        );

        // Filter by proposedBy.
        $byAgentA = $repository->list(new ProposalQuery(proposedBy: 'agent_a'));
        self::assertSame(3, $byAgentA->total);
        self::assertSame(
            ['prop_0004', 'prop_0003', 'prop_0001'],
            array_map(static fn(Proposal $item): string => $item->id, $byAgentA->items),
        );

        // Combined filters with pagination.
        $combined = $repository->list(new ProposalQuery(
            status: ProposalStatus::Pending,
            operation: 'config.set',
            proposedBy: 'agent_a',
            limit: 1,
            offset: 0,
        ));
        self::assertSame(1, $combined->total);
        self::assertCount(1, $combined->items);
        self::assertSame('prop_0001', $combined->items[0]->id);
    }

    public function testSaveRejectsUnencodableJsonPayload(): void
    {
        $repository = new DatabaseProposalRepository(new InMemoryConnection());

        $badProposal = new Proposal(
            id: 'prop_bad_json',
            operation: 'config.set',
            input: ['bad' => INF],
            target: null,
            status: ProposalStatus::Pending,
            diff: null,
            beforeHash: null,
            afterHash: null,
            reason: 'Invalid float',
            proposedBy: 'agent_1',
            proposedByType: ActorType::Agent,
            onBehalfOf: null,
            reviewedBy: null,
            reviewNote: null,
            appliedCorrelationId: null,
            createdAt: new DateTimeImmutable('2026-11-25T10:00:00Z'),
            updatedAt: new DateTimeImmutable('2026-11-25T10:00:00Z'),
            reviewedAt: null,
        );

        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Failed to encode proposal "prop_bad_json" payload as JSON');

        $repository->save($badProposal);
    }

    public function testHydrationRejectsCorruptedRowData(): void
    {
        $connection = new InMemoryConnection();
        $installer = new ProposalSchemaInstaller($connection);
        $installer->ensureSchema();
        $repository = new DatabaseProposalRepository($connection, $installer);

        // Unknown status.
        $connection->query()->table(ProposalSchemaInstaller::TABLE_PROPOSALS)->insert([
            'id' => 'prop_bad_status',
            'operation' => 'config.set',
            'input' => '{}',
            'target' => null,
            'status' => 'bogus',
            'diff' => null,
            'before_hash' => null,
            'after_hash' => null,
            'reason' => 'test',
            'proposed_by' => 'agent_1',
            'proposed_by_type' => 'agent',
            'on_behalf_of' => null,
            'reviewed_by' => null,
            'review_note' => null,
            'applied_correlation_id' => null,
            'created_at' => '2026-11-25T10:00:00.000000Z',
            'updated_at' => '2026-11-25T10:00:00.000000Z',
            'reviewed_at' => null,
        ]);

        try {
            $repository->findById('prop_bad_status');
            self::fail('Expected ProposalException for unknown status.');
        } catch (ProposalException $e) {
            self::assertSame('Unknown proposal status "bogus".', $e->getMessage());
        }

        // Unknown actor type.
        $connection->query()->table(ProposalSchemaInstaller::TABLE_PROPOSALS)->insert([
            'id' => 'prop_bad_actor',
            'operation' => 'config.set',
            'input' => '{}',
            'target' => null,
            'status' => 'pending',
            'diff' => null,
            'before_hash' => null,
            'after_hash' => null,
            'reason' => 'test',
            'proposed_by' => 'agent_1',
            'proposed_by_type' => 'robot',
            'on_behalf_of' => null,
            'reviewed_by' => null,
            'review_note' => null,
            'applied_correlation_id' => null,
            'created_at' => '2026-11-25T10:00:00.000000Z',
            'updated_at' => '2026-11-25T10:00:00.000000Z',
            'reviewed_at' => null,
        ]);

        try {
            $repository->findById('prop_bad_actor');
            self::fail('Expected ProposalException for unknown actor type.');
        } catch (ProposalException $e) {
            self::assertSame('Unknown proposal actor type "robot".', $e->getMessage());
        }

        // Malformed JSON.
        $connection->query()->table(ProposalSchemaInstaller::TABLE_PROPOSALS)->insert([
            'id' => 'prop_malformed_json',
            'operation' => 'config.set',
            'input' => '{not-json',
            'target' => null,
            'status' => 'pending',
            'diff' => null,
            'before_hash' => null,
            'after_hash' => null,
            'reason' => 'test',
            'proposed_by' => 'agent_1',
            'proposed_by_type' => 'agent',
            'on_behalf_of' => null,
            'reviewed_by' => null,
            'review_note' => null,
            'applied_correlation_id' => null,
            'created_at' => '2026-11-25T10:00:00.000000Z',
            'updated_at' => '2026-11-25T10:00:00.000000Z',
            'reviewed_at' => null,
        ]);

        try {
            $repository->findById('prop_malformed_json');
            self::fail('Expected ProposalException for invalid JSON.');
        } catch (ProposalException $e) {
            self::assertStringContainsString('Column "input" contains invalid JSON', $e->getMessage());
        }

        // Scalar JSON instead of object/array.
        $connection->query()->table(ProposalSchemaInstaller::TABLE_PROPOSALS)->insert([
            'id' => 'prop_scalar_json',
            'operation' => 'config.set',
            'input' => '"scalar"',
            'target' => null,
            'status' => 'pending',
            'diff' => null,
            'before_hash' => null,
            'after_hash' => null,
            'reason' => 'test',
            'proposed_by' => 'agent_1',
            'proposed_by_type' => 'agent',
            'on_behalf_of' => null,
            'reviewed_by' => null,
            'review_note' => null,
            'applied_correlation_id' => null,
            'created_at' => '2026-11-25T10:00:00.000000Z',
            'updated_at' => '2026-11-25T10:00:00.000000Z',
            'reviewed_at' => null,
        ]);

        try {
            $repository->findById('prop_scalar_json');
            self::fail('Expected ProposalException for non-object JSON.');
        } catch (ProposalException $e) {
            self::assertSame('Column "input" must decode to a JSON object.', $e->getMessage());
        }

        // Invalid timestamp.
        $connection->query()->table(ProposalSchemaInstaller::TABLE_PROPOSALS)->insert([
            'id' => 'prop_bad_ts',
            'operation' => 'config.set',
            'input' => '{}',
            'target' => null,
            'status' => 'pending',
            'diff' => null,
            'before_hash' => null,
            'after_hash' => null,
            'reason' => 'test',
            'proposed_by' => 'agent_1',
            'proposed_by_type' => 'agent',
            'on_behalf_of' => null,
            'reviewed_by' => null,
            'review_note' => null,
            'applied_correlation_id' => null,
            'created_at' => 'not-a-timestamp',
            'updated_at' => '2026-11-25T10:00:00.000000Z',
            'reviewed_at' => null,
        ]);

        try {
            $repository->findById('prop_bad_ts');
            self::fail('Expected ProposalException for invalid timestamp.');
        } catch (ProposalException $e) {
            self::assertSame('Column "created_at" contains an invalid timestamp "not-a-timestamp".', $e->getMessage());
        }

        // Fallback ISO-8601 timestamp without microseconds still parses into UTC.
        $connection->query()->table(ProposalSchemaInstaller::TABLE_PROPOSALS)->insert([
            'id' => 'prop_fallback_ts',
            'operation' => 'config.set',
            'input' => '{"a":1}',
            'target' => null,
            'status' => 'pending',
            'diff' => null,
            'before_hash' => null,
            'after_hash' => null,
            'reason' => 'test',
            'proposed_by' => 'agent_1',
            'proposed_by_type' => 'agent',
            'on_behalf_of' => null,
            'reviewed_by' => null,
            'review_note' => null,
            'applied_correlation_id' => null,
            'created_at' => '2026-11-25T12:00:00+02:00',
            'updated_at' => '2026-11-25T12:00:00+02:00',
            'reviewed_at' => null,
        ]);

        $fallbackLoaded = $repository->findById('prop_fallback_ts');
        self::assertNotNull($fallbackLoaded);
        self::assertSame('2026-11-25T10:00:00+00:00', $fallbackLoaded->createdAt->format('c'));
    }

    /**
     * @param callable(): ConnectionInterface $connectionFactory
     */
    #[DataProvider('connectionProvider')]
    public function testTransitionStatusEnsuresSchemaAndReturnsFalseForMissingProposal(callable $connectionFactory): void
    {
        $connection = $connectionFactory();
        $repository = new DatabaseProposalRepository($connection);

        $approvedMissing = $this->makeProposal(
            id: 'prop_missing_transition',
            status: ProposalStatus::Approved,
        );

        self::assertFalse($repository->transitionStatus($approvedMissing, ProposalStatus::Pending));
        self::assertTrue($connection->schema()->hasTable(ProposalSchemaInstaller::TABLE_PROPOSALS));
        self::assertNull($repository->findById('prop_missing_transition'));
    }

    /**
     * @param callable(): ConnectionInterface $connectionFactory
     */
    #[DataProvider('connectionProvider')]
    public function testTransitionStatusClaimsPendingOnceAndRejectsSubsequentOrNonPendingCalls(callable $connectionFactory): void
    {
        $repository = new DatabaseProposalRepository($connectionFactory());

        $pending = $this->makeProposal(
            id: 'prop_atomic_1',
            status: ProposalStatus::Pending,
            createdAt: new DateTimeImmutable('2026-11-25T10:00:00.000000Z', new DateTimeZone('UTC')),
        );
        $rejected = $this->makeProposal(
            id: 'prop_atomic_rejected',
            status: ProposalStatus::Rejected,
        );
        $cancelled = $this->makeProposal(
            id: 'prop_atomic_cancelled',
            status: ProposalStatus::Cancelled,
        );

        $repository->save($pending);
        $repository->save($rejected);
        $repository->save($cancelled);

        $firstClaimAt = new DateTimeImmutable('2026-11-25T10:05:00.000000Z', new DateTimeZone('UTC'));
        $firstClaim = new Proposal(
            id: $pending->id,
            operation: $pending->operation,
            input: $pending->input,
            target: $pending->target,
            status: ProposalStatus::Approved,
            diff: $pending->diff,
            beforeHash: $pending->beforeHash,
            afterHash: $pending->afterHash,
            reason: $pending->reason,
            proposedBy: $pending->proposedBy,
            proposedByType: $pending->proposedByType,
            onBehalfOf: $pending->onBehalfOf,
            reviewedBy: 'user_reviewer_1',
            reviewNote: 'First claim wins',
            appliedCorrelationId: 'corr_claim_1',
            createdAt: $pending->createdAt,
            updatedAt: $firstClaimAt,
            reviewedAt: $firstClaimAt,
        );

        self::assertTrue($repository->transitionStatus($firstClaim, ProposalStatus::Pending));

        $afterFirstClaim = $repository->findById($pending->id);
        self::assertNotNull($afterFirstClaim);
        self::assertSame(ProposalStatus::Approved, $afterFirstClaim->status);
        self::assertSame('user_reviewer_1', $afterFirstClaim->reviewedBy);
        self::assertSame('First claim wins', $afterFirstClaim->reviewNote);
        self::assertSame('corr_claim_1', $afterFirstClaim->appliedCorrelationId);
        self::assertNotNull($afterFirstClaim->reviewedAt);
        self::assertSame('2026-11-25T10:05:00.000000Z', $afterFirstClaim->reviewedAt->format('Y-m-d\TH:i:s.u\Z'));

        // A competing caller attempting the same Pending -> Approved transition must fail without overwriting the row.
        $secondClaimAt = new DateTimeImmutable('2026-11-25T10:06:00.000000Z', new DateTimeZone('UTC'));
        $secondClaim = new Proposal(
            id: $pending->id,
            operation: $pending->operation,
            input: $pending->input,
            target: 'corrupted:target',
            status: ProposalStatus::Approved,
            diff: ['corrupted' => true],
            beforeHash: $pending->beforeHash,
            afterHash: $pending->afterHash,
            reason: $pending->reason,
            proposedBy: $pending->proposedBy,
            proposedByType: $pending->proposedByType,
            onBehalfOf: $pending->onBehalfOf,
            reviewedBy: 'user_reviewer_2',
            reviewNote: 'Competing claim',
            appliedCorrelationId: 'corr_claim_2',
            createdAt: $pending->createdAt,
            updatedAt: $secondClaimAt,
            reviewedAt: $secondClaimAt,
        );

        self::assertFalse($repository->transitionStatus($secondClaim, ProposalStatus::Pending));

        $afterSecondAttempt = $repository->findById($pending->id);
        self::assertNotNull($afterSecondAttempt);
        self::assertSame(ProposalStatus::Approved, $afterSecondAttempt->status);
        self::assertSame('user_reviewer_1', $afterSecondAttempt->reviewedBy);
        self::assertSame('First claim wins', $afterSecondAttempt->reviewNote);
        self::assertSame('corr_claim_1', $afterSecondAttempt->appliedCorrelationId);
        self::assertSame($pending->target, $afterSecondAttempt->target);
        self::assertSame($pending->diff, $afterSecondAttempt->diff);

        // Conditional rollback Approved -> Pending succeeds once and rejects a duplicate rollback.
        self::assertTrue($repository->transitionStatus($pending, ProposalStatus::Approved));
        $afterRollback = $repository->findById($pending->id);
        self::assertNotNull($afterRollback);
        self::assertSame(ProposalStatus::Pending, $afterRollback->status);
        self::assertNull($afterRollback->reviewedBy);
        self::assertNull($afterRollback->reviewNote);
        self::assertNull($afterRollback->appliedCorrelationId);
        self::assertNull($afterRollback->reviewedAt);

        self::assertFalse($repository->transitionStatus($pending, ProposalStatus::Approved));

        // Non-pending proposals cannot be claimed from Pending without corrupting their rows.
        $claimRejected = $this->makeProposal(id: $rejected->id, status: ProposalStatus::Approved);
        $claimCancelled = $this->makeProposal(id: $cancelled->id, status: ProposalStatus::Approved);
        self::assertFalse($repository->transitionStatus($claimRejected, ProposalStatus::Pending));
        self::assertFalse($repository->transitionStatus($claimCancelled, ProposalStatus::Pending));
        self::assertSame(ProposalStatus::Rejected, $repository->findById($rejected->id)?->status);
        self::assertSame(ProposalStatus::Cancelled, $repository->findById($cancelled->id)?->status);
    }

    public function testTransitionStatusRejectsSameExpectedStatusAndUnencodablePayload(): void
    {
        $repository = new DatabaseProposalRepository(new InMemoryConnection());

        $pending = $this->makeProposal(id: 'prop_same_status', status: ProposalStatus::Pending);
        $repository->save($pending);

        try {
            $repository->transitionStatus($pending, ProposalStatus::Pending);
            self::fail('Expected ProposalException when transitioning to the same expected status.');
        } catch (ProposalException $e) {
            self::assertSame(
                'Cannot transition proposal "prop_same_status" to its current expected status "pending".',
                $e->getMessage(),
            );
        }

        $badJsonProposal = new Proposal(
            id: 'prop_bad_transition_json',
            operation: 'config.set',
            input: ['bad' => INF],
            target: null,
            status: ProposalStatus::Approved,
            diff: null,
            beforeHash: null,
            afterHash: null,
            reason: 'Invalid float',
            proposedBy: 'agent_1',
            proposedByType: ActorType::Agent,
            onBehalfOf: null,
            reviewedBy: null,
            reviewNote: null,
            appliedCorrelationId: null,
            createdAt: new DateTimeImmutable('2026-11-25T10:00:00Z'),
            updatedAt: new DateTimeImmutable('2026-11-25T10:00:00Z'),
            reviewedAt: null,
        );

        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Failed to encode proposal "prop_bad_transition_json" payload as JSON');
        $repository->transitionStatus($badJsonProposal, ProposalStatus::Pending);
    }

    /**
     * @param array<string, mixed>|null $diff
     */
    private function makeProposal(
        string $id,
        string $operation = 'config.set',
        ProposalStatus $status = ProposalStatus::Pending,
        string $proposedBy = 'agent_1',
        ?DateTimeImmutable $createdAt = null,
        ?array $diff = ['before' => [], 'after' => ['a' => 1]],
        ?string $target = 'system.site',
    ): Proposal {
        $timestamp = $createdAt ?? new DateTimeImmutable('2026-11-25T10:00:00.000000Z', new DateTimeZone('UTC'));

        return new Proposal(
            id: $id,
            operation: $operation,
            input: ['name' => 'system.site'],
            target: $target,
            status: $status,
            diff: $diff,
            beforeHash: 'sha256:before',
            afterHash: 'sha256:after',
            reason: 'Change reason',
            proposedBy: $proposedBy,
            proposedByType: ActorType::Agent,
            onBehalfOf: null,
            reviewedBy: null,
            reviewNote: null,
            appliedCorrelationId: null,
            createdAt: $timestamp,
            updatedAt: $timestamp,
            reviewedAt: null,
        );
    }
}

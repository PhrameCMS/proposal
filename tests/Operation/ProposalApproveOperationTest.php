<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Tests\Operation;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Exception\InvalidProposalStateException;
use PhrameCms\Proposal\Exception\ProposalConflictException;
use PhrameCms\Proposal\Exception\ProposalException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalPage;
use PhrameCms\Proposal\Model\ProposalQuery;
use PhrameCms\Proposal\Model\ProposalStatus;
use PhrameCms\Proposal\Operation\ProposalApproveOperation;
use PhrameCms\Proposal\Storage\DatabaseProposalRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;

final class ProposalApproveOperationTest extends TestCase
{
    /**
     * @return iterable<string, array{0: ?Proposal, 1: ?ProposalStatus, 2: string}>
     */
    public static function lostRaceLatestProposalProvider(): iterable
    {
        yield 'already approved by concurrent caller' => [
            self::buildProposal('prop_race', status: ProposalStatus::Approved, reviewedBy: 'other_reviewer'),
            ProposalStatus::Approved,
            'Cannot approve proposal "prop_race" because its status is "approved" (expected "pending").',
        ];

        yield 'rejected by concurrent caller' => [
            self::buildProposal('prop_race', status: ProposalStatus::Rejected, reviewedBy: 'other_reviewer'),
            ProposalStatus::Rejected,
            'Cannot approve proposal "prop_race" because its status is "rejected" (expected "pending").',
        ];

        yield 'cancelled by proposer during race' => [
            self::buildProposal('prop_race', status: ProposalStatus::Cancelled, reviewedBy: 'agent_proposer'),
            ProposalStatus::Cancelled,
            'Cannot approve proposal "prop_race" because its status is "cancelled" (expected "pending").',
        ];

        yield 're-read sees pending after concurrent claim-rollback' => [
            self::buildProposal('prop_race', status: ProposalStatus::Pending),
            ProposalStatus::Pending,
            'Cannot approve proposal "prop_race" because it was concurrently claimed or modified.',
        ];

        yield 're-read returns null after concurrent delete' => [
            null,
            null,
            'Cannot approve proposal "prop_race" because it was concurrently claimed or modified.',
        ];
    }

    #[DataProvider('lostRaceLatestProposalProvider')]
    public function testLostRaceThrowsInvalidProposalStateExceptionAndNeverExecutesLiveTarget(
        ?Proposal $latestAfterFailedClaim,
        ?ProposalStatus $expectedCurrentStatus,
        string $expectedMessage,
    ): void {
        $initialPending = self::buildProposal('prop_race', status: ProposalStatus::Pending, beforeHash: 'sha256:before_1');
        $claimTime = new DateTimeImmutable('2026-11-26T12:00:00.000000Z', new DateTimeZone('UTC'));
        $clock = $this->fixedClock($claimTime);

        $spyRepo = new class ($initialPending, $latestAfterFailedClaim) implements ProposalRepositoryInterface {
            public int $findCalls = 0;

            public int $saveCalls = 0;

            /** @var list<array{proposal: Proposal, expected: ProposalStatus}> */
            public array $transitions = [];

            public function __construct(
                private Proposal $firstRead,
                private ?Proposal $secondRead,
            ) {}

            public function save(Proposal $proposal): void
            {
                $this->saveCalls++;
            }

            public function transitionStatus(Proposal $proposal, ProposalStatus $expectedStatus): bool
            {
                $this->transitions[] = ['proposal' => $proposal, 'expected' => $expectedStatus];

                return false;
            }

            public function findById(string $id): ?Proposal
            {
                $this->findCalls++;

                return $this->findCalls === 1 ? $this->firstRead : $this->secondRead;
            }

            public function list(ProposalQuery $query): ProposalPage
            {
                return new ProposalPage([], 0, $query->limit, $query->offset);
            }

            public function countByStatus(?string $proposedBy = null): array
            {
                return [];
            }
        };

        $targetOp = $this->createSpyTargetOperation(beforeHash: 'sha256:before_1');
        $bus = $this->createBus($targetOp, $clock);
        $approveOp = new ProposalApproveOperation($spyRepo, $bus, $clock);

        try {
            $approveOp->execute(
                ['id' => 'prop_race', 'review_note' => 'Concurrent approval'],
                $this->context('human_rev', 'corr_race_1'),
            );
            self::fail('Expected InvalidProposalStateException when atomic claim fails.');
        } catch (InvalidProposalStateException $e) {
            self::assertSame('prop_race', $e->proposalId);
            self::assertSame($expectedCurrentStatus, $e->currentStatus);
            self::assertSame($expectedMessage, $e->getMessage());
        }

        // Dry-run preview ran, but live mutation and save() were NEVER called.
        self::assertSame(1, $targetOp->dryRunCalls);
        self::assertSame(0, $targetOp->liveCalls);
        self::assertSame(0, $spyRepo->saveCalls);
        self::assertSame(2, $spyRepo->findCalls);
        self::assertCount(1, $spyRepo->transitions);

        $claimAttempt = $spyRepo->transitions[0];
        self::assertSame(ProposalStatus::Pending, $claimAttempt['expected']);
        self::assertSame(ProposalStatus::Approved, $claimAttempt['proposal']->status);
        self::assertSame('human_rev', $claimAttempt['proposal']->reviewedBy);
        self::assertSame('Concurrent approval', $claimAttempt['proposal']->reviewNote);
        self::assertSame('corr_race_1', $claimAttempt['proposal']->appliedCorrelationId);
        self::assertEquals($claimTime, $claimAttempt['proposal']->updatedAt);
        self::assertEquals($claimTime, $claimAttempt['proposal']->reviewedAt);
        self::assertEquals($initialPending->createdAt, $claimAttempt['proposal']->createdAt);
    }

    public function testDryRunApprovalNeverClaimsOrMutatesProposalState(): void
    {
        $realRepo = new DatabaseProposalRepository(new InMemoryConnection());
        $pending = self::buildProposal('prop_dry_1', status: ProposalStatus::Pending, beforeHash: 'sha256:before_1');
        $realRepo->save($pending);

        $spyRepo = $this->wrapWithSpy($realRepo);
        $targetOp = $this->createSpyTargetOperation(beforeHash: 'sha256:before_1');
        $clock = $this->fixedClock(new DateTimeImmutable('2026-11-26T12:05:00Z', new DateTimeZone('UTC')));
        $approveOp = new ProposalApproveOperation($spyRepo, $this->createBus($targetOp, $clock), $clock);

        $result = $approveOp->execute(
            ['id' => 'prop_dry_1', 'review_note' => 'Preview only'],
            $this->context('human_rev', 'corr_dry_1', dryRun: true),
        );

        self::assertTrue($result->dryRun);
        self::assertFalse($result->data['stale']);
        self::assertNull($result->data['execution']);
        self::assertSame(1, $targetOp->dryRunCalls);
        self::assertSame(0, $targetOp->liveCalls);
        self::assertSame([], $spyRepo->events);

        $stored = $realRepo->findById('prop_dry_1');
        self::assertNotNull($stored);
        self::assertSame(ProposalStatus::Pending, $stored->status);
        self::assertNull($stored->reviewedBy);
        self::assertNull($stored->reviewNote);
        self::assertNull($stored->appliedCorrelationId);
        self::assertNull($stored->reviewedAt);
    }

    public function testBeforeHashConflictDoesNotClaimWhenForceIsFalseAndSucceedsWhenForceIsTrue(): void
    {
        $realRepo = new DatabaseProposalRepository(new InMemoryConnection());
        $pending = self::buildProposal('prop_drift_1', status: ProposalStatus::Pending, beforeHash: 'sha256:original');
        $realRepo->save($pending);

        $spyRepo = $this->wrapWithSpy($realRepo);
        $targetOp = $this->createSpyTargetOperation(beforeHash: 'sha256:drifted');

        $claimAt = new DateTimeImmutable('2026-11-26T12:10:00.000000Z', new DateTimeZone('UTC'));
        $finishAt = new DateTimeImmutable('2026-11-26T12:10:02.000000Z', new DateTimeZone('UTC'));
        $busClock = $this->fixedClock($claimAt);
        $opClock = $this->sequenceClock([$claimAt, $finishAt]);

        $approveOp = new ProposalApproveOperation($spyRepo, $this->createBus($targetOp, $busClock), $opClock);

        try {
            $approveOp->execute(
                ['id' => 'prop_drift_1', 'force' => false],
                $this->context('human_rev', 'corr_conflict'),
            );
            self::fail('Expected ProposalConflictException when beforeHash drifted and force is false.');
        } catch (ProposalConflictException $e) {
            self::assertSame('prop_drift_1', $e->proposalId);
            self::assertSame('sha256:original', $e->expectedBeforeHash);
            self::assertSame('sha256:drifted', $e->actualBeforeHash);
        }

        self::assertSame(1, $targetOp->dryRunCalls);
        self::assertSame(0, $targetOp->liveCalls);
        self::assertSame([], $spyRepo->events);
        self::assertSame(ProposalStatus::Pending, $realRepo->findById('prop_drift_1')?->status);

        // Now force: true must claim Pending -> Approved BEFORE live execution, then save final metadata.
        $result = $approveOp->execute(
            ['id' => 'prop_drift_1', 'force' => true, 'review_note' => 'Force apply'],
            $this->context('human_rev', 'corr_force'),
        );

        self::assertFalse($result->dryRun);
        self::assertTrue($result->data['stale']);
        self::assertIsArray($result->data['proposal']);
        self::assertSame('human_rev', $result->data['proposal']['reviewed_by']);
        self::assertSame('Force apply', $result->data['proposal']['review_note']);
        self::assertSame('corr_force', $result->data['proposal']['applied_correlation_id']);
        self::assertSame('sha256:live_after', $result->data['proposal']['after_hash']);
        self::assertSame($claimAt->format(DateTimeImmutable::ATOM), $result->data['proposal']['reviewed_at']);
        self::assertSame($finishAt->format(DateTimeImmutable::ATOM), $result->data['proposal']['updated_at']);
        self::assertSame(2, $targetOp->dryRunCalls);
        self::assertSame(1, $targetOp->liveCalls);
        self::assertSame(['transition:pending->approved', 'save:approved'], $spyRepo->events);

        $stored = $realRepo->findById('prop_drift_1');
        self::assertSame(ProposalStatus::Approved, $stored->status);
        self::assertSame('dummy:live', $stored->target);
        self::assertSame(['stage' => 'live'], $stored->diff);
        self::assertSame('sha256:live_after', $stored->afterHash);
        self::assertSame('human_rev', $stored->reviewedBy);
        self::assertSame('Force apply', $stored->reviewNote);
        self::assertSame('corr_force', $stored->appliedCorrelationId);
        self::assertEquals($claimAt, $stored->reviewedAt);
        self::assertEquals($finishAt, $stored->updatedAt);
    }

    public function testNonIdempotentNullBeforeHashProposalCannotDoubleExecuteSequentially(): void
    {
        $realRepo = new DatabaseProposalRepository(new InMemoryConnection());
        $createProposal = self::buildProposal(
            id: 'prop_create_1',
            operation: 'dummy.create',
            status: ProposalStatus::Pending,
            beforeHash: null,
        );
        $realRepo->save($createProposal);

        $targetOp = $this->createSpyTargetOperation(name: 'dummy.create', beforeHash: null);
        $clock = $this->fixedClock(new DateTimeImmutable('2026-11-26T12:15:00Z', new DateTimeZone('UTC')));
        $approveOp = new ProposalApproveOperation($realRepo, $this->createBus($targetOp, $clock), $clock);

        $first = $approveOp->execute(['id' => 'prop_create_1'], $this->context('human_rev', 'corr_1'));
        self::assertFalse($first->dryRun);
        self::assertSame(1, $targetOp->liveCalls);

        try {
            $approveOp->execute(['id' => 'prop_create_1'], $this->context('human_rev', 'corr_2'));
            self::fail('Expected InvalidProposalStateException on second approval.');
        } catch (InvalidProposalStateException $e) {
            self::assertSame(ProposalStatus::Approved, $e->currentStatus);
        }

        self::assertSame(1, $targetOp->liveCalls);
    }

    public function testLiveExecutionFailureRollsBackClaimToPendingAndAllowsRetry(): void
    {
        $realRepo = new DatabaseProposalRepository(new InMemoryConnection());
        $pending = self::buildProposal(
            id: 'prop_rollback_1',
            status: ProposalStatus::Pending,
            beforeHash: 'sha256:before_1',
            diff: ['initial' => true],
            target: 'dummy:initial',
            afterHash: 'sha256:initial_after',
        );
        $realRepo->save($pending);

        $spyRepo = $this->wrapWithSpy($realRepo);
        $targetOp = $this->createSpyTargetOperation(beforeHash: 'sha256:before_1', failLiveOnce: true);
        $clock = $this->fixedClock(new DateTimeImmutable('2026-11-26T12:20:00Z', new DateTimeZone('UTC')));
        $approveOp = new ProposalApproveOperation($spyRepo, $this->createBus($targetOp, $clock), $clock);

        try {
            $approveOp->execute(
                ['id' => 'prop_rollback_1', 'review_note' => 'First attempt'],
                $this->context('human_rev', 'corr_fail_1'),
            );
            self::fail('Expected RuntimeException from failing live target operation.');
        } catch (RuntimeException $e) {
            self::assertSame('Target live execution failed.', $e->getMessage());
        }

        self::assertSame(['transition:pending->approved', 'transition:approved->pending'], $spyRepo->events);
        self::assertSame(1, $targetOp->liveCalls);

        $restored = $realRepo->findById('prop_rollback_1');
        self::assertNotNull($restored);
        self::assertSame(ProposalStatus::Pending, $restored->status);
        self::assertNull($restored->reviewedBy);
        self::assertNull($restored->reviewNote);
        self::assertNull($restored->appliedCorrelationId);
        self::assertNull($restored->reviewedAt);
        self::assertEquals($pending->updatedAt, $restored->updatedAt);
        self::assertSame('dummy:initial', $restored->target);
        self::assertSame(['initial' => true], $restored->diff);
        self::assertSame('sha256:initial_after', $restored->afterHash);

        // Retry after transient failure succeeds cleanly.
        $retryResult = $approveOp->execute(
            ['id' => 'prop_rollback_1', 'review_note' => 'Retry succeeds'],
            $this->context('human_rev', 'corr_retry_2'),
        );
        self::assertFalse($retryResult->dryRun);
        self::assertSame(2, $targetOp->liveCalls);
        self::assertSame(ProposalStatus::Approved, $realRepo->findById('prop_rollback_1')?->status);
    }

    public function testRollbackFailureStillRethrowsOriginalLiveExecutionException(): void
    {
        $pending = self::buildProposal('prop_rollback_err', status: ProposalStatus::Pending, beforeHash: 'sha256:before_1');

        $spyRepo = new class ($pending) implements ProposalRepositoryInterface {
            public int $transitionCalls = 0;

            public function __construct(private Proposal $proposal) {}

            public function save(Proposal $proposal): void {}

            public function transitionStatus(Proposal $proposal, ProposalStatus $expectedStatus): bool
            {
                $this->transitionCalls++;
                if ($this->transitionCalls === 1) {
                    return true;
                }

                throw new ProposalException('Database connection lost during rollback.');
            }

            public function findById(string $id): Proposal
            {
                return $this->proposal;
            }

            public function list(ProposalQuery $query): ProposalPage
            {
                return new ProposalPage([], 0, $query->limit, $query->offset);
            }

            public function countByStatus(?string $proposedBy = null): array
            {
                return [];
            }
        };

        $targetOp = $this->createSpyTargetOperation(beforeHash: 'sha256:before_1', failLiveOnce: true);
        $clock = $this->fixedClock(new DateTimeImmutable('2026-11-26T12:25:00Z', new DateTimeZone('UTC')));
        $approveOp = new ProposalApproveOperation($spyRepo, $this->createBus($targetOp, $clock), $clock);

        try {
            $approveOp->execute(['id' => 'prop_rollback_err'], $this->context('human_rev', 'corr_err'));
            self::fail('Expected original RuntimeException even when rollback throws.');
        } catch (RuntimeException $e) {
            self::assertSame('Target live execution failed.', $e->getMessage());
        }

        self::assertSame(2, $spyRepo->transitionCalls);
    }

    private function createBus(OperationInterface $targetOp, ClockInterface $clock): OperationBus
    {
        return new OperationBus(
            registry: new OperationRegistry([$targetOp]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
            clock: $clock,
        );
    }

    /**
     * @return OperationInterface&object{dryRunCalls: int, liveCalls: int}
     */
    private function createSpyTargetOperation(
        string $name = 'dummy.apply',
        ?string $beforeHash = 'sha256:before_1',
        bool $failLiveOnce = false,
    ): OperationInterface {
        return new class ($name, $beforeHash, $failLiveOnce) implements OperationInterface {
            public int $dryRunCalls = 0;

            public int $liveCalls = 0;

            public function __construct(
                private readonly string $name,
                private readonly ?string $beforeHash,
                private bool $failLiveOnce,
            ) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: $this->name,
                    description: 'Spy target operation.',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    mutatesState: true,
                    supportsDryRun: true,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                if ($context->dryRun) {
                    $this->dryRunCalls++;

                    return new OperationResult(
                        data: ['preview' => true],
                        dryRun: true,
                        diff: ['stage' => 'preview'],
                        target: 'dummy:preview',
                        beforeHash: $this->beforeHash,
                        afterHash: 'sha256:preview_after',
                    );
                }

                $this->liveCalls++;

                if ($this->failLiveOnce) {
                    $this->failLiveOnce = false;

                    throw new RuntimeException('Target live execution failed.');
                }

                return new OperationResult(
                    data: ['applied' => true],
                    dryRun: false,
                    diff: ['stage' => 'live'],
                    target: 'dummy:live',
                    beforeHash: $this->beforeHash,
                    afterHash: 'sha256:live_after',
                );
            }
        };
    }

    /**
     * @return ProposalRepositoryInterface&object{events: list<string>}
     */
    private function wrapWithSpy(DatabaseProposalRepository $inner): ProposalRepositoryInterface
    {
        return new class ($inner) implements ProposalRepositoryInterface {
            /** @var list<string> */
            public array $events = [];

            public function __construct(private readonly DatabaseProposalRepository $inner) {}

            public function save(Proposal $proposal): void
            {
                $this->events[] = sprintf('save:%s', $proposal->status->value);
                $this->inner->save($proposal);
            }

            public function transitionStatus(Proposal $proposal, ProposalStatus $expectedStatus): bool
            {
                $this->events[] = sprintf('transition:%s->%s', $expectedStatus->value, $proposal->status->value);

                return $this->inner->transitionStatus($proposal, $expectedStatus);
            }

            public function findById(string $id): ?Proposal
            {
                return $this->inner->findById($id);
            }

            public function list(ProposalQuery $query): ProposalPage
            {
                return $this->inner->list($query);
            }

            public function countByStatus(?string $proposedBy = null): array
            {
                return $this->inner->countByStatus($proposedBy);
            }
        };
    }

    /**
     * @param array<string, mixed>|null $diff
     */
    private static function buildProposal(
        string $id,
        string $operation = 'dummy.apply',
        ProposalStatus $status = ProposalStatus::Pending,
        ?string $beforeHash = 'sha256:before_1',
        ?array $diff = ['stage' => 'initial'],
        ?string $target = 'dummy:initial',
        ?string $afterHash = 'sha256:initial_after',
        ?string $reviewedBy = null,
    ): Proposal {
        $createdAt = new DateTimeImmutable('2026-11-25T10:00:00.000000Z', new DateTimeZone('UTC'));

        return new Proposal(
            id: $id,
            operation: $operation,
            input: ['x' => 1],
            target: $target,
            status: $status,
            diff: $diff,
            beforeHash: $beforeHash,
            afterHash: $afterHash,
            reason: 'Test proposal',
            proposedBy: 'agent_proposer',
            proposedByType: ActorType::Agent,
            onBehalfOf: null,
            reviewedBy: $reviewedBy,
            reviewNote: null,
            appliedCorrelationId: null,
            createdAt: $createdAt,
            updatedAt: $createdAt,
            reviewedAt: $reviewedBy !== null ? $createdAt : null,
        );
    }

    private function fixedClock(DateTimeImmutable $now): ClockInterface
    {
        return new readonly class ($now) implements ClockInterface {
            public function __construct(private DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };
    }

    /**
     * @param non-empty-list<DateTimeImmutable> $timestamps
     */
    private function sequenceClock(array $timestamps): ClockInterface
    {
        return new class ($timestamps) implements ClockInterface {
            private int $index = 0;

            /**
             * @param non-empty-list<DateTimeImmutable> $timestamps
             */
            public function __construct(private readonly array $timestamps) {}

            public function now(): DateTimeImmutable
            {
                $value = $this->timestamps[$this->index] ?? $this->timestamps[array_key_last($this->timestamps)];
                $this->index++;

                return $value;
            }
        };
    }

    private function context(string $actorId, string $correlationId, bool $dryRun = false): ExecutionContext
    {
        $actor = new readonly class ($actorId) implements ActorInterface {
            public function __construct(private string $id) {}

            public function id(): string
            {
                return $this->id;
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            public function scopes(): array
            {
                return ['proposal.review'];
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };

        return new ExecutionContext(
            actor: $actor,
            correlationId: $correlationId,
            dryRun: $dryRun,
            timestamp: new DateTimeImmutable('2026-11-26T12:00:00Z', new DateTimeZone('UTC')),
        );
    }
}

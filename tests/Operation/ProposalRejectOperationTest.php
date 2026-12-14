<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Tests\Operation;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Exception\InvalidProposalStateException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalPage;
use PhrameCms\Proposal\Model\ProposalQuery;
use PhrameCms\Proposal\Model\ProposalStatus;
use PhrameCms\Proposal\Operation\ProposalRejectOperation;
use PhrameCms\Proposal\Storage\DatabaseProposalRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class ProposalRejectOperationTest extends TestCase
{
    /**
     * @return iterable<string, array{0: ?Proposal, 1: ?ProposalStatus, 2: string}>
     */
    public static function lostRaceLatestProposalProvider(): iterable
    {
        yield 'already approved by concurrent caller' => [
            self::buildProposal('prop_race', status: ProposalStatus::Approved, reviewedBy: 'other_reviewer'),
            ProposalStatus::Approved,
            'Cannot reject proposal "prop_race" because its status is "approved" (expected "pending").',
        ];

        yield 'already rejected by concurrent caller' => [
            self::buildProposal('prop_race', status: ProposalStatus::Rejected, reviewedBy: 'other_reviewer'),
            ProposalStatus::Rejected,
            'Cannot reject proposal "prop_race" because its status is "rejected" (expected "pending").',
        ];

        yield 'cancelled by proposer during race' => [
            self::buildProposal('prop_race', status: ProposalStatus::Cancelled, reviewedBy: 'agent_proposer'),
            ProposalStatus::Cancelled,
            'Cannot reject proposal "prop_race" because its status is "cancelled" (expected "pending").',
        ];

        yield 're-read sees pending after concurrent claim-rollback' => [
            self::buildProposal('prop_race', status: ProposalStatus::Pending),
            ProposalStatus::Pending,
            'Cannot reject proposal "prop_race" because it was concurrently claimed or modified.',
        ];

        yield 're-read returns null after concurrent delete' => [
            null,
            null,
            'Cannot reject proposal "prop_race" because it was concurrently claimed or modified.',
        ];
    }

    #[DataProvider('lostRaceLatestProposalProvider')]
    public function testLostRaceThrowsInvalidProposalStateExceptionAndNeverCallsSave(
        ?Proposal $latestAfterFailedTransition,
        ?ProposalStatus $expectedCurrentStatus,
        string $expectedMessage,
    ): void {
        $initialPending = self::buildProposal('prop_race', status: ProposalStatus::Pending);
        $rejectTime = new DateTimeImmutable('2026-11-26T12:00:00.000000Z', new DateTimeZone('UTC'));
        $clock = $this->fixedClock($rejectTime);

        $spyRepo = new class ($initialPending, $latestAfterFailedTransition) implements ProposalRepositoryInterface {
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

        $rejectOp = new ProposalRejectOperation($spyRepo, $clock);

        try {
            $rejectOp->execute(
                ['id' => 'prop_race', 'review_note' => 'Concurrent rejection'],
                $this->context('human_rev', 'corr_reject_race'),
            );
            self::fail('Expected InvalidProposalStateException when atomic transition fails.');
        } catch (InvalidProposalStateException $e) {
            self::assertSame('prop_race', $e->proposalId);
            self::assertSame($expectedCurrentStatus, $e->currentStatus);
            self::assertSame($expectedMessage, $e->getMessage());
        }

        self::assertSame(0, $spyRepo->saveCalls);
        self::assertSame(2, $spyRepo->findCalls);
        self::assertCount(1, $spyRepo->transitions);

        $attempt = $spyRepo->transitions[0];
        self::assertSame(ProposalStatus::Pending, $attempt['expected']);
        self::assertSame(ProposalStatus::Rejected, $attempt['proposal']->status);
        self::assertSame('human_rev', $attempt['proposal']->reviewedBy);
        self::assertSame('Concurrent rejection', $attempt['proposal']->reviewNote);
        self::assertNull($attempt['proposal']->appliedCorrelationId);
        self::assertEquals($rejectTime, $attempt['proposal']->updatedAt);
        self::assertEquals($rejectTime, $attempt['proposal']->reviewedAt);
        self::assertEquals($initialPending->createdAt, $attempt['proposal']->createdAt);
    }

    public function testRejectUsesAtomicTransitionInsteadOfSave(): void
    {
        $realRepo = new DatabaseProposalRepository(new InMemoryConnection());
        $pending = self::buildProposal('prop_reject_atomic', status: ProposalStatus::Pending);
        $realRepo->save($pending);

        $spyRepo = new class ($realRepo) implements ProposalRepositoryInterface {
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

        $rejectTime = new DateTimeImmutable('2026-11-26T12:15:00.000000Z', new DateTimeZone('UTC'));
        $rejectOp = new ProposalRejectOperation($spyRepo, $this->fixedClock($rejectTime));

        $result = $rejectOp->execute(
            ['id' => 'prop_reject_atomic', 'review_note' => 'Declined'],
            $this->context('human_rev', 'corr_reject_ok'),
        );

        self::assertFalse($result->dryRun);
        self::assertSame(['transition:pending->rejected'], $spyRepo->events);
        self::assertIsArray($result->data['proposal']);
        self::assertSame('human_rev', $result->data['proposal']['reviewed_by']);
        self::assertSame('Declined', $result->data['proposal']['review_note']);
        self::assertNull($result->data['proposal']['applied_correlation_id']);
        self::assertSame($rejectTime->format(DateTimeImmutable::ATOM), $result->data['proposal']['reviewed_at']);
        self::assertSame($rejectTime->format(DateTimeImmutable::ATOM), $result->data['proposal']['updated_at']);

        $stored = $realRepo->findById('prop_reject_atomic');
        self::assertNotNull($stored);
        self::assertSame(ProposalStatus::Rejected, $stored->status);
        self::assertSame('human_rev', $stored->reviewedBy);
        self::assertSame('Declined', $stored->reviewNote);
        self::assertNull($stored->appliedCorrelationId);
        self::assertEquals($rejectTime, $stored->reviewedAt);
        self::assertEquals($rejectTime, $stored->updatedAt);
    }

    private static function buildProposal(
        string $id,
        ProposalStatus $status = ProposalStatus::Pending,
        ?string $reviewedBy = null,
    ): Proposal {
        $createdAt = new DateTimeImmutable('2026-11-25T10:00:00.000000Z', new DateTimeZone('UTC'));

        return new Proposal(
            id: $id,
            operation: 'dummy.apply',
            input: ['x' => 1],
            target: 'dummy:initial',
            status: $status,
            diff: ['stage' => 'initial'],
            beforeHash: 'sha256:before_1',
            afterHash: 'sha256:initial_after',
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

    private function context(string $actorId, string $correlationId): ExecutionContext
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
            dryRun: false,
            timestamp: new DateTimeImmutable('2026-11-26T12:00:00Z', new DateTimeZone('UTC')),
        );
    }
}

<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Tests\Operation;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Exception\InvalidProposalStateException;
use PhrameCms\Proposal\Exception\ProposalNotFoundException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalPage;
use PhrameCms\Proposal\Model\ProposalQuery;
use PhrameCms\Proposal\Model\ProposalStatus;
use PhrameCms\Proposal\Operation\ProposalCancelOperation;
use PhrameCms\Proposal\Storage\DatabaseProposalRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class ProposalCancelOperationTest extends TestCase
{
    /**
     * @return iterable<string, array{0: ?Proposal, 1: ?ProposalStatus, 2: string}>
     */
    public static function lostRaceLatestProposalProvider(): iterable
    {
        yield 'already approved by concurrent caller' => [
            self::buildProposal('prop_race', status: ProposalStatus::Approved, reviewedBy: 'human_reviewer'),
            ProposalStatus::Approved,
            'Cannot cancel proposal "prop_race" because its status is "approved" (expected "pending").',
        ];

        yield 'already rejected by concurrent caller' => [
            self::buildProposal('prop_race', status: ProposalStatus::Rejected, reviewedBy: 'human_reviewer'),
            ProposalStatus::Rejected,
            'Cannot cancel proposal "prop_race" because its status is "rejected" (expected "pending").',
        ];

        yield 'already cancelled by concurrent caller' => [
            self::buildProposal('prop_race', status: ProposalStatus::Cancelled, reviewedBy: 'human_reviewer'),
            ProposalStatus::Cancelled,
            'Cannot cancel proposal "prop_race" because its status is "cancelled" (expected "pending").',
        ];

        yield 're-read sees pending after concurrent claim-rollback' => [
            self::buildProposal('prop_race', status: ProposalStatus::Pending),
            ProposalStatus::Pending,
            'Cannot cancel proposal "prop_race" because it was concurrently claimed or modified.',
        ];

        yield 're-read returns null after concurrent delete' => [
            null,
            null,
            'Cannot cancel proposal "prop_race" because it was concurrently claimed or modified.',
        ];
    }

    #[DataProvider('lostRaceLatestProposalProvider')]
    public function testLostRaceThrowsInvalidProposalStateExceptionAndNeverCallsSave(
        ?Proposal $latestAfterFailedTransition,
        ?ProposalStatus $expectedCurrentStatus,
        string $expectedMessage,
    ): void {
        $initialPending = self::buildProposal('prop_race', status: ProposalStatus::Pending);
        $cancelTime = new DateTimeImmutable('2026-11-26T12:00:00.000000Z', new DateTimeZone('UTC'));
        $clock = $this->fixedClock($cancelTime);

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

        $cancelOp = new ProposalCancelOperation($spyRepo, new AllowAllPolicyEnforcer(), $clock);

        try {
            $cancelOp->execute(
                ['id' => 'prop_race', 'reason' => 'No longer needed'],
                $this->context('agent_proposer', 'corr_cancel_race'),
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
        self::assertSame(ProposalStatus::Cancelled, $attempt['proposal']->status);
        self::assertSame('agent_proposer', $attempt['proposal']->reviewedBy);
        self::assertSame('No longer needed', $attempt['proposal']->reviewNote);
        self::assertNull($attempt['proposal']->appliedCorrelationId);
        self::assertEquals($cancelTime, $attempt['proposal']->updatedAt);
        self::assertEquals($cancelTime, $attempt['proposal']->reviewedAt);
        self::assertEquals($initialPending->createdAt, $attempt['proposal']->createdAt);
    }

    public function testCancelUsesAtomicTransitionInsteadOfSave(): void
    {
        $realRepo = new DatabaseProposalRepository(new InMemoryConnection());
        $pending = self::buildProposal('prop_cancel_atomic', status: ProposalStatus::Pending);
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

        $cancelTime = new DateTimeImmutable('2026-11-26T12:15:00.000000Z', new DateTimeZone('UTC'));
        $cancelOp = new ProposalCancelOperation($spyRepo, new AllowAllPolicyEnforcer(), $this->fixedClock($cancelTime));

        $result = $cancelOp->execute(
            ['id' => 'prop_cancel_atomic', 'reason' => 'Withdrawn'],
            $this->context('agent_proposer', 'corr_cancel_ok'),
        );

        self::assertFalse($result->dryRun);
        self::assertSame(['transition:pending->cancelled'], $spyRepo->events);
        self::assertIsArray($result->data['proposal']);
        self::assertSame('agent_proposer', $result->data['proposal']['reviewed_by']);
        self::assertSame('Withdrawn', $result->data['proposal']['review_note']);
        self::assertNull($result->data['proposal']['applied_correlation_id']);
        self::assertSame($cancelTime->format(DateTimeImmutable::ATOM), $result->data['proposal']['reviewed_at']);
        self::assertSame($cancelTime->format(DateTimeImmutable::ATOM), $result->data['proposal']['updated_at']);

        $stored = $realRepo->findById('prop_cancel_atomic');
        self::assertNotNull($stored);
        self::assertSame(ProposalStatus::Cancelled, $stored->status);
        self::assertSame('agent_proposer', $stored->reviewedBy);
        self::assertSame('Withdrawn', $stored->reviewNote);
        self::assertNull($stored->appliedCorrelationId);
        self::assertEquals($cancelTime, $stored->reviewedAt);
        self::assertEquals($cancelTime, $stored->updatedAt);
    }

    public function testUnauthorizedCallerIsDeniedBeforeRepositoryLookupEvenForNonExistentId(): void
    {
        $spyRepo = new class implements ProposalRepositoryInterface {
            public int $findCalls = 0;

            public function save(Proposal $proposal): void {}

            public function transitionStatus(Proposal $proposal, ProposalStatus $expectedStatus): bool
            {
                return false;
            }

            public function findById(string $id): ?Proposal
            {
                $this->findCalls++;

                return null;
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

        $spyDenyPolicy = new class implements PolicyEnforcerInterface {
            /** @var list<array{operation: string, permissions: list<string>, context: array<string, mixed>}> */
            public array $calls = [];

            public function assertAllowed(ActorInterface $actor, string $operation, array $requiredPermissions, array $context = []): void
            {
                $this->calls[] = [
                    'operation' => $operation,
                    'permissions' => $requiredPermissions,
                    'context' => $context,
                ];

                throw AuthorizationException::denied($actor->id(), $operation, $requiredPermissions, 'Denied in test.');
            }
        };

        $clock = $this->fixedClock(new DateTimeImmutable('2026-11-26T12:20:00Z', new DateTimeZone('UTC')));
        $input = ['id' => 'prop_does_not_exist', 'reason' => 'Probe'];

        // 1. Null policy enforcer fails closed before findById().
        $nullPolicyCancel = new ProposalCancelOperation($spyRepo, null, $clock);
        try {
            $nullPolicyCancel->execute($input, $this->context('agent_proposer', 'corr_null_policy'));
            self::fail('Expected AuthorizationException when policy enforcer is null.');
        } catch (AuthorizationException $e) {
            self::assertSame('agent_proposer', $e->actorId());
            self::assertSame('proposal.cancel', $e->operation());
            self::assertSame(['proposal.create', 'proposal.review'], $e->requiredPermissions());
            self::assertStringContainsString('proposal.create', $e->getMessage());
            self::assertStringContainsString('proposal.review', $e->getMessage());
        }
        self::assertSame(0, $spyRepo->findCalls);

        // 2. Policy denying both proposal.review and proposal.create fails closed before findById().
        $deniedCancel = new ProposalCancelOperation($spyRepo, $spyDenyPolicy, $clock);
        try {
            $deniedCancel->execute($input, $this->context('unprivileged_actor', 'corr_denied_probe'));
            self::fail('Expected AuthorizationException when actor lacks both proposal.review and proposal.create.');
        } catch (AuthorizationException $e) {
            self::assertSame('unprivileged_actor', $e->actorId());
            self::assertSame('proposal.cancel', $e->operation());
            self::assertSame(['proposal.create', 'proposal.review'], $e->requiredPermissions());
            self::assertInstanceOf(AuthorizationException::class, $e->getPrevious());
            self::assertStringContainsString('proposal.create', $e->getMessage());
            self::assertStringContainsString('proposal.review', $e->getMessage());
        }

        self::assertSame(0, $spyRepo->findCalls);
        self::assertCount(2, $spyDenyPolicy->calls);
        self::assertSame(['proposal.review'], $spyDenyPolicy->calls[0]['permissions']);
        self::assertSame(['proposal.create'], $spyDenyPolicy->calls[1]['permissions']);
        $expectedAuthContext = [
            'input' => $input,
            'dryRun' => false,
            'correlationId' => 'corr_denied_probe',
            'proposal_id' => 'prop_does_not_exist',
        ];
        self::assertSame($expectedAuthContext, $spyDenyPolicy->calls[0]['context']);
        self::assertSame($expectedAuthContext, $spyDenyPolicy->calls[1]['context']);
    }

    public function testCreateOnlyPolicyAllowsOwnProposalDeniesOtherActorAndThrowsNotFoundForMissing(): void
    {
        $realRepo = new DatabaseProposalRepository(new InMemoryConnection());
        $realRepo->save(self::buildProposal('prop_owned', status: ProposalStatus::Pending));

        $createOnlyPolicy = new class implements PolicyEnforcerInterface {
            public function assertAllowed(ActorInterface $actor, string $operation, array $requiredPermissions, array $context = []): void
            {
                if ($requiredPermissions === ['proposal.create']) {
                    return;
                }

                throw AuthorizationException::denied($actor->id(), $operation, $requiredPermissions);
            }
        };

        $clock = $this->fixedClock(new DateTimeImmutable('2026-11-26T12:25:00Z', new DateTimeZone('UTC')));
        $cancelOp = new ProposalCancelOperation($realRepo, $createOnlyPolicy, $clock);

        // Missing ID returns ProposalNotFoundException for authorized proposer.
        try {
            $cancelOp->execute(['id' => 'prop_missing'], $this->context('agent_proposer', 'corr_missing'));
            self::fail('Expected ProposalNotFoundException.');
        } catch (ProposalNotFoundException $e) {
            self::assertSame('prop_missing', $e->proposalId);
        }

        // Another proposer lacking proposal.review is denied cancelling someone else's proposal.
        try {
            $cancelOp->execute(['id' => 'prop_owned'], $this->context('agent_other', 'corr_other'));
            self::fail('Expected AuthorizationException for non-owner lacking proposal.review.');
        } catch (AuthorizationException $e) {
            self::assertSame('agent_other', $e->actorId());
            self::assertSame('proposal.cancel', $e->operation());
            self::assertSame(['proposal.review'], $e->requiredPermissions());
            self::assertStringContainsString('Only the original proposer', $e->getMessage());
        }

        // Original proposer succeeds on own proposal.
        $result = $cancelOp->execute(['id' => 'prop_owned', 'reason' => 'Self-cancel'], $this->context('agent_proposer', 'corr_own'));
        self::assertFalse($result->dryRun);
        self::assertSame(ProposalStatus::Cancelled, $realRepo->findById('prop_owned')?->status);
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
                return ActorType::Agent;
            }

            public function scopes(): array
            {
                return ['proposal.create'];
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

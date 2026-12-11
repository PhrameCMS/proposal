<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Operation;

use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Exception\InvalidProposalStateException;
use PhrameCms\Proposal\Exception\ProposalNotFoundException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalStatus;
use Psr\Clock\ClockInterface;

final readonly class ProposalCancelOperation implements OperationInterface
{
    public const string NAME = 'proposal.cancel';

    private ClockInterface $clock;

    public function __construct(
        private ProposalRepositoryInterface $repository,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
    }

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: self::NAME,
            description: 'Cancel a pending change proposal by its original proposer or an authorized reviewer.',
            inputSchema: [
                'type' => 'object',
                'required' => ['id'],
                'properties' => [
                    'id' => ProposalOperationSupport::idSchema(),
                    'reason' => ['type' => 'string', 'maxLength' => ProposalOperationSupport::MAX_TEXT_LENGTH],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['proposal'],
                'properties' => [
                    'proposal' => ['type' => 'object'],
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: [],
            mutatesState: true,
            supportsDryRun: false,
            discoveryPermissionPatterns: ['proposal.create', 'proposal.review'],
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $id = ProposalOperationSupport::requireNonEmptyString($input, 'id');
        $cancelReason = ProposalOperationSupport::optionalString($input, 'reason', ProposalOperationSupport::MAX_TEXT_LENGTH);

        $isReviewer = $this->authorizeBeforeLookup($id, $input, $context);

        $proposal = $this->repository->findById($id);
        if ($proposal === null) {
            throw ProposalNotFoundException::forId($id);
        }

        if (!$isReviewer && $proposal->proposedBy !== $context->actor->id()) {
            throw AuthorizationException::denied(
                actorId: $context->actor->id(),
                operation: self::NAME,
                requiredPermissions: ['proposal.review'],
                reason: 'Only the original proposer or an actor holding "proposal.review" may cancel a proposal.',
            );
        }

        if ($proposal->status !== ProposalStatus::Pending) {
            throw InvalidProposalStateException::forStatus($proposal->id, $proposal->status, 'cancel');
        }

        $beforeArray = $proposal->toArray();
        $now = $this->clock->now();

        $cancelledProposal = new Proposal(
            id: $proposal->id,
            operation: $proposal->operation,
            input: $proposal->input,
            target: $proposal->target,
            status: ProposalStatus::Cancelled,
            diff: $proposal->diff,
            beforeHash: $proposal->beforeHash,
            afterHash: $proposal->afterHash,
            reason: $proposal->reason,
            proposedBy: $proposal->proposedBy,
            proposedByType: $proposal->proposedByType,
            onBehalfOf: $proposal->onBehalfOf,
            reviewedBy: $context->actor->id(),
            reviewNote: $cancelReason,
            appliedCorrelationId: null,
            createdAt: $proposal->createdAt,
            updatedAt: $now,
            reviewedAt: $now,
        );

        if (!$this->repository->transitionStatus($cancelledProposal, ProposalStatus::Pending)) {
            $latest = $this->repository->findById($id);
            if ($latest !== null && $latest->status !== ProposalStatus::Pending) {
                throw InvalidProposalStateException::forStatus($proposal->id, $latest->status, 'cancel');
            }

            throw new InvalidProposalStateException(
                message: sprintf('Cannot cancel proposal "%s" because it was concurrently claimed or modified.', $proposal->id),
                proposalId: $proposal->id,
                currentStatus: $latest?->status,
            );
        }

        $afterArray = $cancelledProposal->toArray();

        return new OperationResult(
            data: [
                'proposal' => $afterArray,
            ],
            dryRun: false,
            diff: [
                'before' => $beforeArray,
                'after' => $afterArray,
            ],
            target: 'proposal:' . $cancelledProposal->id,
            beforeHash: ProposalOperationSupport::hashPayload($beforeArray),
            afterHash: ProposalOperationSupport::hashPayload($afterArray),
        );
    }

    /**
     * Enforces fail-closed authorization before loading the proposal to prevent ID enumeration.
     *
     * @param array<string, mixed> $input
     *
     * @return bool True when the caller holds `proposal.review`; false when authorized only via `proposal.create`.
     *
     * @throws AuthorizationException
     */
    private function authorizeBeforeLookup(string $proposalId, array $input, ExecutionContext $context): bool
    {
        if ($this->policyEnforcer === null) {
            throw AuthorizationException::denied(
                actorId: $context->actor->id(),
                operation: self::NAME,
                requiredPermissions: ['proposal.create', 'proposal.review'],
                reason: 'Cancelling a proposal requires either "proposal.create" (for the original proposer) or "proposal.review".',
            );
        }

        $authContext = [
            'input' => $input,
            'dryRun' => $context->dryRun,
            'correlationId' => $context->correlationId,
            'proposal_id' => $proposalId,
        ];

        try {
            $this->policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: self::NAME,
                requiredPermissions: ['proposal.review'],
                context: $authContext,
            );

            return true;
        } catch (AuthorizationException) {
            // Fall through to check proposer-level authorization (`proposal.create`).
        }

        try {
            $this->policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: self::NAME,
                requiredPermissions: ['proposal.create'],
                context: $authContext,
            );

            return false;
        } catch (AuthorizationException $createException) {
            throw AuthorizationException::denied(
                actorId: $context->actor->id(),
                operation: self::NAME,
                requiredPermissions: ['proposal.create', 'proposal.review'],
                reason: 'Cancelling a proposal requires either "proposal.create" (for the original proposer) or "proposal.review".',
                previous: $createException,
            );
        }
    }
}

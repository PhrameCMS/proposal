<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Operation;

use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Exception\InvalidProposalStateException;
use PhrameCms\Proposal\Exception\ProposalNotFoundException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalStatus;
use Psr\Clock\ClockInterface;

final readonly class ProposalRejectOperation implements OperationInterface
{
    public const string NAME = 'proposal.reject';

    private ClockInterface $clock;

    public function __construct(
        private ProposalRepositoryInterface $repository,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
    }

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: self::NAME,
            description: 'Reject a pending change proposal and persist optional reviewer feedback.',
            inputSchema: [
                'type' => 'object',
                'required' => ['id'],
                'properties' => [
                    'id' => ProposalOperationSupport::idSchema(),
                    'review_note' => ['type' => 'string', 'maxLength' => ProposalOperationSupport::MAX_TEXT_LENGTH],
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
            requiredPermissions: ['proposal.review'],
            mutatesState: true,
            supportsDryRun: false,
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $id = ProposalOperationSupport::requireNonEmptyString($input, 'id');
        $reviewNote = ProposalOperationSupport::optionalString($input, 'review_note', ProposalOperationSupport::MAX_TEXT_LENGTH);

        $proposal = $this->repository->findById($id);
        if ($proposal === null) {
            throw ProposalNotFoundException::forId($id);
        }

        if ($proposal->status !== ProposalStatus::Pending) {
            throw InvalidProposalStateException::forStatus($proposal->id, $proposal->status, 'reject');
        }

        $beforeArray = $proposal->toArray();
        $now = $this->clock->now();

        $rejectedProposal = new Proposal(
            id: $proposal->id,
            operation: $proposal->operation,
            input: $proposal->input,
            target: $proposal->target,
            status: ProposalStatus::Rejected,
            diff: $proposal->diff,
            beforeHash: $proposal->beforeHash,
            afterHash: $proposal->afterHash,
            reason: $proposal->reason,
            proposedBy: $proposal->proposedBy,
            proposedByType: $proposal->proposedByType,
            onBehalfOf: $proposal->onBehalfOf,
            reviewedBy: $context->actor->id(),
            reviewNote: $reviewNote,
            appliedCorrelationId: null,
            createdAt: $proposal->createdAt,
            updatedAt: $now,
            reviewedAt: $now,
        );

        if (!$this->repository->transitionStatus($rejectedProposal, ProposalStatus::Pending)) {
            $latest = $this->repository->findById($id);
            if ($latest !== null && $latest->status !== ProposalStatus::Pending) {
                throw InvalidProposalStateException::forStatus($proposal->id, $latest->status, 'reject');
            }

            throw new InvalidProposalStateException(
                message: sprintf('Cannot reject proposal "%s" because it was concurrently claimed or modified.', $proposal->id),
                proposalId: $proposal->id,
                currentStatus: $latest?->status,
            );
        }

        $afterArray = $rejectedProposal->toArray();

        return new OperationResult(
            data: [
                'proposal' => $afterArray,
            ],
            dryRun: false,
            diff: [
                'before' => $beforeArray,
                'after' => $afterArray,
            ],
            target: 'proposal:' . $rejectedProposal->id,
            beforeHash: ProposalOperationSupport::hashPayload($beforeArray),
            afterHash: ProposalOperationSupport::hashPayload($afterArray),
        );
    }
}

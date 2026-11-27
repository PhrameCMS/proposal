<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Operation;

use Closure;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Exception\InvalidProposalStateException;
use PhrameCms\Proposal\Exception\ProposalConflictException;
use PhrameCms\Proposal\Exception\ProposalException;
use PhrameCms\Proposal\Exception\ProposalNotFoundException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalStatus;
use Psr\Clock\ClockInterface;
use Throwable;

final readonly class ProposalApproveOperation implements OperationInterface
{
    public const string NAME = 'proposal.approve';

    /** @var Closure(): OperationBus */
    private Closure $operationBusResolver;

    private ClockInterface $clock;

    /**
     * @param OperationBus|(Closure(): OperationBus) $operationBus
     */
    public function __construct(
        private ProposalRepositoryInterface $repository,
        OperationBus|Closure $operationBus,
        ?ClockInterface $clock = null,
    ) {
        $this->operationBusResolver = $operationBus instanceof Closure
            ? $operationBus
            : static fn(): OperationBus => $operationBus;
        $this->clock = $clock ?? new SystemClock();
    }

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: self::NAME,
            description: 'Verify live permissions and optimistic concurrency before approving and executing a pending proposal.',
            inputSchema: [
                'type' => 'object',
                'required' => ['id'],
                'properties' => [
                    'id' => ProposalOperationSupport::idSchema(),
                    'review_note' => ['type' => 'string', 'maxLength' => ProposalOperationSupport::MAX_TEXT_LENGTH],
                    'force' => ['type' => 'boolean'],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['proposal', 'stale', 'diff', 'execution'],
                'properties' => [
                    'proposal' => ['type' => 'object'],
                    'stale' => ['type' => 'boolean'],
                    'expected_before_hash' => ['type' => ['string', 'null']],
                    'actual_before_hash' => ['type' => ['string', 'null']],
                    'diff' => ['type' => ['object', 'null']],
                    'execution' => ['type' => ['object', 'null']],
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: ['proposal.review'],
            mutatesState: true,
            supportsDryRun: true,
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $id = ProposalOperationSupport::requireNonEmptyString($input, 'id');
        $reviewNote = ProposalOperationSupport::optionalString($input, 'review_note', ProposalOperationSupport::MAX_TEXT_LENGTH);
        $force = ProposalOperationSupport::optionalBool($input, 'force', false);

        $proposal = $this->repository->findById($id);
        if ($proposal === null) {
            throw ProposalNotFoundException::forId($id);
        }

        if ($proposal->status !== ProposalStatus::Pending) {
            throw InvalidProposalStateException::forStatus($proposal->id, $proposal->status, 'approve');
        }

        if (str_starts_with($proposal->operation, 'proposal.')) {
            throw new ProposalException('Recursive proposals targeting "proposal.*" operations cannot be approved.');
        }

        $operationBus = ($this->operationBusResolver)();

        // SECURITY INVARIANT: Always run as the approving actor ($context->actor), NEVER ProposalPreviewActor.
        $previewResult = $operationBus->execute(new OperationRequest(
            operation: $proposal->operation,
            input: $proposal->input,
            context: new ExecutionContext(
                actor: $context->actor,
                correlationId: $context->correlationId,
                dryRun: true,
                idempotencyKey: null,
                timestamp: $context->timestamp,
            ),
        ));

        $freshDiff = $previewResult->diff !== null
            ? ProposalOperationSupport::normalizeObject($previewResult->diff)
            : null;
        $stale = $previewResult->beforeHash !== $proposal->beforeHash;

        if ($context->dryRun) {
            return new OperationResult(
                data: [
                    'proposal' => $proposal->toArray(),
                    'stale' => $stale,
                    'expected_before_hash' => $proposal->beforeHash,
                    'actual_before_hash' => $previewResult->beforeHash,
                    'diff' => $freshDiff,
                    'execution' => null,
                ],
                dryRun: true,
                diff: $freshDiff,
                target: 'proposal:' . $proposal->id,
                beforeHash: $previewResult->beforeHash,
                afterHash: $previewResult->afterHash,
            );
        }

        if ($stale && !$force) {
            throw new ProposalConflictException(
                proposalId: $proposal->id,
                expectedBeforeHash: $proposal->beforeHash,
                actualBeforeHash: $previewResult->beforeHash,
                freshDiff: $freshDiff,
            );
        }

        $claimNow = $this->clock->now();
        $claimedProposal = new Proposal(
            id: $proposal->id,
            operation: $proposal->operation,
            input: $proposal->input,
            target: $proposal->target,
            status: ProposalStatus::Approved,
            diff: $proposal->diff,
            beforeHash: $proposal->beforeHash,
            afterHash: $proposal->afterHash,
            reason: $proposal->reason,
            proposedBy: $proposal->proposedBy,
            proposedByType: $proposal->proposedByType,
            onBehalfOf: $proposal->onBehalfOf,
            reviewedBy: $context->actor->id(),
            reviewNote: $reviewNote,
            appliedCorrelationId: $context->correlationId,
            createdAt: $proposal->createdAt,
            updatedAt: $claimNow,
            reviewedAt: $claimNow,
        );

        if (!$this->repository->transitionStatus($claimedProposal, ProposalStatus::Pending)) {
            $latest = $this->repository->findById($id);
            if ($latest !== null && $latest->status !== ProposalStatus::Pending) {
                throw InvalidProposalStateException::forStatus($proposal->id, $latest->status, 'approve');
            }

            throw new InvalidProposalStateException(
                message: sprintf('Cannot approve proposal "%s" because it was concurrently claimed or modified.', $proposal->id),
                proposalId: $proposal->id,
                currentStatus: $latest?->status,
            );
        }

        try {
            $executionResult = $operationBus->execute(new OperationRequest(
                operation: $proposal->operation,
                input: $proposal->input,
                context: new ExecutionContext(
                    actor: $context->actor,
                    correlationId: $context->correlationId,
                    dryRun: false,
                    idempotencyKey: null,
                    timestamp: $context->timestamp,
                ),
            ));
        } catch (Throwable $e) {
            try {
                $this->repository->transitionStatus($proposal, ProposalStatus::Approved);
            } catch (Throwable) {
                // Best-effort rollback only; preserve the original live execution failure.
            }

            throw $e;
        }

        $appliedDiff = $executionResult->diff !== null
            ? ProposalOperationSupport::normalizeObject($executionResult->diff)
            : $freshDiff;

        $approvedProposal = new Proposal(
            id: $proposal->id,
            operation: $proposal->operation,
            input: $proposal->input,
            target: $executionResult->target ?? $proposal->target,
            status: ProposalStatus::Approved,
            diff: $appliedDiff,
            beforeHash: $proposal->beforeHash,
            afterHash: $executionResult->afterHash ?? $proposal->afterHash,
            reason: $proposal->reason,
            proposedBy: $proposal->proposedBy,
            proposedByType: $proposal->proposedByType,
            onBehalfOf: $proposal->onBehalfOf,
            reviewedBy: $context->actor->id(),
            reviewNote: $reviewNote,
            appliedCorrelationId: $context->correlationId,
            createdAt: $proposal->createdAt,
            updatedAt: $this->clock->now(),
            reviewedAt: $claimNow,
        );

        $this->repository->save($approvedProposal);

        return new OperationResult(
            data: [
                'proposal' => $approvedProposal->toArray(),
                'stale' => $stale,
                'expected_before_hash' => $proposal->beforeHash,
                'actual_before_hash' => $previewResult->beforeHash,
                'diff' => $appliedDiff,
                'execution' => [
                    'data' => $executionResult->data,
                    'dry_run' => $executionResult->dryRun,
                    'diff' => $executionResult->diff,
                    'target' => $executionResult->target,
                    'before_hash' => $executionResult->beforeHash,
                    'after_hash' => $executionResult->afterHash,
                    'meta' => $executionResult->meta,
                ],
            ],
            dryRun: false,
            diff: $appliedDiff,
            target: 'proposal:' . $approvedProposal->id,
            beforeHash: $executionResult->beforeHash,
            afterHash: $executionResult->afterHash,
        );
    }
}

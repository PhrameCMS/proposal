<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Exception\ProposalNotFoundException;
use PhrameCms\Proposal\Model\Proposal;

final readonly class ProposalGetOperation implements OperationInterface
{
    public const string NAME = 'proposal.get';

    public function __construct(
        private ProposalRepositoryInterface $repository,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: self::NAME,
            description: 'Retrieve a single change proposal by ID (scoped to own proposals unless holding proposal.review).',
            inputSchema: [
                'type' => 'object',
                'required' => ['id'],
                'properties' => [
                    'id' => ProposalOperationSupport::idSchema(),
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
            requiredPermissions: ['proposal.read'],
            mutatesState: false,
            supportsDryRun: false,
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $id = ProposalOperationSupport::requireNonEmptyString($input, 'id');
        $proposal = $this->repository->findById($id);

        if ($proposal === null) {
            throw ProposalNotFoundException::forId($id);
        }

        if ($proposal->proposedBy !== $context->actor->id()) {
            $this->assertReviewerCanRead($proposal, $input, $context);
        }

        return new OperationResult(
            data: [
                'proposal' => $proposal->toArray(),
            ],
            dryRun: false,
            target: 'proposal:' . $proposal->id,
        );
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws AuthorizationException
     */
    private function assertReviewerCanRead(Proposal $proposal, array $input, ExecutionContext $context): void
    {
        if ($this->policyEnforcer === null) {
            throw AuthorizationException::denied(
                actorId: $context->actor->id(),
                operation: self::NAME,
                requiredPermissions: ['proposal.review'],
                reason: 'Only the original proposer or an actor holding "proposal.review" may read another actor\'s proposal.',
            );
        }

        $this->policyEnforcer->assertAllowed(
            actor: $context->actor,
            operation: self::NAME,
            requiredPermissions: ['proposal.review'],
            context: [
                'input' => $input,
                'dryRun' => $context->dryRun,
                'correlationId' => $context->correlationId,
                'proposal_id' => $proposal->id,
            ],
        );
    }
}

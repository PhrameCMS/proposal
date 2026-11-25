<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Exception\ProposalNotFoundException;

final readonly class ProposalGetOperation implements OperationInterface
{
    public const string NAME = 'proposal.get';

    public function __construct(
        private ProposalRepositoryInterface $repository,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: self::NAME,
            description: 'Retrieve a single change proposal by ID.',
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

        return new OperationResult(
            data: [
                'proposal' => $proposal->toArray(),
            ],
            dryRun: false,
            target: 'proposal:' . $proposal->id,
        );
    }
}

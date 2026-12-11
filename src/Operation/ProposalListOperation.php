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
use PhrameCms\Proposal\Model\ProposalQuery;
use PhrameCms\Proposal\Model\ProposalStatus;

final readonly class ProposalListOperation implements OperationInterface
{
    public const string NAME = 'proposal.list';

    public function __construct(
        private ProposalRepositoryInterface $repository,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: self::NAME,
            description: 'List change proposals with optional status, operation, and proposer filters (scoped to own proposals unless holding proposal.review).',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'status' => ['type' => 'string', 'enum' => ProposalStatus::values()],
                    'operation' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                    'proposed_by' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                    'limit' => [
                        'type' => 'integer',
                        'minimum' => ProposalQuery::MIN_LIMIT,
                        'maximum' => ProposalQuery::MAX_LIMIT,
                    ],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['items', 'total', 'limit', 'offset', 'counts'],
                'properties' => [
                    'items' => [
                        'type' => 'array',
                        'items' => ['type' => 'object'],
                    ],
                    'total' => ['type' => 'integer'],
                    'limit' => ['type' => 'integer'],
                    'offset' => ['type' => 'integer'],
                    'counts' => ['type' => 'object'],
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
        $status = null;
        if (array_key_exists('status', $input) && $input['status'] !== null) {
            if (!is_string($input['status'])) {
                throw ProposalOperationSupport::validationError('/status', 'Field "status" must be a string.', 'type');
            }

            $status = ProposalStatus::tryFrom($input['status']);
            if ($status === null) {
                throw ProposalOperationSupport::validationError(
                    '/status',
                    sprintf('Unknown proposal status "%s".', $input['status']),
                    'enum',
                );
            }
        }

        $operation = ProposalOperationSupport::optionalNonEmptyString($input, 'operation');
        $proposedBy = ProposalOperationSupport::optionalNonEmptyString($input, 'proposed_by');

        $limit = ProposalQuery::DEFAULT_LIMIT;
        if (array_key_exists('limit', $input)) {
            if (!is_int($input['limit']) || $input['limit'] < ProposalQuery::MIN_LIMIT || $input['limit'] > ProposalQuery::MAX_LIMIT) {
                throw ProposalOperationSupport::validationError(
                    '/limit',
                    sprintf('Limit must be an integer between %d and %d.', ProposalQuery::MIN_LIMIT, ProposalQuery::MAX_LIMIT),
                    'range',
                );
            }

            $limit = $input['limit'];
        }

        $offset = 0;
        if (array_key_exists('offset', $input)) {
            if (!is_int($input['offset']) || $input['offset'] < 0) {
                throw ProposalOperationSupport::validationError(
                    '/offset',
                    'Offset must be a non-negative integer.',
                    'minimum',
                );
            }

            $offset = $input['offset'];
        }

        $canViewAll = $this->canViewAllProposals($input, $context);
        if (!$canViewAll) {
            if ($proposedBy !== null && $proposedBy !== $context->actor->id()) {
                throw AuthorizationException::denied(
                    actorId: $context->actor->id(),
                    operation: self::NAME,
                    requiredPermissions: ['proposal.review'],
                    reason: 'Filtering proposals by another actor requires the "proposal.review" permission.',
                );
            }

            $proposedBy = $context->actor->id();
        }

        $query = new ProposalQuery(
            status: $status,
            operation: $operation,
            proposedBy: $proposedBy,
            limit: $limit,
            offset: $offset,
        );

        $page = $this->repository->list($query);
        $counts = $this->repository->countByStatus($canViewAll ? null : $context->actor->id());

        return new OperationResult(
            data: $page->toArray() + ['counts' => $counts],
            dryRun: false,
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function canViewAllProposals(array $input, ExecutionContext $context): bool
    {
        if ($this->policyEnforcer === null) {
            return false;
        }

        try {
            $this->policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: self::NAME,
                requiredPermissions: ['proposal.review'],
                context: [
                    'input' => $input,
                    'dryRun' => $context->dryRun,
                    'correlationId' => $context->correlationId,
                ],
            );

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }
}

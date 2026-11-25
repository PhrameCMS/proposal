<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Operation;

use Closure;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Exception\ProposalException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalStatus;
use PhrameCms\Proposal\Security\ProposalPreviewActor;
use Psr\Clock\ClockInterface;

final readonly class ProposalCreateOperation implements OperationInterface
{
    public const string NAME = 'proposal.create';

    /** @var Closure(): OperationBus */
    private Closure $operationBusResolver;

    /** @var Closure(): OperationRegistry */
    private Closure $operationRegistryResolver;

    private ClockInterface $clock;

    /**
     * @param OperationBus|(Closure(): OperationBus) $operationBus
     * @param OperationRegistry|(Closure(): OperationRegistry) $operationRegistry
     */
    public function __construct(
        private ProposalRepositoryInterface $repository,
        OperationBus|Closure $operationBus,
        OperationRegistry|Closure $operationRegistry,
        ?ClockInterface $clock = null,
    ) {
        $this->operationBusResolver = $operationBus instanceof Closure
            ? $operationBus
            : static fn(): OperationBus => $operationBus;
        $this->operationRegistryResolver = $operationRegistry instanceof Closure
            ? $operationRegistry
            : static fn(): OperationRegistry => $operationRegistry;
        $this->clock = $clock ?? new SystemClock();
    }

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: self::NAME,
            description: 'Validate and stage a mutating, dry-run-capable operation as a pending change proposal.',
            inputSchema: [
                'type' => 'object',
                'required' => ['operation', 'input'],
                'properties' => [
                    'operation' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                    'input' => ['type' => 'object'],
                    'reason' => ['type' => 'string', 'maxLength' => ProposalOperationSupport::MAX_TEXT_LENGTH],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['proposal', 'created'],
                'properties' => [
                    'proposal' => ['type' => 'object'],
                    'created' => ['type' => 'boolean'],
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: ['proposal.create'],
            mutatesState: true,
            supportsDryRun: true,
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $targetOperationName = trim(ProposalOperationSupport::requireNonEmptyString($input, 'operation'));
        $targetInput = ProposalOperationSupport::requireObject($input, 'input');
        $reason = ProposalOperationSupport::optionalString($input, 'reason', ProposalOperationSupport::MAX_TEXT_LENGTH) ?? '';

        $targetOperation = ($this->operationRegistryResolver)()->get($targetOperationName);
        $targetMetadata = $targetOperation->metadata();

        if (str_starts_with($targetMetadata->name, 'proposal.')) {
            throw new ProposalException('Recursive proposals targeting "proposal.*" operations are not allowed.');
        }

        if (!$targetMetadata->mutatesState) {
            throw new ProposalException(sprintf(
                'Operation "%s" does not mutate state and cannot be proposed.',
                $targetMetadata->name,
            ));
        }

        if (!$targetMetadata->supportsDryRun) {
            throw new ProposalException(sprintf(
                'Operation "%s" does not support dry-run simulation and cannot be proposed.',
                $targetMetadata->name,
            ));
        }

        $previewActor = self::resolvePreviewActor($context->actor);

        // SECURITY INVARIANT: ProposalPreviewActor MUST ONLY ever execute with dryRun: true.
        $previewResult = ($this->operationBusResolver)()->execute(new OperationRequest(
            operation: $targetMetadata->name,
            input: $targetInput,
            context: new ExecutionContext(
                actor: $previewActor,
                correlationId: $context->correlationId,
                dryRun: true,
                idempotencyKey: null,
                timestamp: $context->timestamp,
            ),
        ));

        $now = $this->clock->now();
        $proposalId = $context->dryRun
            ? 'prop_preview'
            : 'prop_' . bin2hex(random_bytes(16));
        $normalizedDiff = $previewResult->diff !== null
            ? ProposalOperationSupport::normalizeObject($previewResult->diff)
            : null;

        $proposal = new Proposal(
            id: $proposalId,
            operation: $targetMetadata->name,
            input: $targetInput,
            target: $previewResult->target,
            status: ProposalStatus::Pending,
            diff: $normalizedDiff,
            beforeHash: $previewResult->beforeHash,
            afterHash: $previewResult->afterHash,
            reason: $reason,
            proposedBy: $context->actor->id(),
            proposedByType: $context->actor->type(),
            onBehalfOf: $context->actor->onBehalfOf(),
            reviewedBy: null,
            reviewNote: null,
            appliedCorrelationId: null,
            createdAt: $now,
            updatedAt: $now,
            reviewedAt: null,
        );

        if (!$context->dryRun) {
            $this->repository->save($proposal);
        }

        return new OperationResult(
            data: [
                'proposal' => $proposal->toArray(),
                'created' => !$context->dryRun,
            ],
            dryRun: $context->dryRun,
            diff: $proposal->diff,
            target: 'proposal:' . $proposal->id,
            beforeHash: $proposal->beforeHash,
            afterHash: $proposal->afterHash,
        );
    }

    private static function resolvePreviewActor(ActorInterface $actor): ActorInterface
    {
        if ($actor->type() === ActorType::System) {
            return $actor;
        }

        if (!ProposalPreviewActor::hasProposeScopes($actor)) {
            return $actor;
        }

        return new ProposalPreviewActor($actor);
    }
}

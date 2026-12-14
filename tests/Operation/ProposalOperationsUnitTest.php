<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Tests\Operation;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Proposal\Exception\ProposalException;
use PhrameCms\Proposal\Exception\ProposalNotFoundException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalQuery;
use PhrameCms\Proposal\Model\ProposalStatus;
use PhrameCms\Proposal\Operation\ProposalApproveOperation;
use PhrameCms\Proposal\Operation\ProposalCancelOperation;
use PhrameCms\Proposal\Operation\ProposalCreateOperation;
use PhrameCms\Proposal\Operation\ProposalGetOperation;
use PhrameCms\Proposal\Operation\ProposalListOperation;
use PhrameCms\Proposal\Operation\ProposalOperationSupport;
use PhrameCms\Proposal\Operation\ProposalRejectOperation;
use PhrameCms\Proposal\Security\ProposalPreviewActor;
use PhrameCms\Proposal\Storage\DatabaseProposalRepository;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use stdClass;

final class ProposalOperationsUnitTest extends TestCase
{
    private DatabaseProposalRepository $repository;

    private ClockInterface $clock;

    protected function setUp(): void
    {
        $this->repository = new DatabaseProposalRepository(new InMemoryConnection());
        $this->clock = new readonly class (new DateTimeImmutable('2026-11-25T10:00:00Z', new DateTimeZone('UTC'))) implements ClockInterface {
            public function __construct(private DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };
    }

    public function testAllOperationMetadataSchemasPermissionsAndFlags(): void
    {
        $registry = new OperationRegistry();
        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
            clock: $this->clock,
        );

        $idSchema = ['type' => 'string', 'minLength' => 1, 'maxLength' => 64];
        self::assertSame($idSchema, ProposalOperationSupport::idSchema());

        $createMeta = (new ProposalCreateOperation($this->repository, $bus, $registry, $this->clock))->metadata();
        self::assertSame('proposal.create', $createMeta->name);
        self::assertSame(['proposal.create'], $createMeta->requiredPermissions);
        self::assertTrue($createMeta->mutatesState);
        self::assertTrue($createMeta->supportsDryRun);
        self::assertSame([
            'type' => 'object',
            'required' => ['operation', 'input'],
            'properties' => [
                'operation' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'input' => ['type' => 'object'],
                'reason' => ['type' => 'string', 'maxLength' => 1000],
            ],
            'additionalProperties' => false,
        ], $createMeta->inputSchema);
        self::assertSame([
            'type' => 'object',
            'required' => ['proposal', 'created'],
            'properties' => [
                'proposal' => ['type' => 'object'],
                'created' => ['type' => 'boolean'],
            ],
            'additionalProperties' => false,
        ], $createMeta->outputSchema);

        $listMeta = (new ProposalListOperation($this->repository))->metadata();
        self::assertSame('proposal.list', $listMeta->name);
        self::assertSame(['proposal.read'], $listMeta->requiredPermissions);
        self::assertFalse($listMeta->mutatesState);
        self::assertFalse($listMeta->supportsDryRun);
        self::assertSame([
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
        ], $listMeta->inputSchema);
        self::assertSame([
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
        ], $listMeta->outputSchema);

        $getMeta = (new ProposalGetOperation($this->repository))->metadata();
        self::assertSame('proposal.get', $getMeta->name);
        self::assertSame(['proposal.read'], $getMeta->requiredPermissions);
        self::assertFalse($getMeta->mutatesState);
        self::assertFalse($getMeta->supportsDryRun);
        self::assertSame([
            'type' => 'object',
            'required' => ['id'],
            'properties' => [
                'id' => $idSchema,
            ],
            'additionalProperties' => false,
        ], $getMeta->inputSchema);
        self::assertSame([
            'type' => 'object',
            'required' => ['proposal'],
            'properties' => [
                'proposal' => ['type' => 'object'],
            ],
            'additionalProperties' => false,
        ], $getMeta->outputSchema);

        $approveMeta = (new ProposalApproveOperation($this->repository, $bus, $this->clock))->metadata();
        self::assertSame('proposal.approve', $approveMeta->name);
        self::assertSame(['proposal.review'], $approveMeta->requiredPermissions);
        self::assertTrue($approveMeta->mutatesState);
        self::assertTrue($approveMeta->supportsDryRun);
        self::assertSame([
            'type' => 'object',
            'required' => ['id'],
            'properties' => [
                'id' => $idSchema,
                'review_note' => ['type' => 'string', 'maxLength' => 1000],
                'force' => ['type' => 'boolean'],
            ],
            'additionalProperties' => false,
        ], $approveMeta->inputSchema);
        self::assertSame([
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
        ], $approveMeta->outputSchema);

        $rejectMeta = (new ProposalRejectOperation($this->repository, $this->clock))->metadata();
        self::assertSame('proposal.reject', $rejectMeta->name);
        self::assertSame(['proposal.review'], $rejectMeta->requiredPermissions);
        self::assertTrue($rejectMeta->mutatesState);
        self::assertFalse($rejectMeta->supportsDryRun);
        self::assertSame([
            'type' => 'object',
            'required' => ['id'],
            'properties' => [
                'id' => $idSchema,
                'review_note' => ['type' => 'string', 'maxLength' => 1000],
            ],
            'additionalProperties' => false,
        ], $rejectMeta->inputSchema);
        self::assertSame([
            'type' => 'object',
            'required' => ['proposal'],
            'properties' => [
                'proposal' => ['type' => 'object'],
            ],
            'additionalProperties' => false,
        ], $rejectMeta->outputSchema);

        $cancelMeta = (new ProposalCancelOperation($this->repository, null, $this->clock))->metadata();
        self::assertSame('proposal.cancel', $cancelMeta->name);
        self::assertSame([], $cancelMeta->requiredPermissions);
        self::assertSame(['proposal.create', 'proposal.review'], $cancelMeta->discoveryPermissionPatterns);
        self::assertTrue($cancelMeta->mutatesState);
        self::assertFalse($cancelMeta->supportsDryRun);
        self::assertSame([
            'type' => 'object',
            'required' => ['id'],
            'properties' => [
                'id' => $idSchema,
                'reason' => ['type' => 'string', 'maxLength' => 1000],
            ],
            'additionalProperties' => false,
        ], $cancelMeta->inputSchema);
        self::assertSame([
            'type' => 'object',
            'required' => ['proposal'],
            'properties' => [
                'proposal' => ['type' => 'object'],
            ],
            'additionalProperties' => false,
        ], $cancelMeta->outputSchema);

        foreach ([$createMeta, $listMeta, $getMeta, $approveMeta, $rejectMeta, $cancelMeta] as $meta) {
            $outputProperties = $meta->outputSchema['properties'] ?? [];
            self::assertIsArray($outputProperties);
            foreach (array_keys($outputProperties) as $propertyKey) {
                self::assertIsString($propertyKey);
                self::assertMatchesRegularExpression('/\A[a-z][a-z0-9_]*\z/', $propertyKey);
            }

            $outputRequired = $meta->outputSchema['required'] ?? [];
            self::assertIsArray($outputRequired);
            foreach ($outputRequired as $requiredKey) {
                self::assertIsString($requiredKey);
                self::assertMatchesRegularExpression('/\A[a-z][a-z0-9_]*\z/', $requiredKey);
            }
        }
    }

    public function testCreateAcceptsStdClassInputTrimmedOperationUtf8MaxReasonAndDoesNotWrapSystemActor(): void
    {
        $dummyTarget = new class implements OperationInterface {
            public ?ActorInterface $observedActor = null;

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'dummy.update',
                    description: 'Dummy mutating op.',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    mutatesState: true,
                    supportsDryRun: true,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                $this->observedActor = $context->actor;

                return new OperationResult(
                    data: ['ok' => true],
                    dryRun: $context->dryRun,
                    diff: ['value' => $input['key'] ?? null],
                    target: 'dummy:1',
                    beforeHash: 'sha256:before',
                    afterHash: 'sha256:after',
                );
            }
        };

        $registry = new OperationRegistry([$dummyTarget]);
        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
            clock: $this->clock,
        );

        $createOp = new ProposalCreateOperation($this->repository, $bus, $registry, $this->clock);

        $obj = new stdClass();
        $obj->key = 'val';
        $exact1000Utf8Chars = str_repeat('é', 1000);

        $result = $createOp->execute(
            [
                'operation' => '  dummy.update  ',
                'input' => $obj,
                'reason' => $exact1000Utf8Chars,
            ],
            $this->context('sys_1', ActorType::System, ['propose.dummy.update']),
        );

        self::assertNotNull($dummyTarget->observedActor);
        self::assertNotInstanceOf(ProposalPreviewActor::class, $dummyTarget->observedActor);
        self::assertTrue($result->data['created']);
        self::assertIsArray($result->data['proposal']);
        self::assertIsString($result->data['proposal']['id']);
        self::assertMatchesRegularExpression('/^prop_[0-9a-f]{32}$/', $result->data['proposal']['id']);
        self::assertSame('proposal:' . $result->data['proposal']['id'], $result->target);
        self::assertSame('2026-11-25T10:00:00+00:00', $result->data['proposal']['created_at']);
        self::assertSame('2026-11-25T10:00:00+00:00', $result->data['proposal']['updated_at']);
        self::assertSame(['key' => 'val'], $result->data['proposal']['input']);
        self::assertSame($exact1000Utf8Chars, $result->data['proposal']['reason']);
        self::assertSame('dummy:1', $result->data['proposal']['target']);
        self::assertSame('sha256:before', $result->data['proposal']['before_hash']);
        self::assertSame('sha256:after', $result->data['proposal']['after_hash']);
    }

    public function testCreateValidationRejectsMalformedDirectInputs(): void
    {
        $registry = new OperationRegistry();
        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );
        $createOp = new ProposalCreateOperation($this->repository, $bus, $registry, $this->clock);
        $ctx = $this->context('agent_1');

        try {
            $createOp->execute(['operation' => '   ', 'input' => []], $ctx);
            self::fail('Expected ValidationException for blank operation.');
        } catch (ValidationException $e) {
            self::assertSame('/operation', $e->errors()[0]->path);
        }

        try {
            $createOp->execute(['operation' => 'config.set', 'input' => ['list', 'not', 'object']], $ctx);
            self::fail('Expected ValidationException for list input.');
        } catch (ValidationException $e) {
            self::assertSame('/input', $e->errors()[0]->path);
        }

        try {
            $createOp->execute(['operation' => 'config.set', 'input' => [], 'reason' => 123], $ctx);
            self::fail('Expected ValidationException for non-string reason.');
        } catch (ValidationException $e) {
            self::assertSame('/reason', $e->errors()[0]->path);
        }

        try {
            $createOp->execute(['operation' => 'config.set', 'input' => [], 'reason' => str_repeat('x', 1001)], $ctx);
            self::fail('Expected ValidationException for too-long reason.');
        } catch (ValidationException $e) {
            self::assertSame('/reason', $e->errors()[0]->path);
        }
    }

    public function testListValidationRejectsMalformedDirectInputs(): void
    {
        $listOp = new ProposalListOperation($this->repository);
        $ctx = $this->context('agent_1');

        $invalidPayloads = [
            ['/status', ['status' => 42]],
            ['/status', ['status' => 'unknown_status']],
            ['/operation', ['operation' => '   ']],
            ['/proposed_by', ['proposed_by' => 99]],
            ['/limit', ['limit' => 0]],
            ['/limit', ['limit' => 201]],
            ['/limit', ['limit' => '10']],
            ['/offset', ['offset' => -1]],
            ['/offset', ['offset' => '0']],
        ];

        foreach ($invalidPayloads as [$expectedPath, $payload]) {
            try {
                $listOp->execute($payload, $ctx);
                self::fail(sprintf('Expected ValidationException at %s.', $expectedPath));
            } catch (ValidationException $e) {
                self::assertSame($expectedPath, $e->errors()[0]->path);
            }
        }

        // Valid boundary values: default offset (0), min limit (1), max limit (200)
        $minResult = $listOp->execute(['limit' => ProposalQuery::MIN_LIMIT], $ctx);
        self::assertFalse($minResult->dryRun);
        self::assertSame(1, $minResult->data['limit']);
        self::assertSame(0, $minResult->data['offset']);

        $maxResult = $listOp->execute(['limit' => ProposalQuery::MAX_LIMIT, 'offset' => 0], $ctx);
        self::assertSame(200, $maxResult->data['limit']);
        self::assertSame(0, $maxResult->data['offset']);
    }

    public function testApproveRejectAndCancelUseInjectedClockAndPopulateAuditFields(): void
    {
        $dummyTarget = new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'dummy.apply',
                    description: 'Dummy apply op.',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    mutatesState: true,
                    supportsDryRun: true,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(
                    data: ['applied' => !$context->dryRun],
                    dryRun: $context->dryRun,
                    diff: $context->dryRun ? ['stage' => 'preview'] : ['stage' => 'live'],
                    target: $context->dryRun ? 'dummy:preview' : 'dummy:live',
                    beforeHash: 'sha256:same',
                    afterHash: $context->dryRun ? 'sha256:preview_after' : 'sha256:live_after',
                    meta: ['source' => 'dummy'],
                );
            }
        };

        $registry = new OperationRegistry([$dummyTarget]);
        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
            clock: $this->clock,
        );

        $createdAt = new DateTimeImmutable('2026-11-24T08:00:00Z', new DateTimeZone('UTC'));
        $makePending = static fn(string $id): Proposal => new Proposal(
            id: $id,
            operation: 'dummy.apply',
            input: ['x' => 1],
            target: 'dummy:initial',
            status: ProposalStatus::Pending,
            diff: ['stage' => 'initial'],
            beforeHash: 'sha256:same',
            afterHash: 'sha256:initial_after',
            reason: 'orig',
            proposedBy: 'agent_owner',
            proposedByType: ActorType::Agent,
            onBehalfOf: null,
            reviewedBy: null,
            reviewNote: null,
            appliedCorrelationId: null,
            createdAt: $createdAt,
            updatedAt: $createdAt,
            reviewedAt: null,
        );

        $this->repository->save($makePending('prop_a1'));
        $this->repository->save($makePending('prop_r1'));
        $this->repository->save($makePending('prop_c1'));

        $approveOp = new ProposalApproveOperation($this->repository, $bus, $this->clock);
        $reviewerCtx = $this->context('human_rev', ActorType::Human);

        $dryApprove = $approveOp->execute(['id' => 'prop_a1'], new ExecutionContext(
            actor: $reviewerCtx->actor,
            correlationId: 'corr_dry',
            dryRun: true,
            timestamp: $this->clock->now(),
        ));
        self::assertSame('proposal:prop_a1', $dryApprove->target);
        self::assertIsArray($dryApprove->data['proposal']);
        self::assertSame('prop_a1', $dryApprove->data['proposal']['id']);

        $liveApprove = $approveOp->execute(['id' => 'prop_a1', 'review_note' => 'ok'], $reviewerCtx);
        self::assertSame('proposal:prop_a1', $liveApprove->target);
        self::assertSame('sha256:same', $liveApprove->data['expected_before_hash']);
        self::assertSame('sha256:same', $liveApprove->data['actual_before_hash']);
        self::assertSame(['stage' => 'live'], $liveApprove->data['diff']);
        self::assertIsArray($liveApprove->data['proposal']);
        self::assertSame('2026-11-25T10:00:00+00:00', $liveApprove->data['proposal']['reviewed_at']);
        self::assertSame('dummy:live', $liveApprove->data['proposal']['target']);
        self::assertSame('sha256:live_after', $liveApprove->data['proposal']['after_hash']);
        self::assertSame([
            'data' => ['applied' => true],
            'dry_run' => false,
            'diff' => ['stage' => 'live'],
            'target' => 'dummy:live',
            'before_hash' => 'sha256:same',
            'after_hash' => 'sha256:live_after',
            'meta' => ['source' => 'dummy'],
        ], $liveApprove->data['execution']);

        $rejectOp = new ProposalRejectOperation($this->repository, $this->clock);
        $rejected = $rejectOp->execute(['id' => 'prop_r1', 'review_note' => 'no'], $reviewerCtx);
        self::assertFalse($rejected->dryRun);
        self::assertSame('proposal:prop_r1', $rejected->target);
        self::assertIsArray($rejected->diff);
        self::assertArrayHasKey('before', $rejected->diff);
        self::assertArrayHasKey('after', $rejected->diff);
        self::assertIsString($rejected->beforeHash);
        self::assertIsString($rejected->afterHash);
        self::assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $rejected->beforeHash);
        self::assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $rejected->afterHash);
        self::assertNotSame($rejected->beforeHash, $rejected->afterHash);
        self::assertIsArray($rejected->data['proposal']);
        self::assertSame('2026-11-25T10:00:00+00:00', $rejected->data['proposal']['reviewed_at']);

        $spyPolicy = new class implements PolicyEnforcerInterface {
            /** @var array<string, mixed>|null */
            public ?array $captured = null;

            public function assertAllowed(ActorInterface $actor, string $operation, array $requiredPermissions, array $context = []): void
            {
                $this->captured = $context;
            }
        };

        $cancelOp = new ProposalCancelOperation($this->repository, $spyPolicy, $this->clock);
        $cancelInput = ['id' => 'prop_c1', 'reason' => 'cleanup'];
        $cancelled = $cancelOp->execute($cancelInput, $reviewerCtx);
        self::assertFalse($cancelled->dryRun);
        self::assertSame('proposal:prop_c1', $cancelled->target);
        self::assertIsArray($cancelled->diff);
        self::assertArrayHasKey('before', $cancelled->diff);
        self::assertArrayHasKey('after', $cancelled->diff);
        self::assertIsArray($cancelled->data['proposal']);
        self::assertSame('2026-11-25T10:00:00+00:00', $cancelled->data['proposal']['reviewed_at']);
        self::assertSame(ProposalStatus::Cancelled, $this->repository->findById('prop_c1')?->status);
        self::assertSame([
            'input' => $cancelInput,
            'dryRun' => false,
            'correlationId' => 'corr_unit_1',
            'proposal_id' => 'prop_c1',
        ], $spyPolicy->captured);
    }

    public function testApproveRejectsRecursiveProposalRecordAndInvalidForceType(): void
    {
        $registry = new OperationRegistry();
        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );
        $approveOp = new ProposalApproveOperation($this->repository, $bus, $this->clock);
        $ctx = $this->context('human_1', ActorType::Human);

        try {
            $approveOp->execute(['id' => 'prop_missing', 'force' => 'yes'], $ctx);
            self::fail('Expected ValidationException for non-bool force.');
        } catch (ValidationException $e) {
            self::assertSame('/force', $e->errors()[0]->path);
        }

        try {
            $approveOp->execute(['id' => 'prop_missing'], $ctx);
            self::fail('Expected ProposalNotFoundException.');
        } catch (ProposalNotFoundException $e) {
            self::assertSame('prop_missing', $e->proposalId);
        }

        $now = $this->clock->now();
        $this->repository->save(new Proposal(
            id: 'prop_tampered',
            operation: 'proposal.approve',
            input: ['id' => 'prop_other'],
            target: null,
            status: ProposalStatus::Pending,
            diff: null,
            beforeHash: null,
            afterHash: null,
            reason: 'tampered',
            proposedBy: 'agent_1',
            proposedByType: ActorType::Agent,
            onBehalfOf: null,
            reviewedBy: null,
            reviewNote: null,
            appliedCorrelationId: null,
            createdAt: $now,
            updatedAt: $now,
            reviewedAt: null,
        ));

        $this->expectException(ProposalException::class);
        $approveOp->execute(['id' => 'prop_tampered'], $ctx);
    }

    public function testCancelFailsClosedWithoutPolicyEnforcerBeforeLookupAndThrowsNotFoundWhenAuthorized(): void
    {
        $cancelWithoutPolicy = new ProposalCancelOperation($this->repository, null, $this->clock);
        $cancelWithPolicy = new ProposalCancelOperation($this->repository, new AllowAllPolicyEnforcer(), $this->clock);
        $now = $this->clock->now();

        $this->repository->save(new Proposal(
            id: 'prop_cancel_1',
            operation: 'config.set',
            input: ['name' => 'admin.settings', 'data' => ['a' => 1]],
            target: 'admin.settings',
            status: ProposalStatus::Pending,
            diff: null,
            beforeHash: null,
            afterHash: null,
            reason: 'original',
            proposedBy: 'agent_owner',
            proposedByType: ActorType::Agent,
            onBehalfOf: null,
            reviewedBy: null,
            reviewNote: null,
            appliedCorrelationId: null,
            createdAt: $now,
            updatedAt: $now,
            reviewedAt: null,
        ));

        try {
            $cancelWithoutPolicy->execute(['id' => 'prop_missing'], $this->context('agent_owner'));
            self::fail('Expected AuthorizationException before lookup when policyEnforcer is null.');
        } catch (AuthorizationException $e) {
            self::assertSame('agent_owner', $e->actorId());
            self::assertSame('proposal.cancel', $e->operation());
            self::assertSame(['proposal.create', 'proposal.review'], $e->requiredPermissions());
        }

        try {
            $cancelWithoutPolicy->execute(['id' => 'prop_cancel_1'], $this->context('agent_other'));
            self::fail('Expected AuthorizationException when policyEnforcer is null.');
        } catch (AuthorizationException $e) {
            self::assertSame('agent_other', $e->actorId());
            self::assertSame('proposal.cancel', $e->operation());
            self::assertSame(['proposal.create', 'proposal.review'], $e->requiredPermissions());
        }

        try {
            $cancelWithPolicy->execute(['id' => 'prop_missing'], $this->context('agent_owner'));
            self::fail('Expected ProposalNotFoundException when authorized caller queries missing ID.');
        } catch (ProposalNotFoundException $e) {
            self::assertSame('prop_missing', $e->proposalId);
        }
    }

    public function testGetAndRejectThrowNotFoundForMissingProposal(): void
    {
        $getOp = new ProposalGetOperation($this->repository);
        $rejectOp = new ProposalRejectOperation($this->repository, $this->clock);
        $ctx = $this->context('human_1', ActorType::Human);

        try {
            $getOp->execute(['id' => 'prop_404'], $ctx);
            self::fail('Expected ProposalNotFoundException from proposal.get.');
        } catch (ProposalNotFoundException $e) {
            self::assertSame('prop_404', $e->proposalId);
        }

        $this->expectException(ProposalNotFoundException::class);
        $rejectOp->execute(['id' => 'prop_404', 'review_note' => 'nope'], $ctx);
    }

    public function testGetAndListFailClosedWithoutPolicyEnforcerAndPassContextToPolicyEnforcer(): void
    {
        $now = $this->clock->now();
        $makeProposal = static fn(string $id, string $proposedBy, ProposalStatus $status): Proposal => new Proposal(
            id: $id,
            operation: 'config.set',
            input: ['name' => 'admin.settings', 'data' => ['owner' => $proposedBy]],
            target: 'admin.settings',
            status: $status,
            diff: ['after' => ['owner' => $proposedBy]],
            beforeHash: 'sha256:before',
            afterHash: 'sha256:after',
            reason: 'Visibility test',
            proposedBy: $proposedBy,
            proposedByType: ActorType::Agent,
            onBehalfOf: null,
            reviewedBy: null,
            reviewNote: null,
            appliedCorrelationId: null,
            createdAt: $now,
            updatedAt: $now,
            reviewedAt: null,
        );

        $this->repository->save($makeProposal('prop_a1', 'agent_a', ProposalStatus::Pending));
        $this->repository->save($makeProposal('prop_b1', 'agent_b', ProposalStatus::Approved));

        $ctxA = $this->context('agent_a', ActorType::Agent, ['proposal.read']);
        $ctxReviewer = $this->context('human_rev', ActorType::Human, ['proposal.read', 'proposal.review']);

        // Without policyEnforcer, proposal.get allows own proposal and fails closed on another actor's proposal.
        $getWithoutPolicy = new ProposalGetOperation($this->repository);
        $ownGet = $getWithoutPolicy->execute(['id' => 'prop_a1'], $ctxA);
        self::assertIsArray($ownGet->data['proposal']);
        self::assertSame('prop_a1', $ownGet->data['proposal']['id']);

        try {
            $getWithoutPolicy->execute(['id' => 'prop_b1'], $ctxA);
            self::fail('Expected AuthorizationException when reading another actor proposal without policyEnforcer.');
        } catch (AuthorizationException $e) {
            self::assertSame('agent_a', $e->actorId());
            self::assertSame('proposal.get', $e->operation());
            self::assertSame(['proposal.review'], $e->requiredPermissions());
            self::assertStringContainsString('proposal.review', $e->getMessage());
        }

        // Without policyEnforcer, proposal.list scopes items + counts to caller and denies cross-actor proposed_by filter.
        $listWithoutPolicy = new ProposalListOperation($this->repository);
        $ownList = $listWithoutPolicy->execute([], $ctxA);
        self::assertSame(1, $ownList->data['total']);
        self::assertIsArray($ownList->data['items']);
        self::assertCount(1, $ownList->data['items']);
        self::assertIsArray($ownList->data['items'][0]);
        self::assertSame('prop_a1', $ownList->data['items'][0]['id']);
        self::assertSame(
            ['pending' => 1, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0],
            $ownList->data['counts'],
        );

        $ownFilteredList = $listWithoutPolicy->execute(['proposed_by' => 'agent_a'], $ctxA);
        self::assertSame(1, $ownFilteredList->data['total']);

        try {
            $listWithoutPolicy->execute(['proposed_by' => 'agent_b'], $ctxA);
            self::fail('Expected AuthorizationException when filtering by another actor without proposal.review.');
        } catch (AuthorizationException $e) {
            self::assertSame('agent_a', $e->actorId());
            self::assertSame('proposal.list', $e->operation());
            self::assertSame(['proposal.review'], $e->requiredPermissions());
            self::assertStringContainsString('proposal.review', $e->getMessage());
        }

        // With spy policyEnforcer granting proposal.review, exact auth context is passed and full queue is visible.
        $spyPolicy = new class implements PolicyEnforcerInterface {
            /** @var list<array{operation: string, permissions: list<string>, context: array<string, mixed>}> */
            public array $calls = [];

            public function assertAllowed(ActorInterface $actor, string $operation, array $requiredPermissions, array $context = []): void
            {
                $this->calls[] = [
                    'operation' => $operation,
                    'permissions' => $requiredPermissions,
                    'context' => $context,
                ];
            }
        };

        $getWithPolicy = new ProposalGetOperation($this->repository, $spyPolicy);
        $revGetInput = ['id' => 'prop_b1'];
        $revGet = $getWithPolicy->execute($revGetInput, $ctxReviewer);
        self::assertIsArray($revGet->data['proposal']);
        self::assertSame('prop_b1', $revGet->data['proposal']['id']);

        $listWithPolicy = new ProposalListOperation($this->repository, $spyPolicy);
        $revListInput = ['proposed_by' => 'agent_b'];
        $revList = $listWithPolicy->execute($revListInput, $ctxReviewer);
        self::assertSame(1, $revList->data['total']);
        self::assertIsArray($revList->data['items']);
        self::assertIsArray($revList->data['items'][0]);
        self::assertSame('prop_b1', $revList->data['items'][0]['id']);
        self::assertSame(
            ['pending' => 1, 'approved' => 1, 'rejected' => 0, 'cancelled' => 0],
            $revList->data['counts'],
        );

        self::assertCount(2, $spyPolicy->calls);
        self::assertSame([
            'operation' => 'proposal.get',
            'permissions' => ['proposal.review'],
            'context' => [
                'input' => $revGetInput,
                'dryRun' => false,
                'correlationId' => 'corr_unit_1',
                'proposal_id' => 'prop_b1',
            ],
        ], $spyPolicy->calls[0]);
        self::assertSame([
            'operation' => 'proposal.list',
            'permissions' => ['proposal.review'],
            'context' => [
                'input' => $revListInput,
                'dryRun' => false,
                'correlationId' => 'corr_unit_1',
            ],
        ], $spyPolicy->calls[1]);
    }

    /**
     * @param list<string> $scopes
     */
    private function context(string $actorId, ActorType $type = ActorType::Agent, array $scopes = []): ExecutionContext
    {
        $actor = new readonly class ($actorId, $type, $scopes) implements ActorInterface {
            /**
             * @param list<string> $scopes
             */
            public function __construct(
                private string $id,
                private ActorType $type,
                private array $scopes,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function type(): ActorType
            {
                return $this->type;
            }

            public function scopes(): array
            {
                return $this->scopes;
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
            correlationId: 'corr_unit_1',
            dryRun: false,
            timestamp: $this->clock->now(),
        );
    }
}

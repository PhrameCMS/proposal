<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Tests;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Container\ContainerBuilder;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\OperationVisibilityEnforcerInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Exception\InvalidProposalStateException;
use PhrameCms\Proposal\Exception\ProposalConflictException;
use PhrameCms\Proposal\Exception\ProposalException;
use PhrameCms\Proposal\Model\ProposalStatus;
use PhrameCms\Proposal\ProposalModule;
use PhrameCms\Proposal\Storage\DatabaseProposalRepository;
use PhrameCms\Proposal\Storage\ProposalSchemaInstaller;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class ProposalModuleIntegrationTest extends TestCase
{
    private Kernel $kernel;

    private OperationBus $bus;

    private ConfigManager $configManager;

    private ProposalRepositoryInterface $proposalRepository;

    private RoleRepositoryInterface $roleRepository;

    private AuthenticatedActor $proposeOnlyAgent;

    private AuthenticatedActor $otherAgent;

    private AuthenticatedActor $adminReviewer;

    private AuthenticatedActor $reviewOnlyHuman;

    protected function setUp(): void
    {
        $nonDryRunModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.non_dry_run';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'test.op.no_dry_run',
                    static fn(): OperationInterface => new class implements OperationInterface {
                        public function metadata(): OperationMetadata
                        {
                            return new OperationMetadata(
                                name: 'test.mutate_no_dry_run',
                                description: 'Mutating operation without dry-run support.',
                                inputSchema: ['type' => 'object'],
                                outputSchema: ['type' => 'object'],
                                requiredPermissions: ['test.mutate'],
                                mutatesState: true,
                                supportsDryRun: false,
                            );
                        }

                        public function execute(array $input, ExecutionContext $context): OperationResult
                        {
                            return new OperationResult(data: ['done' => true]);
                        }
                    },
                    [OperationRegistry::OPERATION_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $this->kernel = new Kernel([
            new DatabaseModule('memory'),
            new UserModule(),
            new ConfigModule(),
            new ProposalModule(),
            $nonDryRunModule,
        ]);
        $this->kernel->boot();

        $container = $this->kernel->container();
        $bus = $container->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $this->bus = $bus;

        $configManager = $container->get(ConfigManager::class);
        self::assertInstanceOf(ConfigManager::class, $configManager);
        $this->configManager = $configManager;

        $proposalRepository = $container->get(ProposalRepositoryInterface::class);
        self::assertInstanceOf(ProposalRepositoryInterface::class, $proposalRepository);
        $this->proposalRepository = $proposalRepository;

        $roleRepository = $container->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepository);
        $this->roleRepository = $roleRepository;

        $this->roleRepository->save(new Role(
            id: 'role_config_reviewer',
            name: 'config_reviewer',
            label: 'Config Reviewer',
            permissions: ['proposal.read', 'proposal.review', 'proposal.create', 'config.admin.settings.write', 'config.read'],
        ));
        $this->roleRepository->save(new Role(
            id: 'role_review_only',
            name: 'review_only',
            label: 'Review Only',
            permissions: ['proposal.read', 'proposal.review'],
        ));

        $this->configManager->set('admin.settings', ['theme' => 'light', 'items_per_page' => 25], 'usr_setup');
        $this->configManager->set('system.site', ['name' => 'Secret Site', 'maintenance_key' => 'top-secret-999'], 'usr_setup');

        $this->proposeOnlyAgent = new AuthenticatedActor(
            id: 'agent_proposer',
            type: ActorType::Agent,
            scopes: ['proposal.create', 'proposal.read', 'propose.config.admin.settings.write'],
            onBehalfOf: 'usr_owner',
        );

        $this->otherAgent = new AuthenticatedActor(
            id: 'agent_other',
            type: ActorType::Agent,
            scopes: ['proposal.create', 'proposal.read'],
        );

        $this->adminReviewer = new AuthenticatedActor(
            id: 'usr_reviewer',
            type: ActorType::Human,
            roleIds: ['role_config_reviewer'],
        );

        $this->reviewOnlyHuman = new AuthenticatedActor(
            id: 'usr_low_priv',
            type: ActorType::Human,
            roleIds: ['role_review_only'],
        );
    }

    public function testProposalModuleWiresSchemaRepositoryAndAllSixOperations(): void
    {
        $module = new ProposalModule();

        self::assertSame('phrame.proposal', $module->name());
        self::assertSame([DatabaseModule::NAME], $module->dependencies());

        $container = $this->kernel->container();
        $installer = $container->get(ProposalSchemaInstaller::class);
        self::assertInstanceOf(ProposalSchemaInstaller::class, $installer);
        self::assertTrue($installer->isInstalled());

        $repository = $container->get(ProposalRepositoryInterface::class);
        self::assertInstanceOf(DatabaseProposalRepository::class, $repository);

        $registry = $container->get(OperationRegistry::class);
        self::assertInstanceOf(OperationRegistry::class, $registry);

        foreach (['proposal.create', 'proposal.list', 'proposal.get', 'proposal.approve', 'proposal.reject', 'proposal.cancel'] as $name) {
            self::assertTrue($registry->has($name), sprintf('Operation "%s" should be registered.', $name));
        }

        $runner = $container->get(SchemaInstallRunner::class);
        self::assertInstanceOf(SchemaInstallRunner::class, $runner);
        $status = $runner->status();
        self::assertArrayHasKey(ProposalModule::NAME, $status);
        self::assertSame(
            [
                'name' => ProposalModule::NAME,
                'installed' => true,
                'tables' => [ProposalSchemaInstaller::TABLE_PROPOSALS],
            ],
            $status[ProposalModule::NAME],
        );

        $report = $runner->installAll();
        self::assertContains(ProposalModule::NAME, $report->installers);
        self::assertContains(ProposalSchemaInstaller::TABLE_PROPOSALS, $report->tables);
        self::assertSame([ProposalSchemaInstaller::TABLE_PROPOSALS], $report->tablesByInstaller[ProposalModule::NAME] ?? null);
    }

    public function testProposalSchemaInstallerIsAutoDiscoveredAndIdempotentlyInstalledBySchemaInstallRunner(): void
    {
        $builder = new ContainerBuilder();
        (new DatabaseModule('memory'))->register($builder);
        (new ProposalModule())->register($builder);
        $container = $builder->build();

        $taggedInstallers = $container->tagged(SchemaInstallerInterface::SERVICE_TAG);
        $proposalInstallers = array_values(array_filter(
            $taggedInstallers,
            static fn(mixed $installer): bool => $installer instanceof ProposalSchemaInstaller,
        ));
        self::assertCount(1, $proposalInstallers);
        $proposalInstaller = $proposalInstallers[0];

        $runner = $container->get(SchemaInstallRunner::class);
        self::assertInstanceOf(SchemaInstallRunner::class, $runner);

        $beforeStatus = $runner->status();
        self::assertArrayHasKey(ProposalModule::NAME, $beforeStatus);
        self::assertSame(
            [
                'name' => ProposalModule::NAME,
                'installed' => false,
                'tables' => [ProposalSchemaInstaller::TABLE_PROPOSALS],
            ],
            $beforeStatus[ProposalModule::NAME],
        );

        $firstReport = $runner->installAll();
        self::assertContains(ProposalModule::NAME, $firstReport->installers);
        self::assertContains(ProposalSchemaInstaller::TABLE_PROPOSALS, $firstReport->tables);
        self::assertSame(
            [ProposalSchemaInstaller::TABLE_PROPOSALS],
            $firstReport->tablesByInstaller[ProposalModule::NAME] ?? null,
        );

        $afterStatus = $runner->status();
        self::assertArrayHasKey(ProposalModule::NAME, $afterStatus);
        self::assertSame(
            [
                'name' => ProposalModule::NAME,
                'installed' => true,
                'tables' => [ProposalSchemaInstaller::TABLE_PROPOSALS],
            ],
            $afterStatus[ProposalModule::NAME],
        );

        // Re-running installAll() must be idempotent.
        $secondReport = $runner->installAll();
        self::assertSame($firstReport->toArray(), $secondReport->toArray());
        self::assertTrue($proposalInstaller->isInstalled());
    }

    public function testProposeOnlyAgentCanProposeAllowedConfigButIsDeniedDirectLiveWriteAndUnauthorizedTargets(): void
    {
        // 1. Direct live config.set is denied
        try {
            $this->execute('config.set', [
                'name' => 'admin.settings',
                'data' => ['theme' => 'dark', 'items_per_page' => 50],
            ], $this->proposeOnlyAgent);
            self::fail('Propose-only agent must be denied direct live config.set.');
        } catch (AuthorizationException) {
            self::assertSame(['items_per_page' => 25, 'theme' => 'light'], $this->configManager->get('admin.settings'));
        }

        // 2. Proposing config.set for unauthorized system.site is denied with ZERO before diff leak
        try {
            $this->execute('proposal.create', [
                'operation' => 'config.set',
                'input' => [
                    'name' => 'system.site',
                    'data' => ['name' => 'Hacked'],
                ],
                'reason' => 'Unauthorized config change',
            ], $this->proposeOnlyAgent);
            self::fail('Propose-only agent must be denied proposing system.site.');
        } catch (AuthorizationException $e) {
            self::assertStringNotContainsString('top-secret-999', $e->getMessage());
            self::assertStringNotContainsString('Secret Site', $e->getMessage());
            self::assertSame(0, $this->proposalRepository->countByStatus()[ProposalStatus::Pending->value]);
        }

        // 3. Proposing unauthorized role.create is denied
        try {
            $this->execute('proposal.create', [
                'operation' => 'role.create',
                'input' => [
                    'name' => 'escalated',
                    'label' => 'Escalated Role',
                    'permissions' => ['*'],
                ],
            ], $this->proposeOnlyAgent);
            self::fail('Propose-only agent must be denied proposing role.create.');
        } catch (AuthorizationException $e) {
            self::assertSame('role.create', $e->operation());
        }
        self::assertSame(0, $this->proposalRepository->countByStatus()[ProposalStatus::Pending->value]);

        // 4. Dry-run proposal.create returns preview without persisting
        $preview = $this->execute('proposal.create', [
            'operation' => 'config.set',
            'input' => [
                'name' => 'admin.settings',
                'data' => ['theme' => 'dark', 'items_per_page' => 50],
            ],
            'reason' => 'Switch admin theme to dark',
        ], $this->proposeOnlyAgent, dryRun: true);

        self::assertTrue($preview->dryRun);
        self::assertFalse($preview->data['created']);
        $previewProposal = self::extractArray($preview->data, 'proposal');
        self::assertSame('prop_preview', $previewProposal['id']);
        self::assertSame('pending', $previewProposal['status']);
        self::assertNotNull($previewProposal['before_hash']);
        self::assertNotNull($previewProposal['after_hash']);
        self::assertIsArray($previewProposal['diff']);
        self::assertSame(0, $this->proposalRepository->countByStatus()[ProposalStatus::Pending->value]);

        // 5. Live proposal.create persists pending proposal with canonical diff and hashes without mutating live config
        $created = $this->execute('proposal.create', [
            'operation' => 'config.set',
            'input' => [
                'name' => 'admin.settings',
                'data' => ['theme' => 'dark', 'items_per_page' => 50],
            ],
            'reason' => 'Switch admin theme to dark',
        ], $this->proposeOnlyAgent);

        self::assertFalse($created->dryRun);
        self::assertTrue($created->data['created']);

        $proposal = self::extractArray($created->data, 'proposal');
        self::assertIsString($proposal['id']);
        self::assertStringStartsWith('prop_', $proposal['id']);
        self::assertSame('config.set', $proposal['operation']);
        self::assertSame('admin.settings', $proposal['target']);
        self::assertSame('pending', $proposal['status']);
        self::assertSame('Switch admin theme to dark', $proposal['reason']);
        self::assertSame('agent_proposer', $proposal['proposed_by']);
        self::assertSame('agent', $proposal['proposed_by_type']);
        self::assertSame('usr_owner', $proposal['on_behalf_of']);
        self::assertNotNull($proposal['before_hash']);
        self::assertNotNull($proposal['after_hash']);
        self::assertNotSame($proposal['before_hash'], $proposal['after_hash']);
        $proposalDiff = self::extractArray($proposal, 'diff');
        self::assertCount(1, self::extractArray($proposalDiff, 'updated'));

        // Live config is still untouched
        self::assertSame(['items_per_page' => 25, 'theme' => 'light'], $this->configManager->get('admin.settings'));

        // Agent can read it back via proposal.get and proposal.list
        $fetched = $this->execute('proposal.get', ['id' => $proposal['id']], $this->proposeOnlyAgent);
        self::assertFalse($fetched->dryRun);
        self::assertSame('proposal:' . $proposal['id'], $fetched->target);
        self::assertSame($proposal['id'], self::extractArray($fetched->data, 'proposal')['id']);

        $listed = $this->execute('proposal.list', [
            'status' => 'pending',
            'operation' => 'config.set',
            'proposed_by' => 'agent_proposer',
            'limit' => 10,
            'offset' => 0,
        ], $this->proposeOnlyAgent);
        self::assertSame(1, $listed->data['total']);
        self::assertSame(10, $listed->data['limit']);
        self::assertSame(0, $listed->data['offset']);
        self::assertCount(1, self::extractArray($listed->data, 'items'));
        $counts = self::extractArray($listed->data, 'counts');
        self::assertSame(1, $counts['pending']);
        self::assertSame(0, $counts['approved']);
    }

    public function testCreateGuardrailsRejectUnknownRecursiveReadOnlyNonDryRunAndInvalidTargetInputs(): void
    {
        $superAgent = new AuthenticatedActor(
            id: 'agent_super',
            type: ActorType::Agent,
            scopes: ['proposal.create', 'propose.*'],
        );

        // Unknown operation
        try {
            $this->execute('proposal.create', [
                'operation' => 'does.not.exist',
                'input' => [],
            ], $superAgent);
            self::fail('Expected OperationNotFoundException.');
        } catch (OperationNotFoundException $e) {
            self::assertSame('does.not.exist', $e->operation());
        }

        // Recursive proposal.* operations
        foreach (['proposal.create', 'proposal.approve', 'proposal.reject', 'proposal.cancel'] as $recursiveOp) {
            try {
                $this->execute('proposal.create', [
                    'operation' => $recursiveOp,
                    'input' => ['id' => 'prop_1'],
                ], $superAgent);
                self::fail(sprintf('Expected ProposalException for recursive %s.', $recursiveOp));
            } catch (ProposalException $e) {
                self::assertStringContainsString('Recursive', $e->getMessage());
            }
        }

        // Read-only / non-mutating operation
        try {
            $this->execute('proposal.create', [
                'operation' => 'config.get',
                'input' => ['name' => 'admin.settings'],
            ], $superAgent);
            self::fail('Expected ProposalException for non-mutating operation.');
        } catch (ProposalException $e) {
            self::assertStringContainsString('does not mutate state', $e->getMessage());
        }

        // Mutating operation without dry-run support
        try {
            $this->execute('proposal.create', [
                'operation' => 'test.mutate_no_dry_run',
                'input' => [],
            ], $superAgent);
            self::fail('Expected ProposalException for non-dry-run operation.');
        } catch (ProposalException $e) {
            self::assertStringContainsString('does not support dry-run', $e->getMessage());
        }

        // Invalid target input schema
        $this->expectException(ValidationException::class);
        $this->execute('proposal.create', [
            'operation' => 'config.set',
            'input' => ['name' => 'admin.settings'], // missing required 'data'
        ], $this->proposeOnlyAgent);
    }

    public function testApproveEnforcesPermissionsDetectsBeforeHashDriftSupportsForceAndAppliesLive(): void
    {
        $created = $this->execute('proposal.create', [
            'operation' => 'config.set',
            'input' => [
                'name' => 'admin.settings',
                'data' => ['theme' => 'dark', 'items_per_page' => 50],
            ],
            'reason' => 'Dark mode',
        ], $this->proposeOnlyAgent);
        $proposalId = self::extractArray($created->data, 'proposal')['id'];
        self::assertIsString($proposalId);

        // 1. Agent denied self-approving (lacks proposal.review)
        try {
            $this->execute('proposal.approve', ['id' => $proposalId], $this->proposeOnlyAgent);
            self::fail('Agent must not be able to self-approve.');
        } catch (AuthorizationException $e) {
            self::assertSame('proposal.approve', $e->operation());
        }

        // 2. Reviewer holding proposal.review ONLY (lacking live config.admin.settings.write) is denied
        try {
            $this->execute('proposal.approve', ['id' => $proposalId], $this->reviewOnlyHuman);
            self::fail('Reviewer lacking live target permissions must be denied.');
        } catch (AuthorizationException $e) {
            self::assertSame('config.set', $e->operation());
        }

        // 3. Authorized reviewer dryRun: true preview reports stale: false without mutating
        $dryApprove = $this->execute('proposal.approve', ['id' => $proposalId], $this->adminReviewer, dryRun: true);
        self::assertTrue($dryApprove->dryRun);
        self::assertFalse($dryApprove->data['stale']);
        self::assertNull($dryApprove->data['execution']);
        self::assertIsArray($dryApprove->data['diff']);
        self::assertSame(ProposalStatus::Pending, $this->proposalRepository->findById($proposalId)?->status);
        self::assertSame(['items_per_page' => 25, 'theme' => 'light'], $this->configManager->get('admin.settings'));

        // 4. Induce beforeHash drift by mutating live config out-of-band
        $this->configManager->set('admin.settings', ['theme' => 'high-contrast', 'items_per_page' => 10], 'usr_other_admin');

        // 5. Dry-run approve now reports stale: true with fresh diff
        $stalePreview = $this->execute('proposal.approve', ['id' => $proposalId], $this->adminReviewer, dryRun: true);
        self::assertTrue($stalePreview->data['stale']);
        self::assertNotSame($stalePreview->data['expected_before_hash'], $stalePreview->data['actual_before_hash']);
        self::assertIsArray($stalePreview->data['diff']);

        // 6. Live approve without force throws ProposalConflictException carrying expected/actual hashes and freshDiff
        try {
            $this->execute('proposal.approve', [
                'id' => $proposalId,
                'review_note' => 'Trying without force',
            ], $this->adminReviewer);
            self::fail('Expected ProposalConflictException on stale beforeHash.');
        } catch (ProposalConflictException $e) {
            self::assertSame($proposalId, $e->proposalId);
            self::assertNotSame($e->expectedBeforeHash, $e->actualBeforeHash);
            self::assertIsArray($e->freshDiff);
            self::assertSame(['items_per_page' => 10, 'theme' => 'high-contrast'], $this->configManager->get('admin.settings'));
            self::assertSame(ProposalStatus::Pending, $this->proposalRepository->findById($proposalId)?->status);
        }

        // 7. Live approve with force: true overrides drift, mutates config, updates proposal, records appliedCorrelationId
        $approved = $this->execute(
            'proposal.approve',
            [
                'id' => $proposalId,
                'review_note' => 'Approved with force after verifying diff',
                'force' => true,
            ],
            $this->adminReviewer,
            correlationId: 'corr_approve_force_1',
        );

        self::assertFalse($approved->dryRun);
        self::assertTrue($approved->data['stale']);
        $approvedProposal = self::extractArray($approved->data, 'proposal');
        $execution = self::extractArray($approved->data, 'execution');
        $executionData = self::extractArray($execution, 'data');
        self::assertSame('approved', $approvedProposal['status']);
        self::assertSame('usr_reviewer', $approvedProposal['reviewed_by']);
        self::assertSame('Approved with force after verifying diff', $approvedProposal['review_note']);
        self::assertSame('corr_approve_force_1', $approvedProposal['applied_correlation_id']);
        self::assertNotNull($approvedProposal['reviewed_at']);
        self::assertTrue($executionData['changed']);
        self::assertSame('admin.settings', $execution['target']);

        // Live config is now updated
        self::assertSame(['items_per_page' => 50, 'theme' => 'dark'], $this->configManager->get('admin.settings'));

        // Persisted proposal reflects approved state
        $stored = $this->proposalRepository->findById($proposalId);
        self::assertNotNull($stored);
        self::assertSame(ProposalStatus::Approved, $stored->status);
        self::assertSame('corr_approve_force_1', $stored->appliedCorrelationId);

        // 8. Re-approving or rejecting an already-approved proposal throws InvalidProposalStateException
        try {
            $this->execute('proposal.approve', ['id' => $proposalId], $this->adminReviewer);
            self::fail('Expected InvalidProposalStateException on re-approve.');
        } catch (InvalidProposalStateException $e) {
            self::assertSame($proposalId, $e->proposalId);
            self::assertSame(ProposalStatus::Approved, $e->currentStatus);
        }

        try {
            $this->execute('proposal.reject', ['id' => $proposalId, 'review_note' => 'Too late'], $this->adminReviewer);
            self::fail('Expected InvalidProposalStateException on reject after approve.');
        } catch (InvalidProposalStateException $e) {
            self::assertSame(ProposalStatus::Approved, $e->currentStatus);
        }
    }

    public function testCleanApproveWithoutDriftAndHumanWithProposeScope(): void
    {
        $humanProposer = new AuthenticatedActor(
            id: 'usr_proposer',
            type: ActorType::Human,
            scopes: ['proposal.create', 'proposal.read', 'propose.config.admin.settings.write'],
        );

        // Human holding propose.* scope is denied direct live write
        try {
            $this->execute('config.set', [
                'name' => 'admin.settings',
                'data' => ['theme' => 'sepia', 'items_per_page' => 30],
            ], $humanProposer);
            self::fail('Human with only propose.* scope must be denied direct live write.');
        } catch (AuthorizationException) {
            // expected
        }

        // Human can submit proposal via ProposalPreviewActor
        $created = $this->execute('proposal.create', [
            'operation' => 'config.set',
            'input' => [
                'name' => 'admin.settings',
                'data' => ['theme' => 'sepia', 'items_per_page' => 30],
            ],
            'reason' => 'Warm palette',
        ], $humanProposer);
        $createdProposal = self::extractArray($created->data, 'proposal');
        $proposalId = $createdProposal['id'];
        self::assertIsString($proposalId);
        self::assertSame('human', $createdProposal['proposed_by_type']);

        // Clean approve (no drift, force omitted)
        $approved = $this->execute(
            'proposal.approve',
            ['id' => $proposalId, 'review_note' => 'LGTM'],
            $this->adminReviewer,
            correlationId: 'corr_clean_approve',
        );

        $approvedProposal = self::extractArray($approved->data, 'proposal');
        self::assertFalse($approved->data['stale']);
        self::assertSame('approved', $approvedProposal['status']);
        self::assertSame('corr_clean_approve', $approvedProposal['applied_correlation_id']);
        self::assertSame(['items_per_page' => 30, 'theme' => 'sepia'], $this->configManager->get('admin.settings'));
    }

    public function testRejectPersistsReviewNoteAndBlocksSubsequentTransitions(): void
    {
        $created = $this->execute('proposal.create', [
            'operation' => 'config.set',
            'input' => [
                'name' => 'admin.settings',
                'data' => ['theme' => 'neon', 'items_per_page' => 99],
            ],
            'reason' => 'Neon theme experiment',
        ], $this->proposeOnlyAgent);
        $proposalId = self::extractArray($created->data, 'proposal')['id'];
        self::assertIsString($proposalId);

        $rejected = $this->execute('proposal.reject', [
            'id' => $proposalId,
            'review_note' => 'Contrast fails WCAG AA; please use standard dark theme.',
        ], $this->adminReviewer);

        $rejectedProposal = self::extractArray($rejected->data, 'proposal');
        self::assertSame('rejected', $rejectedProposal['status']);
        self::assertSame('usr_reviewer', $rejectedProposal['reviewed_by']);
        self::assertSame('Contrast fails WCAG AA; please use standard dark theme.', $rejectedProposal['review_note']);
        self::assertNotNull($rejectedProposal['reviewed_at']);

        // Agent can read rejection feedback via proposal.get
        $fetched = $this->execute('proposal.get', ['id' => $proposalId], $this->proposeOnlyAgent);
        $fetchedProposal = self::extractArray($fetched->data, 'proposal');
        self::assertSame('rejected', $fetchedProposal['status']);
        self::assertSame('Contrast fails WCAG AA; please use standard dark theme.', $fetchedProposal['review_note']);

        // Attempting to approve, reject, or cancel a rejected proposal throws InvalidProposalStateException
        foreach (['proposal.approve', 'proposal.reject', 'proposal.cancel'] as $op) {
            try {
                $this->execute($op, ['id' => $proposalId], $this->adminReviewer);
                self::fail(sprintf('Expected InvalidProposalStateException for %s on rejected proposal.', $op));
            } catch (InvalidProposalStateException $e) {
                self::assertSame(ProposalStatus::Rejected, $e->currentStatus);
            }
        }
    }

    public function testCancelEnforcesProposerOrReviewerOwnership(): void
    {
        $first = $this->execute('proposal.create', [
            'operation' => 'config.set',
            'input' => [
                'name' => 'admin.settings',
                'data' => ['theme' => 'blue', 'items_per_page' => 20],
            ],
            'reason' => 'Blue theme',
        ], $this->proposeOnlyAgent);
        $firstId = self::extractArray($first->data, 'proposal')['id'];
        self::assertIsString($firstId);

        // Different non-reviewer agent is denied cancelling
        try {
            $this->execute('proposal.cancel', ['id' => $firstId, 'reason' => 'Hijack cancel'], $this->otherAgent);
            self::fail('Different non-reviewer agent must be denied cancelling another actor proposal.');
        } catch (AuthorizationException) {
            self::assertSame(ProposalStatus::Pending, $this->proposalRepository->findById($firstId)?->status);
        }

        // Original proposer cancels successfully
        $cancelled = $this->execute('proposal.cancel', [
            'id' => $firstId,
            'reason' => 'Superseded by dark theme',
        ], $this->proposeOnlyAgent);
        $cancelledProposal = self::extractArray($cancelled->data, 'proposal');
        self::assertFalse($cancelled->dryRun);
        self::assertSame('proposal:' . $firstId, $cancelled->target);
        self::assertSame('cancelled', $cancelledProposal['status']);
        self::assertSame('agent_proposer', $cancelledProposal['reviewed_by']);
        self::assertSame('Superseded by dark theme', $cancelledProposal['review_note']);
        self::assertSame('Blue theme', $cancelledProposal['reason']);
        self::assertSame(ProposalStatus::Cancelled, $this->proposalRepository->findById($firstId)?->status);

        // Reviewer holding proposal.review + proposal.create can cancel another actor's proposal
        $second = $this->execute('proposal.create', [
            'operation' => 'config.set',
            'input' => [
                'name' => 'admin.settings',
                'data' => ['theme' => 'green', 'items_per_page' => 15],
            ],
            'reason' => 'Green theme',
        ], $this->proposeOnlyAgent);
        $secondId = self::extractArray($second->data, 'proposal')['id'];
        self::assertIsString($secondId);

        $reviewerCancelled = $this->execute('proposal.cancel', [
            'id' => $secondId,
            'reason' => 'Cleanup stale queue item',
        ], $this->adminReviewer);
        $reviewerCancelledProposal = self::extractArray($reviewerCancelled->data, 'proposal');
        self::assertSame('cancelled', $reviewerCancelledProposal['status']);
        self::assertSame('usr_reviewer', $reviewerCancelledProposal['reviewed_by']);

        // Review-only human (proposal.read + proposal.review, NO proposal.create) can cancel another actor's pending proposal
        $third = $this->execute('proposal.create', [
            'operation' => 'config.set',
            'input' => [
                'name' => 'admin.settings',
                'data' => ['theme' => 'amber', 'items_per_page' => 12],
            ],
            'reason' => 'Amber theme',
        ], $this->proposeOnlyAgent);
        $thirdId = self::extractArray($third->data, 'proposal')['id'];
        self::assertIsString($thirdId);

        $reviewOnlyCancelled = $this->execute('proposal.cancel', [
            'id' => $thirdId,
            'reason' => 'Cancelled by review-only human',
        ], $this->reviewOnlyHuman);
        $reviewOnlyCancelledProposal = self::extractArray($reviewOnlyCancelled->data, 'proposal');
        self::assertSame('cancelled', $reviewOnlyCancelledProposal['status']);
        self::assertSame('usr_low_priv', $reviewOnlyCancelledProposal['reviewed_by']);
        self::assertSame('Cancelled by review-only human', $reviewOnlyCancelledProposal['review_note']);
        self::assertSame(ProposalStatus::Cancelled, $this->proposalRepository->findById($thirdId)?->status);

        // Review-only human still cannot cancel an already-cancelled (non-Pending) proposal
        try {
            $this->execute('proposal.cancel', ['id' => $thirdId], $this->reviewOnlyHuman);
            self::fail('Expected InvalidProposalStateException when cancelling non-pending proposal.');
        } catch (InvalidProposalStateException $e) {
            self::assertSame(ProposalStatus::Cancelled, $e->currentStatus);
        }
    }

    public function testCancelDeniesUnauthorizedActorsBeforeLookupAndRestrictsDiscovery(): void
    {
        $created = $this->execute('proposal.create', [
            'operation' => 'config.set',
            'input' => [
                'name' => 'admin.settings',
                'data' => ['theme' => 'violet', 'items_per_page' => 18],
            ],
            'reason' => 'Violet theme',
        ], $this->proposeOnlyAgent);
        $existingId = self::extractArray($created->data, 'proposal')['id'];
        self::assertIsString($existingId);

        $anonymousActor = AuthenticatedActor::anonymous();
        $readOnlyAgent = new AuthenticatedActor(
            id: 'agent_read_only',
            type: ActorType::Agent,
            scopes: ['proposal.read'],
        );

        foreach ([$anonymousActor, $readOnlyAgent] as $unauthorizedActor) {
            // Non-existent proposal ID must return AuthorizationException (403), NOT ProposalNotFoundException (404)
            try {
                $this->execute('proposal.cancel', ['id' => 'prop_nonexistent_999'], $unauthorizedActor);
                self::fail(sprintf('Unauthorized actor "%s" must receive AuthorizationException for non-existent ID.', $unauthorizedActor->id()));
            } catch (AuthorizationException $e) {
                self::assertSame('proposal.cancel', $e->operation());
                self::assertSame(['proposal.create', 'proposal.review'], $e->requiredPermissions());
            }

            // Existing proposal ID must also return AuthorizationException without mutating state
            try {
                $this->execute('proposal.cancel', ['id' => $existingId], $unauthorizedActor);
                self::fail(sprintf('Unauthorized actor "%s" must receive AuthorizationException for existing ID.', $unauthorizedActor->id()));
            } catch (AuthorizationException $e) {
                self::assertSame('proposal.cancel', $e->operation());
                self::assertSame(ProposalStatus::Pending, $this->proposalRepository->findById($existingId)?->status);
            }
        }

        // Verify canDiscover() hides proposal.cancel from unprivileged/anonymous actors while exposing it to proposers and reviewers
        $container = $this->kernel->container();
        $visibilityEnforcer = $container->get(PolicyEnforcerInterface::class);
        self::assertInstanceOf(OperationVisibilityEnforcerInterface::class, $visibilityEnforcer);

        $registry = $container->get(OperationRegistry::class);
        self::assertInstanceOf(OperationRegistry::class, $registry);
        $cancelMeta = $registry->get('proposal.cancel')->metadata();

        self::assertFalse($visibilityEnforcer->canDiscover($anonymousActor, $cancelMeta));
        self::assertFalse($visibilityEnforcer->canDiscover($readOnlyAgent, $cancelMeta));
        self::assertTrue($visibilityEnforcer->canDiscover($this->proposeOnlyAgent, $cancelMeta));
        self::assertTrue($visibilityEnforcer->canDiscover($this->reviewOnlyHuman, $cancelMeta));
        self::assertTrue($visibilityEnforcer->canDiscover($this->adminReviewer, $cancelMeta));
    }

    public function testReadVisibilityScopesProposeOnlyAgentsToOwnProposalsWhileReviewersSeeFullQueue(): void
    {
        $siteProposer = new AuthenticatedActor(
            id: 'agent_site_admin',
            type: ActorType::Agent,
            scopes: ['proposal.create', 'proposal.read', 'propose.config.system.site.write'],
        );

        // Agent 1 proposes a change to admin.settings
        $ownCreated = $this->execute('proposal.create', [
            'operation' => 'config.set',
            'input' => [
                'name' => 'admin.settings',
                'data' => ['theme' => 'slate', 'items_per_page' => 40],
            ],
            'reason' => 'Slate theme update',
        ], $this->proposeOnlyAgent);
        $ownProposalId = self::extractArray($ownCreated->data, 'proposal')['id'];
        self::assertIsString($ownProposalId);

        // Agent 2 proposes a sensitive change to system.site
        $sensitiveCreated = $this->execute('proposal.create', [
            'operation' => 'config.set',
            'input' => [
                'name' => 'system.site',
                'data' => ['name' => 'Secret Site', 'maintenance_key' => 'rotated-secret-key-42'],
            ],
            'reason' => 'Rotate maintenance key',
        ], $siteProposer);
        $sensitiveProposalId = self::extractArray($sensitiveCreated->data, 'proposal')['id'];
        self::assertIsString($sensitiveProposalId);

        // 1. Narrow proposeOnlyAgent (proposal.read, NO proposal.review) can read its own proposal
        $ownFetched = $this->execute('proposal.get', ['id' => $ownProposalId], $this->proposeOnlyAgent);
        self::assertSame($ownProposalId, self::extractArray($ownFetched->data, 'proposal')['id']);

        // 2. proposeOnlyAgent CANNOT read another actor's proposal (no input/diff leak)
        try {
            $this->execute('proposal.get', ['id' => $sensitiveProposalId], $this->proposeOnlyAgent);
            self::fail('Propose-only agent without proposal.review must be denied reading another actor proposal.');
        } catch (AuthorizationException $e) {
            self::assertSame('proposal.get', $e->operation());
            self::assertSame(['proposal.review'], $e->requiredPermissions());
            self::assertStringNotContainsString('top-secret-999', $e->getMessage());
            self::assertStringNotContainsString('rotated-secret-key-42', $e->getMessage());
            self::assertStringNotContainsString('Secret Site', $e->getMessage());
        }

        // 3. proposeOnlyAgent listing without filters sees ONLY its own proposal and own status counts
        $ownListed = $this->execute('proposal.list', [], $this->proposeOnlyAgent);
        self::assertSame(1, $ownListed->data['total']);
        $ownItems = self::extractArray($ownListed->data, 'items');
        self::assertCount(1, $ownItems);
        self::assertIsArray($ownItems[0]);
        self::assertSame($ownProposalId, $ownItems[0]['id']);
        self::assertSame(
            ['pending' => 1, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0],
            self::extractArray($ownListed->data, 'counts'),
        );

        // 4. proposeOnlyAgent explicitly filtering proposed_by to another actor is denied
        try {
            $this->execute('proposal.list', ['proposed_by' => 'agent_site_admin'], $this->proposeOnlyAgent);
            self::fail('Propose-only agent must be denied filtering proposals by another actor.');
        } catch (AuthorizationException $e) {
            self::assertSame('proposal.list', $e->operation());
            self::assertSame(['proposal.review'], $e->requiredPermissions());
        }

        // 5. Third agent with proposal.read and zero own proposals sees empty list and zero counts
        $otherListed = $this->execute('proposal.list', [], $this->otherAgent);
        self::assertSame(0, $otherListed->data['total']);
        self::assertSame([], self::extractArray($otherListed->data, 'items'));
        self::assertSame(
            ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0],
            self::extractArray($otherListed->data, 'counts'),
        );

        // 6. Reviewers holding proposal.review retain full queue visibility via both proposal.get and proposal.list
        foreach ([$this->reviewOnlyHuman, $this->adminReviewer] as $reviewer) {
            $fetchedSensitive = $this->execute('proposal.get', ['id' => $sensitiveProposalId], $reviewer);
            $sensitiveData = self::extractArray($fetchedSensitive->data, 'proposal');
            self::assertSame($sensitiveProposalId, $sensitiveData['id']);
            self::assertSame('system.site', $sensitiveData['target']);
            self::assertIsArray($sensitiveData['diff']);

            $allListed = $this->execute('proposal.list', [], $reviewer);
            self::assertSame(2, $allListed->data['total']);
            $allItems = self::extractArray($allListed->data, 'items');
            self::assertCount(2, $allItems);
            self::assertSame(
                ['pending' => 2, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0],
                self::extractArray($allListed->data, 'counts'),
            );

            $filteredByProposer = $this->execute('proposal.list', ['proposed_by' => 'agent_site_admin'], $reviewer);
            self::assertSame(1, $filteredByProposer->data['total']);
            $filteredItems = self::extractArray($filteredByProposer->data, 'items');
            self::assertCount(1, $filteredItems);
            self::assertIsArray($filteredItems[0]);
            self::assertSame($sensitiveProposalId, $filteredItems[0]['id']);
            self::assertSame(
                ['pending' => 2, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0],
                self::extractArray($filteredByProposer->data, 'counts'),
            );
        }
    }

    /**
     * @param array<array-key, mixed> $source
     *
     * @return array<array-key, mixed>
     */
    private static function extractArray(array $source, string $key): array
    {
        self::assertArrayHasKey($key, $source);
        self::assertIsArray($source[$key]);

        return $source[$key];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function execute(
        string $operation,
        array $input,
        AuthenticatedActor $actor,
        bool $dryRun = false,
        string $correlationId = 'corr_test_1',
    ): OperationResult {
        return $this->bus->execute(new OperationRequest(
            operation: $operation,
            input: $input,
            context: new ExecutionContext(
                actor: $actor,
                correlationId: $correlationId,
                dryRun: $dryRun,
            ),
        ));
    }
}

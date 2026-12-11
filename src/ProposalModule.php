<?php

declare(strict_types=1);

namespace PhrameCms\Proposal;

use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Exception\ProposalException;
use PhrameCms\Proposal\Operation\ProposalApproveOperation;
use PhrameCms\Proposal\Operation\ProposalCancelOperation;
use PhrameCms\Proposal\Operation\ProposalCreateOperation;
use PhrameCms\Proposal\Operation\ProposalGetOperation;
use PhrameCms\Proposal\Operation\ProposalListOperation;
use PhrameCms\Proposal\Operation\ProposalRejectOperation;
use PhrameCms\Proposal\Storage\DatabaseProposalRepository;
use PhrameCms\Proposal\Storage\ProposalSchemaInstaller;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

final readonly class ProposalModule implements ModuleInterface
{
    public const string NAME = 'phrame.proposal';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [DatabaseModule::NAME];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->singleton(
            ProposalSchemaInstaller::class,
            static fn(ContainerInterface $container): ProposalSchemaInstaller => new ProposalSchemaInstaller(
                self::resolveTypedService($container, ConnectionInterface::class),
            ),
            [SchemaInstallerInterface::SERVICE_TAG],
        );

        $builder->singleton(
            DatabaseProposalRepository::class,
            static fn(ContainerInterface $container): DatabaseProposalRepository => new DatabaseProposalRepository(
                connection: self::resolveTypedService($container, ConnectionInterface::class),
                schemaInstaller: self::resolveTypedService($container, ProposalSchemaInstaller::class),
            ),
        );
        $builder->alias(ProposalRepositoryInterface::class, DatabaseProposalRepository::class);

        $builder->singleton(
            ProposalCreateOperation::class,
            static fn(ContainerInterface $container): ProposalCreateOperation => new ProposalCreateOperation(
                repository: self::resolveTypedService($container, ProposalRepositoryInterface::class),
                operationBus: static fn(): OperationBus => self::resolveTypedService($container, OperationBus::class),
                operationRegistry: static fn(): OperationRegistry => self::resolveTypedService($container, OperationRegistry::class),
                clock: self::resolveClock($container),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            ProposalListOperation::class,
            static fn(ContainerInterface $container): ProposalListOperation => new ProposalListOperation(
                repository: self::resolveTypedService($container, ProposalRepositoryInterface::class),
                policyEnforcer: self::resolvePolicyEnforcer($container),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            ProposalGetOperation::class,
            static fn(ContainerInterface $container): ProposalGetOperation => new ProposalGetOperation(
                repository: self::resolveTypedService($container, ProposalRepositoryInterface::class),
                policyEnforcer: self::resolvePolicyEnforcer($container),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            ProposalApproveOperation::class,
            static fn(ContainerInterface $container): ProposalApproveOperation => new ProposalApproveOperation(
                repository: self::resolveTypedService($container, ProposalRepositoryInterface::class),
                operationBus: static fn(): OperationBus => self::resolveTypedService($container, OperationBus::class),
                clock: self::resolveClock($container),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            ProposalRejectOperation::class,
            static fn(ContainerInterface $container): ProposalRejectOperation => new ProposalRejectOperation(
                repository: self::resolveTypedService($container, ProposalRepositoryInterface::class),
                clock: self::resolveClock($container),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            ProposalCancelOperation::class,
            static fn(ContainerInterface $container): ProposalCancelOperation => new ProposalCancelOperation(
                repository: self::resolveTypedService($container, ProposalRepositoryInterface::class),
                policyEnforcer: self::resolvePolicyEnforcer($container),
                clock: self::resolveClock($container),
            ),
            [OperationRegistry::OPERATION_TAG],
        );
    }

    public function boot(ContainerInterface $container): void
    {
        self::resolveTypedService($container, ProposalSchemaInstaller::class)->ensureSchema();
    }

    private static function resolveClock(ContainerInterface $container): ClockInterface
    {
        return $container->has(ClockInterface::class)
            ? self::resolveTypedService($container, ClockInterface::class)
            : new SystemClock();
    }

    private static function resolvePolicyEnforcer(ContainerInterface $container): ?PolicyEnforcerInterface
    {
        return $container->has(PolicyEnforcerInterface::class)
            ? self::resolveTypedService($container, PolicyEnforcerInterface::class)
            : null;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function resolveTypedService(ContainerInterface $container, string $type): object
    {
        $service = $container->get($type);

        if (!$service instanceof $type) {
            throw new ProposalException(sprintf(
                'Service "%s" must be an instance of %s, got %s.',
                $type,
                $type,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}

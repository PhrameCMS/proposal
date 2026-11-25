<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Tests\Security;

use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Proposal\Security\ProposalPreviewActor;
use PHPUnit\Framework\TestCase;

final class ProposalPreviewActorTest extends TestCase
{
    public function testPromotesProposeScopesAndPreservesIdentity(): void
    {
        $inner = $this->createActor(
            id: 'agent_42',
            type: ActorType::Agent,
            scopes: [
                'proposal.create',
                'proposal.read',
                'propose.schema.modify',
                'propose.config.admin.settings.write',
                'propose.entity.content.*',
            ],
            onBehalfOf: 'usr_owner_1',
            sessionId: 'sess_abc',
        );

        $preview = new ProposalPreviewActor($inner);

        self::assertSame('agent_42', $preview->id());
        self::assertSame(ActorType::Agent, $preview->type());
        self::assertSame('usr_owner_1', $preview->onBehalfOf());
        self::assertSame('sess_abc', $preview->sessionId());
        self::assertSame(
            [
                'proposal.create',
                'proposal.read',
                'propose.schema.modify',
                'schema.modify',
                'propose.config.admin.settings.write',
                'config.admin.settings.write',
                'propose.entity.content.*',
                'entity.content.*',
            ],
            $preview->scopes(),
        );
        self::assertNotContains('*', $preview->scopes());
    }

    public function testIgnoresNonProposePrefixesAndInvalidProposeRemainders(): void
    {
        $inner = $this->createActor(
            id: 'agent_strict',
            type: ActorType::Agent,
            scopes: [
                'proposal.create',
                'proposer.config.write',
                'my.propose.config.write',
                'PROPOSE.config.write',
                'propose.',
                'propose.   ',
                'propose. config.write',
                'propose.config.write ',
                'propose.a b',
            ],
            onBehalfOf: null,
            sessionId: null,
        );

        $preview = new ProposalPreviewActor($inner);

        self::assertNull($preview->onBehalfOf());
        self::assertNull($preview->sessionId());
        self::assertSame(
            [
                'proposal.create',
                'proposer.config.write',
                'my.propose.config.write',
                'PROPOSE.config.write',
                'propose.',
                'propose.   ',
                'propose. config.write',
                'propose.config.write ',
                'propose.a b',
            ],
            $preview->scopes(),
        );
    }

    public function testPromotesWildcardOnlyWhenActorExplicitlyHoldsProposeWildcard(): void
    {
        $withoutWildcard = new ProposalPreviewActor($this->createActor(
            id: 'agent_narrow',
            type: ActorType::Agent,
            scopes: ['proposal.create', 'propose.config.admin.*'],
        ));

        self::assertContains('config.admin.*', $withoutWildcard->scopes());
        self::assertNotContains('*', $withoutWildcard->scopes());

        $withWildcard = new ProposalPreviewActor($this->createActor(
            id: 'agent_broad',
            type: ActorType::Agent,
            scopes: ['proposal.create', 'propose.*'],
        ));

        self::assertContains('*', $withWildcard->scopes());
    }

    public function testDeduplicatesScopesAndStripsOnlyOneProposePrefix(): void
    {
        $inner = $this->createActor(
            id: 'human_1',
            type: ActorType::Human,
            scopes: [
                'config.admin.settings.write',
                'propose.config.admin.settings.write',
                'propose.propose.config.write',
            ],
        );

        $preview = new ProposalPreviewActor($inner);

        self::assertSame(ActorType::Human, $preview->type());
        self::assertSame(
            [
                'config.admin.settings.write',
                'propose.config.admin.settings.write',
                'propose.propose.config.write',
                'propose.config.write',
            ],
            $preview->scopes(),
        );
        self::assertNotContains('config.write', $preview->scopes());
    }

    public function testHasProposeScopesDetectsProposePrefix(): void
    {
        $withPropose = $this->createActor('a1', ActorType::Agent, ['proposal.create', 'propose.config.write']);
        $withoutPropose = $this->createActor('a2', ActorType::Agent, ['proposal.create', 'proposer.config.write']);

        self::assertTrue(ProposalPreviewActor::hasProposeScopes($withPropose));
        self::assertFalse(ProposalPreviewActor::hasProposeScopes($withoutPropose));
    }

    /**
     * @param list<string> $scopes
     */
    private function createActor(
        string $id,
        ActorType $type,
        array $scopes,
        ?string $onBehalfOf = null,
        ?string $sessionId = null,
    ): ActorInterface {
        return new readonly class ($id, $type, $scopes, $onBehalfOf, $sessionId) implements ActorInterface {
            /**
             * @param list<string> $scopes
             */
            public function __construct(
                private string $id,
                private ActorType $type,
                private array $scopes,
                private ?string $onBehalfOf,
                private ?string $sessionId,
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
                return $this->onBehalfOf;
            }

            public function sessionId(): ?string
            {
                return $this->sessionId;
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Tests\Model;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use JsonSerializable;
use PHPUnit\Framework\TestCase;
use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Contract\DisplayableInterface;
use PhrameCms\Core\Exception\DomainErrorCategory;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Proposal\Exception\InvalidProposalStateException;
use PhrameCms\Proposal\Exception\ProposalConflictException;
use PhrameCms\Proposal\Exception\ProposalException;
use PhrameCms\Proposal\Exception\ProposalNotFoundException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalPage;
use PhrameCms\Proposal\Model\ProposalQuery;
use PhrameCms\Proposal\Model\ProposalStatus;

final class ProposalTest extends TestCase
{
    public function testDisplayLabelWithAndWithoutTarget(): void
    {
        $withTarget = $this->createProposal(target: 'system.site');
        $withoutTarget = $this->createProposal(target: null);
        $blankTarget = $this->createProposal(target: '   ');

        self::assertInstanceOf(DisplayableInterface::class, $withTarget);
        self::assertInstanceOf(JsonSerializable::class, $withTarget);
        self::assertSame('config.set (system.site)', $withTarget->displayLabel());
        self::assertSame('config.set', $withoutTarget->displayLabel());
        self::assertSame('config.set', $blankTarget->displayLabel());
    }

    public function testToArrayAndJsonSerialize(): void
    {
        $createdAt = new DateTimeImmutable('2026-11-25T10:00:00+00:00');
        $updatedAt = new DateTimeImmutable('2026-11-25T10:05:00+00:00');
        $reviewedAt = new DateTimeImmutable('2026-11-25T10:05:00+00:00');

        $proposal = new Proposal(
            id: 'prop_' . str_repeat('a', 32),
            operation: 'config.set',
            input: ['name' => 'system.site', 'data' => ['title' => 'New Title']],
            target: 'system.site',
            status: ProposalStatus::Approved,
            diff: ['before' => ['title' => 'Old'], 'after' => ['title' => 'New Title']],
            beforeHash: 'sha256:before',
            afterHash: 'sha256:after',
            reason: 'Update homepage title',
            proposedBy: 'agent_1',
            proposedByType: ActorType::Agent,
            onBehalfOf: 'user_1',
            reviewedBy: 'user_2',
            reviewNote: 'Looks great',
            appliedCorrelationId: 'corr_123',
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            reviewedAt: $reviewedAt,
        );

        $expected = [
            'id' => 'prop_' . str_repeat('a', 32),
            'operation' => 'config.set',
            'input' => ['name' => 'system.site', 'data' => ['title' => 'New Title']],
            'target' => 'system.site',
            'status' => 'approved',
            'display_label' => 'config.set (system.site)',
            'diff' => ['before' => ['title' => 'Old'], 'after' => ['title' => 'New Title']],
            'before_hash' => 'sha256:before',
            'after_hash' => 'sha256:after',
            'reason' => 'Update homepage title',
            'proposed_by' => 'agent_1',
            'proposed_by_type' => 'agent',
            'on_behalf_of' => 'user_1',
            'reviewed_by' => 'user_2',
            'review_note' => 'Looks great',
            'applied_correlation_id' => 'corr_123',
            'created_at' => $createdAt->format(DateTimeInterface::ATOM),
            'updated_at' => $updatedAt->format(DateTimeInterface::ATOM),
            'reviewed_at' => $reviewedAt->format(DateTimeInterface::ATOM),
        ];

        self::assertSame($expected, $proposal->toArray());
        self::assertSame($expected, $proposal->jsonSerialize());
        self::assertSame(
            $expected,
            json_decode(json_encode($proposal, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
        );

        foreach (array_keys($proposal->toArray()) as $key) {
            self::assertMatchesRegularExpression('/\A[a-z][a-z0-9_]*\z/', $key);
        }

        $pending = $this->createProposal(target: null);
        self::assertNull($pending->toArray()['reviewed_at']);
        self::assertNull($pending->toArray()['target']);
    }

    public function testProposalRejectsBlankId(): void
    {
        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Proposal ID must not be empty.');

        $this->createProposal(id: '   ');
    }

    public function testProposalRejectsBlankOperation(): void
    {
        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Proposal operation must not be empty.');

        $this->createProposal(operation: '   ');
    }

    public function testProposalRejectsBlankProposer(): void
    {
        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Proposal proposer ID must not be empty.');

        $this->createProposal(proposedBy: "\t");
    }

    public function testProposalQueryDefaultsAndBoundaries(): void
    {
        $default = new ProposalQuery();
        self::assertNull($default->status);
        self::assertNull($default->operation);
        self::assertNull($default->proposedBy);
        self::assertSame(50, $default->limit);
        self::assertSame(0, $default->offset);

        $min = new ProposalQuery(
            status: ProposalStatus::Pending,
            operation: 'config.set',
            proposedBy: 'agent_1',
            limit: 1,
            offset: 0,
        );
        $expectedMin = [
            'status' => 'pending',
            'operation' => 'config.set',
            'proposed_by' => 'agent_1',
            'limit' => 1,
            'offset' => 0,
        ];
        self::assertSame($expectedMin, $min->toArray());
        self::assertSame($expectedMin, $min->jsonSerialize());
        self::assertSame(
            $expectedMin,
            json_decode(json_encode($min, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
        );

        foreach (array_keys($min->toArray()) as $key) {
            self::assertMatchesRegularExpression('/\A[a-z][a-z0-9_]*\z/', $key);
        }

        $max = new ProposalQuery(limit: 200, offset: 10);
        self::assertSame(200, $max->limit);
        self::assertSame(10, $max->offset);
        self::assertNull($max->toArray()['status']);
        self::assertNull($max->toArray()['proposed_by']);
    }

    public function testProposalQueryRejectsZeroLimit(): void
    {
        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Query limit must be between 1 and 200, got 0.');

        new ProposalQuery(limit: 0);
    }

    public function testProposalQueryRejectsLimitAboveMaximum(): void
    {
        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Query limit must be between 1 and 200, got 201.');

        new ProposalQuery(limit: 201);
    }

    public function testProposalQueryRejectsNegativeOffset(): void
    {
        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Query offset must be non-negative, got -1.');

        new ProposalQuery(offset: -1);
    }

    public function testProposalQueryRejectsBlankOperationFilter(): void
    {
        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Query operation filter must not be empty.');

        new ProposalQuery(operation: ' ');
    }

    public function testProposalQueryRejectsBlankProposedByFilter(): void
    {
        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Query proposedBy filter must not be empty.');

        new ProposalQuery(proposedBy: '   ');
    }

    public function testProposalPageSerializationAndBounds(): void
    {
        $proposal = $this->createProposal();
        $page = new ProposalPage(
            items: [$proposal],
            total: 1,
            limit: 200,
            offset: 0,
        );

        $expected = [
            'items' => [$proposal->toArray()],
            'total' => 1,
            'limit' => 200,
            'offset' => 0,
        ];

        self::assertSame($expected, $page->toArray());
        self::assertSame($expected, $page->jsonSerialize());

        $minLimitPage = new ProposalPage(items: [], total: 0, limit: 1, offset: 0);
        self::assertSame(0, $minLimitPage->total);
    }

    public function testProposalPageRejectsNegativeTotal(): void
    {
        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Total proposal count must be non-negative, got -1.');

        new ProposalPage(items: [], total: -1, limit: 50, offset: 0);
    }

    public function testProposalPageRejectsInvalidLowLimit(): void
    {
        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Page limit must be between 1 and 200, got 0.');

        new ProposalPage(items: [], total: 0, limit: 0, offset: 0);
    }

    public function testProposalPageRejectsInvalidHighLimit(): void
    {
        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Page limit must be between 1 and 200, got 201.');

        new ProposalPage(items: [], total: 0, limit: 201, offset: 0);
    }

    public function testProposalPageRejectsNegativeOffset(): void
    {
        $this->expectException(ProposalException::class);
        $this->expectExceptionMessage('Page offset must be non-negative, got -1.');

        new ProposalPage(items: [], total: 0, limit: 50, offset: -1);
    }

    public function testExceptionsCarryDomainMetadata(): void
    {
        $notFound = ProposalNotFoundException::forId('prop_missing');
        self::assertInstanceOf(ClientErrorExceptionInterface::class, $notFound);
        self::assertSame(DomainErrorCategory::NotFound, $notFound->errorCategory());
        self::assertSame('prop_missing', $notFound->proposalId);
        self::assertSame('Proposal "prop_missing" was not found.', $notFound->getMessage());

        $conflict = new ProposalConflictException(
            proposalId: 'prop_1',
            expectedBeforeHash: 'sha256:aaa',
            actualBeforeHash: 'sha256:bbb',
            freshDiff: ['changed' => true],
        );
        self::assertInstanceOf(ClientErrorExceptionInterface::class, $conflict);
        self::assertSame(DomainErrorCategory::Conflict, $conflict->errorCategory());
        self::assertSame('prop_1', $conflict->proposalId);
        self::assertSame('sha256:aaa', $conflict->expectedBeforeHash);
        self::assertSame('sha256:bbb', $conflict->actualBeforeHash);
        self::assertSame(['changed' => true], $conflict->freshDiff);
        self::assertStringContainsString('prop_1', $conflict->getMessage());
        self::assertStringContainsString('sha256:aaa', $conflict->getMessage());
        self::assertStringContainsString('sha256:bbb', $conflict->getMessage());

        $nullHashConflict = new ProposalConflictException(
            proposalId: 'prop_2',
            expectedBeforeHash: null,
            actualBeforeHash: null,
            message: 'Custom conflict message',
        );
        self::assertNull($nullHashConflict->expectedBeforeHash);
        self::assertNull($nullHashConflict->actualBeforeHash);
        self::assertNull($nullHashConflict->freshDiff);
        self::assertSame('Custom conflict message', $nullHashConflict->getMessage());

        $invalidState = InvalidProposalStateException::forStatus(
            'prop_3',
            ProposalStatus::Approved,
            'reject',
        );
        self::assertInstanceOf(ClientErrorExceptionInterface::class, $invalidState);
        self::assertSame(DomainErrorCategory::InvalidState, $invalidState->errorCategory());
        self::assertSame('prop_3', $invalidState->proposalId);
        self::assertSame(ProposalStatus::Approved, $invalidState->currentStatus);
        self::assertSame(
            'Cannot reject proposal "prop_3" because its status is "approved" (expected "pending").',
            $invalidState->getMessage(),
        );

        self::assertFalse(is_subclass_of(ProposalException::class, ClientErrorExceptionInterface::class));
    }

    private function createProposal(
        string $id = 'prop_0123456789abcdef0123456789abcdef',
        string $operation = 'config.set',
        ?string $target = 'system.site',
        string $proposedBy = 'agent_1',
    ): Proposal {
        $now = new DateTimeImmutable('2026-11-25T10:00:00Z', new DateTimeZone('UTC'));

        return new Proposal(
            id: $id,
            operation: $operation,
            input: ['key' => 'value'],
            target: $target,
            status: ProposalStatus::Pending,
            diff: null,
            beforeHash: null,
            afterHash: null,
            reason: 'Initial proposal',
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
    }
}

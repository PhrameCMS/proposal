<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Tests\Model;

use PHPUnit\Framework\TestCase;
use PhrameCms\Proposal\Model\ProposalStatus;

final class ProposalStatusTest extends TestCase
{
    public function testCasesAndValues(): void
    {
        self::assertSame('pending', ProposalStatus::Pending->value);
        self::assertSame('approved', ProposalStatus::Approved->value);
        self::assertSame('rejected', ProposalStatus::Rejected->value);
        self::assertSame('cancelled', ProposalStatus::Cancelled->value);

        self::assertSame(
            ['pending', 'approved', 'rejected', 'cancelled'],
            ProposalStatus::values(),
        );
        self::assertSame(ProposalStatus::Pending, ProposalStatus::from('pending'));
        self::assertNull(ProposalStatus::tryFrom('unknown'));
    }
}

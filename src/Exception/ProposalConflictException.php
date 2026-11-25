<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Exception;

use Throwable;

class ProposalConflictException extends ProposalException
{
    /**
     * @param array<string, mixed>|null $freshDiff
     */
    public function __construct(
        public readonly string $proposalId,
        public readonly ?string $expectedBeforeHash,
        public readonly ?string $actualBeforeHash,
        public readonly ?array $freshDiff = null,
        ?string $message = null,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        $resolvedMessage = $message ?? sprintf(
            'Proposal "%s" conflicts with current state (expected beforeHash "%s", actual "%s").',
            $proposalId,
            $expectedBeforeHash ?? 'null',
            $actualBeforeHash ?? 'null',
        );

        parent::__construct($resolvedMessage, $code, $previous);
    }
}

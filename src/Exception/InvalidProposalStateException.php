<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Exception;

use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Exception\DomainErrorCategory;
use PhrameCms\Proposal\Model\ProposalStatus;
use Throwable;

class InvalidProposalStateException extends ProposalException implements ClientErrorExceptionInterface
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?string $proposalId = null,
        public readonly ?ProposalStatus $currentStatus = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function forStatus(
        string $proposalId,
        ProposalStatus $currentStatus,
        string $action,
        int $code = 0,
        ?Throwable $previous = null,
    ): self {
        return new self(
            sprintf(
                'Cannot %s proposal "%s" because its status is "%s" (expected "%s").',
                $action,
                $proposalId,
                $currentStatus->value,
                ProposalStatus::Pending->value,
            ),
            $code,
            $previous,
            $proposalId,
            $currentStatus,
        );
    }

    public function errorCategory(): DomainErrorCategory
    {
        return DomainErrorCategory::InvalidState;
    }
}

<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Exception;

use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Exception\DomainErrorCategory;
use Throwable;

class ProposalNotFoundException extends ProposalException implements ClientErrorExceptionInterface
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?string $proposalId = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function forId(string $proposalId, int $code = 0, ?Throwable $previous = null): self
    {
        return new self(
            sprintf('Proposal "%s" was not found.', $proposalId),
            $code,
            $previous,
            $proposalId,
        );
    }

    public function errorCategory(): DomainErrorCategory
    {
        return DomainErrorCategory::NotFound;
    }
}

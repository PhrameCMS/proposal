<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Model;

use JsonSerializable;
use PhrameCms\Proposal\Exception\ProposalException;

final readonly class ProposalQuery implements JsonSerializable
{
    public const int MIN_LIMIT = 1;

    public const int MAX_LIMIT = 200;

    public const int DEFAULT_LIMIT = 50;

    /**
     * @throws ProposalException
     */
    public function __construct(
        public ?ProposalStatus $status = null,
        public ?string $operation = null,
        public ?string $proposedBy = null,
        public int $limit = self::DEFAULT_LIMIT,
        public int $offset = 0,
    ) {
        if ($operation !== null && trim($operation) === '') {
            throw new ProposalException('Query operation filter must not be empty.');
        }

        if ($proposedBy !== null && trim($proposedBy) === '') {
            throw new ProposalException('Query proposedBy filter must not be empty.');
        }

        if ($limit < self::MIN_LIMIT || $limit > self::MAX_LIMIT) {
            throw new ProposalException(sprintf(
                'Query limit must be between %d and %d, got %d.',
                self::MIN_LIMIT,
                self::MAX_LIMIT,
                $limit,
            ));
        }

        if ($offset < 0) {
            throw new ProposalException(sprintf('Query offset must be non-negative, got %d.', $offset));
        }
    }

    /**
     * @return array{
     *     status: string|null,
     *     operation: string|null,
     *     proposed_by: string|null,
     *     limit: int,
     *     offset: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status?->value,
            'operation' => $this->operation,
            'proposed_by' => $this->proposedBy,
            'limit' => $this->limit,
            'offset' => $this->offset,
        ];
    }

    /**
     * @return array{
     *     status: string|null,
     *     operation: string|null,
     *     proposed_by: string|null,
     *     limit: int,
     *     offset: int,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}

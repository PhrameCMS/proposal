<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Model;

use JsonSerializable;
use PhrameCms\Proposal\Exception\ProposalException;

/**
 * @phpstan-import-type ProposalArray from Proposal
 */
final readonly class ProposalPage implements JsonSerializable
{
    /**
     * @param list<Proposal> $items
     *
     * @throws ProposalException
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $limit,
        public int $offset,
    ) {
        if ($total < 0) {
            throw new ProposalException(sprintf('Total proposal count must be non-negative, got %d.', $total));
        }

        if ($limit < ProposalQuery::MIN_LIMIT || $limit > ProposalQuery::MAX_LIMIT) {
            throw new ProposalException(sprintf(
                'Page limit must be between %d and %d, got %d.',
                ProposalQuery::MIN_LIMIT,
                ProposalQuery::MAX_LIMIT,
                $limit,
            ));
        }

        if ($offset < 0) {
            throw new ProposalException(sprintf('Page offset must be non-negative, got %d.', $offset));
        }
    }

    /**
     * @return array{
     *     items: list<ProposalArray>,
     *     total: int,
     *     limit: int,
     *     offset: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'items' => array_map(
                static fn(Proposal $item): array => $item->toArray(),
                $this->items,
            ),
            'total' => $this->total,
            'limit' => $this->limit,
            'offset' => $this->offset,
        ];
    }

    /**
     * @return array{
     *     items: list<ProposalArray>,
     *     total: int,
     *     limit: int,
     *     offset: int,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}

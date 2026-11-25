<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Contract;

use PhrameCms\Proposal\Exception\ProposalException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalPage;
use PhrameCms\Proposal\Model\ProposalQuery;

interface ProposalRepositoryInterface
{
    /**
     * Persists a new proposal or updates an existing proposal by its ID.
     *
     * @throws ProposalException
     */
    public function save(Proposal $proposal): void;

    /**
     * Returns the proposal with the given ID, or null if it does not exist.
     *
     * @throws ProposalException
     */
    public function findById(string $id): ?Proposal;

    /**
     * Lists proposals matching the given query filters and pagination bounds.
     *
     * @throws ProposalException
     */
    public function list(ProposalQuery $query): ProposalPage;

    /**
     * Returns proposal counts keyed by every ProposalStatus value.
     *
     * @return array<string, int>
     * @throws ProposalException
     */
    public function countByStatus(): array;
}

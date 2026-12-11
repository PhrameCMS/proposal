<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Contract;

use PhrameCms\Proposal\Exception\ProposalException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalPage;
use PhrameCms\Proposal\Model\ProposalQuery;
use PhrameCms\Proposal\Model\ProposalStatus;

interface ProposalRepositoryInterface
{
    /**
     * Persists a new proposal or updates an existing proposal by its ID.
     *
     * @throws ProposalException
     */
    public function save(Proposal $proposal): void;

    /**
     * Atomically updates an existing proposal only if its persisted status matches $expectedStatus.
     *
     * Returns true if the conditional transition succeeded (1 row updated), or false if the proposal
     * does not exist or its persisted status did not match $expectedStatus.
     *
     * @throws ProposalException
     */
    public function transitionStatus(Proposal $proposal, ProposalStatus $expectedStatus): bool;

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
     * Returns proposal counts keyed by every ProposalStatus value, optionally scoped to a proposer.
     *
     * @return array<string, int>
     * @throws ProposalException
     */
    public function countByStatus(?string $proposedBy = null): array;
}

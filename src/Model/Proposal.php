<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Model;

use DateTimeImmutable;
use DateTimeInterface;
use JsonSerializable;
use PhrameCms\Core\Contract\DisplayableInterface;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Proposal\Exception\ProposalException;

/**
 * @phpstan-type ProposalArray array{
 *     id: string,
 *     operation: string,
 *     input: array<string, mixed>,
 *     target: string|null,
 *     status: string,
 *     display_label: string,
 *     diff: array<string, mixed>|null,
 *     before_hash: string|null,
 *     after_hash: string|null,
 *     reason: string,
 *     proposed_by: string,
 *     proposed_by_type: string,
 *     on_behalf_of: string|null,
 *     reviewed_by: string|null,
 *     review_note: string|null,
 *     applied_correlation_id: string|null,
 *     created_at: string,
 *     updated_at: string,
 *     reviewed_at: string|null,
 * }
 */
final readonly class Proposal implements DisplayableInterface, JsonSerializable
{
    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $diff
     *
     * @throws ProposalException
     */
    public function __construct(
        public string $id,
        public string $operation,
        public array $input,
        public ?string $target,
        public ProposalStatus $status,
        public ?array $diff,
        public ?string $beforeHash,
        public ?string $afterHash,
        public string $reason,
        public string $proposedBy,
        public ActorType $proposedByType,
        public ?string $onBehalfOf,
        public ?string $reviewedBy,
        public ?string $reviewNote,
        public ?string $appliedCorrelationId,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ?DateTimeImmutable $reviewedAt,
    ) {
        if (trim($id) === '') {
            throw new ProposalException('Proposal ID must not be empty.');
        }

        if (trim($operation) === '') {
            throw new ProposalException('Proposal operation must not be empty.');
        }

        if (trim($proposedBy) === '') {
            throw new ProposalException('Proposal proposer ID must not be empty.');
        }
    }

    public function displayLabel(): string
    {
        if ($this->target !== null && trim($this->target) !== '') {
            return sprintf('%s (%s)', $this->operation, $this->target);
        }

        return $this->operation;
    }

    /**
     * @return ProposalArray
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'operation' => $this->operation,
            'input' => $this->input,
            'target' => $this->target,
            'status' => $this->status->value,
            'display_label' => $this->displayLabel(),
            'diff' => $this->diff,
            'before_hash' => $this->beforeHash,
            'after_hash' => $this->afterHash,
            'reason' => $this->reason,
            'proposed_by' => $this->proposedBy,
            'proposed_by_type' => $this->proposedByType->value,
            'on_behalf_of' => $this->onBehalfOf,
            'reviewed_by' => $this->reviewedBy,
            'review_note' => $this->reviewNote,
            'applied_correlation_id' => $this->appliedCorrelationId,
            'created_at' => $this->createdAt->format(DateTimeInterface::ATOM),
            'updated_at' => $this->updatedAt->format(DateTimeInterface::ATOM),
            'reviewed_at' => $this->reviewedAt?->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return ProposalArray
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}

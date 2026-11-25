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
 *     displayLabel: string,
 *     diff: array<string, mixed>|null,
 *     beforeHash: string|null,
 *     afterHash: string|null,
 *     reason: string,
 *     proposedBy: string,
 *     proposedByType: string,
 *     onBehalfOf: string|null,
 *     reviewedBy: string|null,
 *     reviewNote: string|null,
 *     appliedCorrelationId: string|null,
 *     createdAt: string,
 *     updatedAt: string,
 *     reviewedAt: string|null,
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
            'displayLabel' => $this->displayLabel(),
            'diff' => $this->diff,
            'beforeHash' => $this->beforeHash,
            'afterHash' => $this->afterHash,
            'reason' => $this->reason,
            'proposedBy' => $this->proposedBy,
            'proposedByType' => $this->proposedByType->value,
            'onBehalfOf' => $this->onBehalfOf,
            'reviewedBy' => $this->reviewedBy,
            'reviewNote' => $this->reviewNote,
            'appliedCorrelationId' => $this->appliedCorrelationId,
            'createdAt' => $this->createdAt->format(DateTimeInterface::ATOM),
            'updatedAt' => $this->updatedAt->format(DateTimeInterface::ATOM),
            'reviewedAt' => $this->reviewedAt?->format(DateTimeInterface::ATOM),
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

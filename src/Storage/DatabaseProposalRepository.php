<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Storage;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Exception\ProposalException;
use PhrameCms\Proposal\Model\Proposal;
use PhrameCms\Proposal\Model\ProposalPage;
use PhrameCms\Proposal\Model\ProposalQuery;
use PhrameCms\Proposal\Model\ProposalStatus;
use Throwable;

final class DatabaseProposalRepository implements ProposalRepositoryInterface
{
    private const string UTC_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    private readonly ProposalSchemaInstaller $schemaInstaller;

    private readonly string $tableName;

    /**
     * @throws ProposalException
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        ?ProposalSchemaInstaller $schemaInstaller = null,
        string $tableName = ProposalSchemaInstaller::TABLE_PROPOSALS,
    ) {
        $this->schemaInstaller = $schemaInstaller ?? new ProposalSchemaInstaller(
            $connection,
            null,
            $tableName,
        );
        $this->tableName = $this->schemaInstaller->tableName();
    }

    public function save(Proposal $proposal): void
    {
        $this->schemaInstaller->ensureSchema();
        $payload = $this->encodePayload($proposal);

        try {
            $this->connection->transactional(function (ConnectionInterface $connection) use ($proposal, $payload): void {
                $existing = $connection->query()
                    ->table($this->tableName)
                    ->select('id')
                    ->where('id', '=', $proposal->id)
                    ->first();

                if ($existing !== null) {
                    $connection->query()
                        ->table($this->tableName)
                        ->where('id', '=', $proposal->id)
                        ->update($payload);

                    return;
                }

                $connection->query()
                    ->table($this->tableName)
                    ->insert(['id' => $proposal->id] + $payload);
            });
        } catch (ProposalException $e) {
            throw $e;
        } catch (DatabaseException $e) {
            throw new ProposalException($e->getMessage(), (int) $e->getCode(), $e);
        } catch (Throwable $e) {
            throw new ProposalException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    public function transitionStatus(Proposal $proposal, ProposalStatus $expectedStatus): bool
    {
        $this->schemaInstaller->ensureSchema();

        if ($proposal->status === $expectedStatus) {
            throw new ProposalException(sprintf(
                'Cannot transition proposal "%s" to its current expected status "%s".',
                $proposal->id,
                $expectedStatus->value,
            ));
        }

        $payload = $this->encodePayload($proposal);

        try {
            $affected = $this->connection->query()
                ->table($this->tableName)
                ->where('id', '=', $proposal->id)
                ->andWhere('status', '=', $expectedStatus->value)
                ->update($payload);
        } catch (DatabaseException $e) {
            throw new ProposalException($e->getMessage(), (int) $e->getCode(), $e);
        } catch (Throwable $e) {
            throw new ProposalException($e->getMessage(), (int) $e->getCode(), $e);
        }

        return $affected === 1;
    }

    public function findById(string $id): ?Proposal
    {
        $this->schemaInstaller->ensureSchema();

        try {
            $row = $this->connection->query()
                ->table($this->tableName)
                ->select(
                    'id',
                    'operation',
                    'input',
                    'target',
                    'status',
                    'diff',
                    'before_hash',
                    'after_hash',
                    'reason',
                    'proposed_by',
                    'proposed_by_type',
                    'on_behalf_of',
                    'reviewed_by',
                    'review_note',
                    'applied_correlation_id',
                    'created_at',
                    'updated_at',
                    'reviewed_at',
                )
                ->where('id', '=', $id)
                ->first();
        } catch (DatabaseException $e) {
            throw new ProposalException($e->getMessage(), (int) $e->getCode(), $e);
        }

        if ($row === null) {
            return null;
        }

        return $this->hydrateRow($row);
    }

    public function list(ProposalQuery $query): ProposalPage
    {
        $this->schemaInstaller->ensureSchema();

        try {
            $countQuery = $this->connection->query()->table($this->tableName);
            $this->applyFilters($countQuery, $query);
            $total = $countQuery->count();

            $selectQuery = $this->connection->query()
                ->table($this->tableName)
                ->select(
                    'id',
                    'operation',
                    'input',
                    'target',
                    'status',
                    'diff',
                    'before_hash',
                    'after_hash',
                    'reason',
                    'proposed_by',
                    'proposed_by_type',
                    'on_behalf_of',
                    'reviewed_by',
                    'review_note',
                    'applied_correlation_id',
                    'created_at',
                    'updated_at',
                    'reviewed_at',
                );
            $this->applyFilters($selectQuery, $query);

            $rows = $selectQuery
                ->orderBy('created_at', 'DESC')
                ->orderBy('id', 'DESC')
                ->limit($query->limit)
                ->offset($query->offset)
                ->get();
        } catch (DatabaseException $e) {
            throw new ProposalException($e->getMessage(), (int) $e->getCode(), $e);
        }

        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->hydrateRow($row);
        }

        return new ProposalPage(
            items: $items,
            total: $total,
            limit: $query->limit,
            offset: $query->offset,
        );
    }

    public function countByStatus(?string $proposedBy = null): array
    {
        $this->schemaInstaller->ensureSchema();

        $counts = [];
        try {
            foreach (ProposalStatus::cases() as $status) {
                $query = $this->connection->query()
                    ->table($this->tableName)
                    ->where('status', '=', $status->value);

                if ($proposedBy !== null) {
                    $query->andWhere('proposed_by', '=', $proposedBy);
                }

                $counts[$status->value] = $query->count();
            }
        } catch (DatabaseException $e) {
            throw new ProposalException($e->getMessage(), (int) $e->getCode(), $e);
        }

        return $counts;
    }

    /**
     * @return array<string, string|null>
     * @throws ProposalException
     */
    private function encodePayload(Proposal $proposal): array
    {
        try {
            $inputJson = json_encode($proposal->input, JSON_THROW_ON_ERROR);
            $diffJson = $proposal->diff !== null
                ? json_encode($proposal->diff, JSON_THROW_ON_ERROR)
                : null;
        } catch (JsonException $e) {
            throw new ProposalException(
                sprintf('Failed to encode proposal "%s" payload as JSON: %s', $proposal->id, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        return [
            'operation' => $proposal->operation,
            'input' => $inputJson,
            'target' => $proposal->target,
            'status' => $proposal->status->value,
            'diff' => $diffJson,
            'before_hash' => $proposal->beforeHash,
            'after_hash' => $proposal->afterHash,
            'reason' => $proposal->reason,
            'proposed_by' => $proposal->proposedBy,
            'proposed_by_type' => $proposal->proposedByType->value,
            'on_behalf_of' => $proposal->onBehalfOf,
            'reviewed_by' => $proposal->reviewedBy,
            'review_note' => $proposal->reviewNote,
            'applied_correlation_id' => $proposal->appliedCorrelationId,
            'created_at' => self::formatDateTime($proposal->createdAt),
            'updated_at' => self::formatDateTime($proposal->updatedAt),
            'reviewed_at' => $proposal->reviewedAt !== null
                ? self::formatDateTime($proposal->reviewedAt)
                : null,
        ];
    }

    private function applyFilters(QueryBuilderInterface $builder, ProposalQuery $query): void
    {
        if ($query->status !== null) {
            $builder->where('status', '=', $query->status->value);
        }

        if ($query->operation !== null) {
            $builder->where('operation', '=', $query->operation);
        }

        if ($query->proposedBy !== null) {
            $builder->where('proposed_by', '=', $query->proposedBy);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @throws ProposalException
     */
    private function hydrateRow(array $row): Proposal
    {
        $statusValue = self::requireString($row, 'status');
        $status = ProposalStatus::tryFrom($statusValue);
        if ($status === null) {
            throw new ProposalException(sprintf('Unknown proposal status "%s".', $statusValue));
        }

        $actorTypeValue = self::requireString($row, 'proposed_by_type');
        $actorType = ActorType::tryFrom($actorTypeValue);
        if ($actorType === null) {
            throw new ProposalException(sprintf('Unknown proposal actor type "%s".', $actorTypeValue));
        }

        $input = self::decodeJsonObject(self::requireString($row, 'input'), 'input');
        $rawDiff = self::optionalString($row, 'diff');
        $diff = $rawDiff !== null ? self::decodeJsonObject($rawDiff, 'diff') : null;

        $rawReviewedAt = self::optionalString($row, 'reviewed_at');

        return new Proposal(
            id: self::requireString($row, 'id'),
            operation: self::requireString($row, 'operation'),
            input: $input,
            target: self::optionalString($row, 'target'),
            status: $status,
            diff: $diff,
            beforeHash: self::optionalString($row, 'before_hash'),
            afterHash: self::optionalString($row, 'after_hash'),
            reason: self::requireString($row, 'reason'),
            proposedBy: self::requireString($row, 'proposed_by'),
            proposedByType: $actorType,
            onBehalfOf: self::optionalString($row, 'on_behalf_of'),
            reviewedBy: self::optionalString($row, 'reviewed_by'),
            reviewNote: self::optionalString($row, 'review_note'),
            appliedCorrelationId: self::optionalString($row, 'applied_correlation_id'),
            createdAt: self::parseDateTime(self::requireString($row, 'created_at'), 'created_at'),
            updatedAt: self::parseDateTime(self::requireString($row, 'updated_at'), 'updated_at'),
            reviewedAt: $rawReviewedAt !== null ? self::parseDateTime($rawReviewedAt, 'reviewed_at') : null,
        );
    }

    /**
     * @return array<string, mixed>
     * @throws ProposalException
     */
    private static function decodeJsonObject(string $raw, string $column): array
    {
        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ProposalException(
                sprintf('Column "%s" contains invalid JSON: %s', $column, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        if (!is_array($decoded)) {
            throw new ProposalException(sprintf('Column "%s" must decode to a JSON object.', $column));
        }

        /** @var array<string, mixed> $normalized */
        $normalized = [];
        foreach ($decoded as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    private static function formatDateTime(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT);
    }

    /**
     * @throws ProposalException
     */
    private static function parseDateTime(string $value, string $column): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        $parsed = DateTimeImmutable::createFromFormat('!' . self::UTC_FORMAT, $value, $utc);
        if ($parsed !== false) {
            return $parsed;
        }

        try {
            return (new DateTimeImmutable($value, $utc))->setTimezone($utc);
        } catch (Throwable $e) {
            throw new ProposalException(
                sprintf('Column "%s" contains an invalid timestamp "%s".', $column, $value),
                (int) $e->getCode(),
                $e,
            );
        }
    }

    /**
     * @param array<string, mixed> $row
     * @throws ProposalException
     */
    private static function requireString(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        if (!is_string($value)) {
            throw new ProposalException(sprintf(
                'Expected string column "%s", got "%s".',
                $column,
                get_debug_type($value),
            ));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     * @throws ProposalException
     */
    private static function optionalString(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new ProposalException(sprintf(
                'Expected nullable string column "%s", got "%s".',
                $column,
                get_debug_type($value),
            ));
        }

        return $value;
    }
}

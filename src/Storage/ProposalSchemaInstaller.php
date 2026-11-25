<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Storage;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\IdentifierValidator;
use PhrameCms\Database\Schema\TableBlueprint;
use PhrameCms\Proposal\Exception\ProposalException;
use PhrameCms\Proposal\ProposalModule;

final class ProposalSchemaInstaller implements SchemaInstallerInterface
{
    public const string TABLE_PROPOSALS = 'phrame_proposals';

    private readonly SchemaBuilderInterface $schema;

    private bool $schemaEnsured = false;

    /**
     * @throws ProposalException
     */
    public function __construct(
        ConnectionInterface $connection,
        ?SchemaBuilderInterface $schema = null,
        private readonly string $tableName = self::TABLE_PROPOSALS,
    ) {
        try {
            IdentifierValidator::assertValid($this->tableName, 'table');
        } catch (SchemaException $e) {
            throw new ProposalException($e->getMessage(), (int) $e->getCode(), $e);
        }

        $this->schema = $schema ?? $connection->schema();
    }

    public function name(): string
    {
        return ProposalModule::NAME;
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return [$this->tableName];
    }

    public function tableName(): string
    {
        return $this->tableName;
    }

    /**
     * @throws ProposalException
     */
    public function isInstalled(): bool
    {
        try {
            return $this->schema->hasTable($this->tableName);
        } catch (SchemaException $e) {
            throw new ProposalException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * Idempotently creates the phrame_proposals table via SchemaBuilderInterface.
     *
     * @throws ProposalException
     */
    public function install(): void
    {
        try {
            if (!$this->schema->hasTable($this->tableName)) {
                $this->schema->createTable($this->tableName, static function (TableBlueprint $table): void {
                    $table->column('id', ColumnType::String, length: 64);
                    $table->column('operation', ColumnType::String, length: 191);
                    $table->column('input', ColumnType::Text);
                    $table->column('target', ColumnType::String, nullable: true, length: 255);
                    $table->column('status', ColumnType::String, length: 32);
                    $table->column('diff', ColumnType::Text, nullable: true);
                    $table->column('before_hash', ColumnType::String, nullable: true, length: 128);
                    $table->column('after_hash', ColumnType::String, nullable: true, length: 128);
                    $table->column('reason', ColumnType::Text);
                    $table->column('proposed_by', ColumnType::String, length: 191);
                    $table->column('proposed_by_type', ColumnType::String, length: 32);
                    $table->column('on_behalf_of', ColumnType::String, nullable: true, length: 191);
                    $table->column('reviewed_by', ColumnType::String, nullable: true, length: 191);
                    $table->column('review_note', ColumnType::Text, nullable: true);
                    $table->column('applied_correlation_id', ColumnType::String, nullable: true, length: 191);
                    $table->column('created_at', ColumnType::String, length: 64);
                    $table->column('updated_at', ColumnType::String, length: 64);
                    $table->column('reviewed_at', ColumnType::String, nullable: true, length: 64);
                    $table->primaryKey('id');
                    $table->index(['status']);
                    $table->index(['proposed_by']);
                    $table->index(['created_at']);
                });
            }

            $this->schemaEnsured = true;
        } catch (SchemaException $e) {
            throw new ProposalException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @throws ProposalException
     */
    public function ensureSchema(): void
    {
        if ($this->schemaEnsured) {
            return;
        }

        $this->install();
    }
}

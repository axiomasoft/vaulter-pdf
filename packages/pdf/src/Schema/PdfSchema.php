<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Schema;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Vaulter\Schema\HostKeyColumns;
use Vaulter\Schema\ModuleSchema;
use Vaulter\Schema\SchemaHelpers;
use Vaulter\Schema\ValueObjects\KeyColumnExpectation;

final readonly class PdfSchema implements ModuleSchema
{
    public function __construct(private SchemaHelpers $schema) {}

    public function entities(): array
    {
        return [
            'pdf_layer_heads',
            'pdf_layer_revisions',
            'pdf_layer_merge_operations',
            'pdf_export_jobs',
        ];
    }

    public function keyColumns(): array
    {
        return [
            new KeyColumnExpectation('pdf_layer_heads', 'tenant_id', 'HK'),
            new KeyColumnExpectation('pdf_layer_revisions', 'tenant_id', 'HK'),
            new KeyColumnExpectation('pdf_layer_revisions', 'author_id', 'HK'),
            new KeyColumnExpectation('pdf_layer_merge_operations', 'tenant_id', 'HK'),
            new KeyColumnExpectation('pdf_layer_merge_operations', 'subject_id', 'HK'),
            new KeyColumnExpectation('pdf_export_jobs', 'tenant_id', 'HK'),
            new KeyColumnExpectation('pdf_export_jobs', 'subject_id', 'HK'),
            new KeyColumnExpectation('pdf_export_jobs', 'output_blob_id', 'REF'),
        ];
    }

    public function create(string $entity): void
    {
        if (!in_array($entity, $this->entities(), true)) {
            throw new InvalidArgumentException('Unknown PDF table '.$entity);
        }

        $db = $this->schema->dbConnection();
        $rawSql = file_get_contents(dirname(__DIR__, 2).'/database/sql/'.$entity.'.sql');
        if ($rawSql === false) {
            throw new RuntimeException('Missing PDF SQL definition '.$entity);
        }

        $sql = $rawSql;
        $driver = $db->getDriverName();

        if ($driver === 'pgsql') {
            $db->statement("SET LOCAL lock_timeout = '2s'");
            $db->statement("SET LOCAL statement_timeout = '15s'");

            if (str_contains($sql, 'output_blob_id uuid')) {
                /** @var object{type?: mixed}|null $column */
                $column = $db->selectOne(
                    'SELECT format_type(atttypid, atttypmod) AS type FROM pg_attribute WHERE attrelid = to_regclass(?) AND attname = ?',
                    [$this->schema->table('blobs'), 'id'],
                );
                $type = $column !== null && isset($column->type) && is_string($column->type) ? $column->type : '';
                if (preg_match('/^(?:uuid|bigint|character(?: varying)?\(\d+\))$/D', $type) !== 1) {
                    throw new LogicException('Unsupported Vaulter blob owner key type '.$type);
                }
                $sql = str_replace('output_blob_id uuid', 'output_blob_id '.$type, $sql);
            }

            $hostKeyType = HostKeyColumns::sqlType('pgsql');
            foreach (['tenant_id', 'author_id', 'subject_id'] as $hostField) {
                $sql = str_replace($hostField.' varchar(64)', $hostField.' '.$hostKeyType, $sql);
            }
        } elseif ($driver === 'sqlite') {
            $sql = str_replace(
                [' DEFAULT uuidv7()', 'DEFAULT now()'],
                ['', 'DEFAULT CURRENT_TIMESTAMP'],
                $sql,
            );
            $sql = str_replace(
                [
                    "original_sha256 ~ '^[0-9a-f]{64}$'",
                    "fingerprint ~ '^[0-9a-f]{64}$'",
                    "output_sha256 ~ '^[0-9a-f]{64}$'",
                ],
                [
                    "length(original_sha256) = 64 AND original_sha256 NOT GLOB '*[^0-9a-f]*'",
                    "length(fingerprint) = 64 AND fingerprint NOT GLOB '*[^0-9a-f]*'",
                    "length(output_sha256) = 64 AND output_sha256 NOT GLOB '*[^0-9a-f]*'",
                ],
                $sql,
            );
        } else {
            throw new LogicException('Vaulter PDF requires PostgreSQL or SQLite.');
        }

        $replaced = preg_replace_callback('/\bv_(\w+)/', fn (array $match): string => $this->schema->table($match[1]), $sql);
        $sql = is_string($replaced) ? $replaced : $sql;

        foreach (array_filter(array_map(trim(...), explode(';', $sql)), static fn (string $statement): bool => $statement !== '') as $statement) {
            $db->statement($statement);
        }
    }

    public function drop(string $entity): void
    {
        $this->schema->schemaConnection()->dropIfExists($this->schema->table($entity));
    }
}

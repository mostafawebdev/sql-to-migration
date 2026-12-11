<?php

declare(strict_types=1);

namespace SqlToMigration\Sql;

final class ForeignKey
{
    /**
     * @param list<string> $columns
     * @param list<string> $referencedColumns
     */
    public function __construct(
        public array $columns,
        public string $referencedTable,
        public array $referencedColumns,
        public ?string $onDelete = null,
        public ?string $onUpdate = null,
        public ?string $name = null,
    ) {
    }
}

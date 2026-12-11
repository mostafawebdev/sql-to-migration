<?php

declare(strict_types=1);

namespace SqlToMigration\Sql;

final class Table
{
    /**
     * @param list<Column> $columns
     * @param list<Index> $indexes
     * @param list<ForeignKey> $foreignKeys
     * @param list<string> $notes
     */
    public function __construct(
        public string $name,
        public array $columns = [],
        public array $indexes = [],
        public array $foreignKeys = [],
        public ?string $engine = null,
        public ?string $charset = null,
        public ?string $collation = null,
        public ?string $comment = null,
        public array $notes = [],
    ) {
    }

    public function addNote(string $note): void
    {
        if (!in_array($note, $this->notes, true)) {
            $this->notes[] = $note;
        }
    }

    public function column(string $name): ?Column
    {
        foreach ($this->columns as $column) {
            if ($column->name === $name) {
                return $column;
            }
        }

        return null;
    }

    public function primaryIndex(): ?Index
    {
        foreach ($this->indexes as $index) {
            if ($index->type === 'primary') {
                return $index;
            }
        }

        return null;
    }

    public function autoIncrementColumn(): ?Column
    {
        foreach ($this->columns as $column) {
            if ($column->autoIncrement) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Tables this one points at with a foreign key, so migrations can be ordered.
     *
     * @return list<string>
     */
    public function referencedTables(): array
    {
        $tables = [];
        foreach ($this->foreignKeys as $foreignKey) {
            if (!in_array($foreignKey->referencedTable, $tables, true)) {
                $tables[] = $foreignKey->referencedTable;
            }
        }

        return $tables;
    }
}

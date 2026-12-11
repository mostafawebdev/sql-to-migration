<?php

declare(strict_types=1);

namespace SqlToMigration\Sql;

final class Index
{
    /**
     * @param list<array{name: string, length: int|null}> $columns
     */
    public function __construct(
        public string $type,
        public array $columns,
        public ?string $name = null,
    ) {
    }

    public function columnNames(): array
    {
        return array_map(static fn (array $column): string => $column['name'], $this->columns);
    }

    public function hasPrefixLengths(): bool
    {
        foreach ($this->columns as $column) {
            if ($column['length'] !== null) {
                return true;
            }
        }

        return false;
    }
}

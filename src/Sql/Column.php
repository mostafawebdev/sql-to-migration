<?php

declare(strict_types=1);

namespace SqlToMigration\Sql;

final class Column
{
    /**
     * @param list<string> $args  the raw type arguments, unquoted: varchar(191) -> ['191']
     */
    public function __construct(
        public string $name,
        public string $type,
        public array $args = [],
        public bool $unsigned = false,
        public bool $nullable = true,
        public bool $hasDefault = false,
        public mixed $default = null,
        public bool $defaultIsExpression = false,
        public bool $autoIncrement = false,
        public bool $primary = false,
        public bool $unique = false,
        public ?string $comment = null,
        public ?string $charset = null,
        public ?string $collation = null,
        public ?string $onUpdate = null,
        public bool $generated = false,
    ) {
    }

    public function lowerType(): string
    {
        return strtolower($this->type);
    }

    public function firstArg(): ?string
    {
        return $this->args[0] ?? null;
    }
}

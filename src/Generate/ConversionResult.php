<?php

declare(strict_types=1);

namespace SqlToMigration\Generate;

final class ConversionResult
{
    /**
     * @param list<array{filename: string, table: string, code: string}> $migrations
     * @param list<string> $warnings
     */
    public function __construct(
        public readonly array $migrations,
        public readonly array $warnings,
        public readonly int $statements,
        public readonly int $skippedStatements,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->migrations === [];
    }

    /**
     * @return list<string>
     */
    public function tableNames(): array
    {
        return array_map(static fn (array $migration): string => $migration['table'], $this->migrations);
    }

    public function combinedCode(): string
    {
        return implode("\n", array_map(static fn (array $migration): string => $migration['code'], $this->migrations));
    }
}

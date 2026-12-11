<?php

declare(strict_types=1);

namespace SqlToMigration\Generate;

use DateTimeImmutable;
use SqlToMigration\Sql\CreateTableParser;
use SqlToMigration\Sql\StatementSplitter;
use SqlToMigration\Sql\Table;

/**
 * Turns a whole .sql dump into an ordered set of Laravel migrations.
 */
final class SchemaConverter
{
    public function __construct(
        private readonly CreateTableParser $parser = new CreateTableParser(),
        private readonly MigrationWriter $writer = new MigrationWriter(),
    ) {
    }

    public function convert(string $sql, ?string $startTimestamp = null): ConversionResult
    {
        $statements = StatementSplitter::split($sql);
        $tables = [];
        $skipped = 0;

        foreach ($statements as $statement) {
            $table = $this->parser->parse($statement);

            if ($table === null) {
                $skipped++;
                continue;
            }

            if (isset($tables[$table->name])) {
                $table->addNote('This table appears more than once in the dump; the last definition was converted.');
            }

            $tables[$table->name] = $table;
        }

        if ($tables === []) {
            return new ConversionResult(
                [],
                ['No CREATE TABLE statement was found. Paste a MySQL dump or a single CREATE TABLE.'],
                count($statements),
                $skipped,
            );
        }

        $warnings = [];
        $ordered = $this->orderByDependencies($tables, $warnings);
        $timestamp = $startTimestamp ?? date('Y_m_d_His');
        $migrations = [];

        foreach ($ordered as $index => $table) {
            $migrations[] = [
                'filename' => $this->writer->fileName($this->shift($timestamp, $index), $table),
                'table' => $table->name,
                'code' => $this->writer->render($table),
            ];

            foreach ($table->notes as $note) {
                $warnings[] = $table->name . ': ' . $note;
            }
        }

        return new ConversionResult($migrations, $warnings, count($statements), $skipped);
    }

    /**
     * Creates referenced tables first, so foreign keys resolve. Tables caught in
     * a loop are left in dump order with a warning.
     *
     * @param array<string, Table> $tables
     * @param list<string> $warnings
     * @return list<Table>
     */
    private function orderByDependencies(array $tables, array &$warnings): array
    {
        $dependencies = [];

        foreach ($tables as $name => $table) {
            $resolved = [];

            foreach ($table->referencedTables() as $referenced) {
                if ($referenced === $name) {
                    continue;
                }

                if (isset($tables[$referenced])) {
                    $resolved[] = $referenced;
                    continue;
                }

                $table->addNote(sprintf(
                    'A foreign key points at `%s`, which is not in this dump. That migration will fail until the table exists.',
                    $referenced,
                ));
            }

            $dependencies[$name] = $resolved;
        }

        $ordered = [];
        $remaining = array_keys($tables);

        while ($remaining !== []) {
            $progressed = false;

            foreach ($remaining as $position => $name) {
                $blocked = array_filter(
                    $dependencies[$name],
                    static fn (string $dependency): bool => in_array($dependency, $remaining, true),
                );

                if ($blocked !== []) {
                    continue;
                }

                $ordered[] = $tables[$name];
                unset($remaining[$position]);
                $remaining = array_values($remaining);
                $progressed = true;
                break;
            }

            if ($progressed) {
                continue;
            }

            foreach ($remaining as $name) {
                $warnings[] = $name . ': foreign keys form a loop, so these tables keep the order they have in the dump. Split the constraint into its own migration.';
                $ordered[] = $tables[$name];
            }

            break;
        }

        return $ordered;
    }

    private function shift(string $timestamp, int $seconds): string
    {
        $date = DateTimeImmutable::createFromFormat('Y_m_d_His', $timestamp);

        if ($date === false) {
            $date = new DateTimeImmutable();
        }

        return $date->modify(sprintf('+%d seconds', $seconds))->format('Y_m_d_His');
    }
}

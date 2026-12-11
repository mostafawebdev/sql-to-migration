<?php

declare(strict_types=1);

namespace SqlToMigration\Generate;

use SqlToMigration\Sql\Column;
use SqlToMigration\Sql\Index;
use SqlToMigration\Sql\Table;

/**
 * Renders one Table as the body of a Laravel migration file.
 */
final class MigrationWriter
{
    public function __construct(private readonly TypeMap $typeMap = new TypeMap())
    {
    }

    /**
     * @return list<string>
     */
    public function lines(Table $table): array
    {
        $lines = [];
        $incrementing = $this->incrementingColumn($table);

        foreach ($table->columns as $column) {
            $isIncrementingPrimary = $incrementing !== null && $column === $incrementing;

            if (!$isIncrementingPrimary) {
                [, , $note] = $this->typeMap->map($column);
                if ($note !== null) {
                    $table->addNote(sprintf('%s: %s', $column->name, $note));
                }
            }

            $lines[] = '            ' . $this->typeMap->columnLine($column, $isIncrementingPrimary);
        }

        foreach ($this->indexLines($table, $incrementing) as $indexLine) {
            $lines[] = '            ' . $indexLine;
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    public function indexLines(Table $table, ?Column $incrementing = null): array
    {
        $lines = [];

        foreach ($table->indexes as $index) {
            if ($index->type === 'primary') {
                $columns = $index->columnNames();
                if ($incrementing !== null && $columns === [$incrementing->name]) {
                    continue;
                }
                $lines[] = sprintf('$table->primary(%s);', $this->columnArray($columns));
                continue;
            }

            $name = $index->name !== null ? ', ' . TypeMap::literal($index->name) : '';

            $lines[] = match ($index->type) {
                'unique' => sprintf('$table->unique(%s%s);', $this->columnArray($index->columnNames()), $name),
                'fulltext' => sprintf('$table->fullText(%s);', $this->columnArray($index->columnNames())),
                'spatial' => sprintf('$table->spatialIndex(%s%s);', $this->columnArray($index->columnNames()), $name),
                default => sprintf('$table->index(%s%s);', $this->columnArray($index->columnNames()), $name),
            };
        }

        foreach ($table->foreignKeys as $foreignKey) {
            $on = $foreignKey->name !== null ? ', ' . TypeMap::literal($foreignKey->name) : '';
            $line = sprintf(
                '$table->foreign(%s%s)->references(%s)->on(%s)',
                $this->columnArray($foreignKey->columns),
                $on,
                $this->columnArray($foreignKey->referencedColumns),
                TypeMap::literal($foreignKey->referencedTable),
            );

            if ($foreignKey->onDelete !== null) {
                $line .= sprintf('->onDelete(%s)', TypeMap::literal($foreignKey->onDelete));
            }

            if ($foreignKey->onUpdate !== null) {
                $line .= sprintf('->onUpdate(%s)', TypeMap::literal($foreignKey->onUpdate));
            }

            $lines[] = $line . ';';
        }

        return $lines;
    }

    public function render(Table $table): string
    {
        $lines = $this->lines($table);
        $body = implode("\n", $lines);

        $options = [];
        if ($table->engine !== null) {
            $options[] = sprintf('            $table->engine = %s;', TypeMap::literal($table->engine));
        }
        if ($table->charset !== null) {
            $options[] = sprintf('            $table->charset = %s;', TypeMap::literal($table->charset));
        }
        if ($table->collation !== null) {
            $options[] = sprintf('            $table->collation = %s;', TypeMap::literal($table->collation));
        }
        if ($table->comment !== null && $table->comment !== '') {
            $options[] = sprintf('            $table->comment(%s);', TypeMap::literal($table->comment));
        }

        $inner = $options === [] ? $body : $body . "\n\n" . implode("\n", $options);
        $imports = "use Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;";

        if (str_contains($inner, 'DB::raw(')) {
            $imports = "use Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\DB;\nuse Illuminate\\Support\\Facades\\Schema;";
        }

        $summary = $this->summary($table);

        return <<<PHP
<?php

{$imports}

/**
 * {$summary}
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create({$this->quoted($table->name)}, function (Blueprint \$table) {
{$inner}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists({$this->quoted($table->name)});
    }
};

PHP;
    }

    public function fileName(string $timestamp, Table $table): string
    {
        return sprintf('%s_create_%s_table.php', $timestamp, $this->slug($table->name));
    }

    public function slug(string $table): string
    {
        $slug = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', $table));

        return trim($slug, '_') === '' ? 'table' : trim($slug, '_');
    }

    private function summary(Table $table): string
    {
        $parts = [];
        $parts[] = sprintf('Converted from MySQL: table `%s`', $table->name);

        $engine = $table->engine !== null ? ' ' . $table->engine : '';
        $charset = $table->charset !== null ? ', ' . $table->charset : '';
        $parts[] = trim(sprintf('(%s%s).', trim($engine, ' '), $charset), ', ');

        return implode(' ', $parts);
    }

    /**
     * @param list<string> $columns
     */
    private function columnArray(array $columns): string
    {
        if (count($columns) === 1) {
            return TypeMap::literal($columns[0]);
        }

        return '[' . implode(', ', array_map(static fn (string $column): string => TypeMap::literal($column), $columns)) . ']';
    }

    private function quoted(string $value): string
    {
        return TypeMap::literal($value);
    }

    private function incrementingColumn(Table $table): ?Column
    {
        $column = $table->autoIncrementColumn();

        if ($column === null) {
            return null;
        }

        $primary = $table->primaryIndex();

        if ($primary !== null && $primary->columnNames() !== [$column->name]) {
            return null;
        }

        if ($primary === null && !$column->primary) {
            return null;
        }

        return $column;
    }
}

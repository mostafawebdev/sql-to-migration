<?php

declare(strict_types=1);

namespace SqlToMigration\Generate;

use SqlToMigration\Sql\Column;

/**
 * Maps a MySQL column to the Blueprint call that expresses it in Laravel.
 */
final class TypeMap
{
    private const NUMERIC_METHODS = [
        'integer', 'unsignedInteger', 'tinyInteger', 'unsignedTinyInteger',
        'smallInteger', 'unsignedSmallInteger', 'mediumInteger', 'unsignedMediumInteger',
        'bigInteger', 'unsignedBigInteger', 'decimal', 'float', 'double', 'year',
    ];

    /**
     * @return array{0: string, 1: list<string>, 2: string|null} method, PHP arguments, note
     */
    public function map(Column $column): array
    {
        $type = $column->lowerType();
        $first = $column->firstArg();
        $method = 'string';
        $arguments = [];
        $note = null;

        switch ($type) {
            case 'tinyint':
                if ($first === '1' && !$column->unsigned) {
                    $method = 'boolean';
                } else {
                    $method = $column->unsigned ? 'unsignedTinyInteger' : 'tinyInteger';
                }
                break;

            case 'smallint':
                $method = $column->unsigned ? 'unsignedSmallInteger' : 'smallInteger';
                break;

            case 'mediumint':
                $method = $column->unsigned ? 'unsignedMediumInteger' : 'mediumInteger';
                break;

            case 'int':
            case 'integer':
                $method = $column->unsigned ? 'unsignedInteger' : 'integer';
                break;

            case 'bigint':
                $method = $column->unsigned ? 'unsignedBigInteger' : 'bigInteger';
                break;

            case 'varchar':
                $method = 'string';
                $arguments = $first !== null ? [$first] : [];
                break;

            case 'char':
                $method = 'char';
                $arguments = [$first ?? '255'];
                break;

            case 'tinytext':
                $method = 'tinyText';
                break;

            case 'text':
                $method = 'text';
                break;

            case 'mediumtext':
                $method = 'mediumText';
                break;

            case 'longtext':
                $method = 'longText';
                break;

            case 'decimal':
            case 'numeric':
                $method = 'decimal';
                $arguments = [$column->args[0] ?? '8', $column->args[1] ?? '2'];
                break;

            case 'float':
                $method = 'float';
                break;

            case 'double':
            case 'real':
                $method = 'double';
                break;

            case 'bit':
                if ($first === '1') {
                    $method = 'boolean';
                } else {
                    $method = 'string';
                    $arguments = [$first ?? '8'];
                    $note = 'A BIT column wider than one bit became a string.';
                }
                break;

            case 'date':
                $method = 'date';
                break;

            case 'datetime':
                $method = 'dateTime';
                break;

            case 'timestamp':
                $method = 'timestamp';
                break;

            case 'time':
                $method = 'time';
                break;

            case 'year':
                $method = 'year';
                break;

            case 'json':
                $method = 'json';
                break;

            case 'jsonb':
                $method = 'jsonb';
                break;

            case 'enum':
                $method = 'enum';
                $arguments = [$this->stringList($column->args)];
                break;

            case 'set':
                $method = 'string';
                $arguments = ['255'];
                $note = 'A SET column became a string: Laravel has no set() column.';
                break;

            case 'binary':
            case 'varbinary':
            case 'blob':
            case 'tinyblob':
            case 'mediumblob':
            case 'longblob':
                $method = 'binary';
                $note = sprintf('A %s column became binary(): Laravel does not split binary types.', strtoupper($type));
                break;

            case 'point':
            case 'linestring':
            case 'polygon':
            case 'geometry':
            case 'multipoint':
            case 'multilinestring':
            case 'multipolygon':
            case 'geometrycollection':
                $method = 'geometry';
                $note = sprintf('A spatial %s column became geometry().', strtoupper($type));
                break;

            default:
                $method = 'string';
                $arguments = ['255'];
                $note = sprintf('Type %s has no direct Laravel equivalent; string(255) was used instead.', strtoupper($type));
                break;
        }

        return [$method, $arguments, $note];
    }

    /**
     * Renders the whole `$table->...;` line for a column.
     */
    public function columnLine(Column $column, bool $isIncrementingPrimary): string
    {
        $name = self::literal($column->name);

        if ($isIncrementingPrimary) {
            $type = $column->lowerType();

            if ($type === 'bigint' && $column->name === 'id') {
                return '$table->id();';
            }

            $increments = match ($type) {
                'bigint' => 'bigIncrements',
                'smallint' => 'smallIncrements',
                'tinyint' => 'tinyIncrements',
                'mediumint' => 'mediumIncrements',
                default => 'increments',
            };

            return sprintf('$table->%s(%s);', $increments, $name);
        }

        [$method, $arguments, $note] = $this->map($column);
        $argumentList = array_merge([$name], array_map(
            static function (string $argument): string {
                if (str_starts_with($argument, '[') || ctype_digit($argument)) {
                    return $argument;
                }

                return self::literal($argument);
            },
            $arguments,
        ));

        $line = sprintf('$table->%s(%s)', $method, implode(', ', $argumentList));

        if ($column->nullable) {
            $line .= '->nullable()';
        }

        if ($column->hasDefault) {
            $line .= $this->defaultModifier($column, $method);
        }

        if ($column->onUpdate === 'CURRENT_TIMESTAMP') {
            $line .= '->useCurrentOnUpdate()';
        }

        if ($column->autoIncrement) {
            $line .= '->autoIncrement()';
        }

        if ($column->unique) {
            $line .= '->unique()';
        }

        if ($column->comment !== null && $column->comment !== '') {
            $line .= sprintf('->comment(%s)', self::literal($column->comment));
        }

        return $line . ';';
    }

    private function defaultModifier(Column $column, string $method): string
    {
        if ($column->defaultIsExpression) {
            $expression = (string) $column->default;

            if (strtoupper($expression) === 'CURRENT_TIMESTAMP') {
                return '->useCurrent()';
            }

            return sprintf('->default(DB::raw(%s))', self::literal($expression));
        }

        if ($method === 'boolean') {
            $value = $column->default;
            $truthy = in_array($value, [1, '1', true, 'true', 'TRUE'], true);

            return $truthy ? '->default(true)' : '->default(false)';
        }

        if (is_int($column->default) || is_float($column->default)) {
            return sprintf('->default(%s)', var_export($column->default, true));
        }

        if (is_string($column->default) && is_numeric($column->default) && in_array($method, self::NUMERIC_METHODS, true)) {
            return sprintf('->default(%s)', var_export($column->default + 0, true));
        }

        return sprintf('->default(%s)', self::literal((string) $column->default));
    }

    /**
     * @param list<string> $values
     */
    private function stringList(array $values): string
    {
        return '[' . implode(', ', array_map(static fn (string $value): string => self::literal($value), $values)) . ']';
    }

    public static function literal(string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }
}

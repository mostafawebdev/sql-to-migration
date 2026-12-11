<?php

declare(strict_types=1);

namespace SqlToMigration\Sql;

/**
 * Splits a .sql dump into statements without tripping over semicolons that sit
 * inside strings, backticked identifiers or comments.
 */
final class StatementSplitter
{
    /**
     * @return list<string>
     */
    public static function split(string $sql): array
    {
        $statements = [];
        $current = '';
        $length = strlen($sql);
        $i = 0;

        while ($i < $length) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($char === '-' && $next === '-' && (($sql[$i + 2] ?? '') === '-' || ctype_space($sql[$i + 2] ?? ' '))) {
                $newline = strpos($sql, "\n", $i);
                $i = $newline === false ? $length : $newline + 1;
                $current .= ' ';
                continue;
            }

            if ($char === '#') {
                $newline = strpos($sql, "\n", $i);
                $i = $newline === false ? $length : $newline + 1;
                $current .= ' ';
                continue;
            }

            if ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;
                $current .= ' ';
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $start = $i;
                [, $i] = self::readQuoted($sql, $i);
                $current .= substr($sql, $start, $i - $start);
                continue;
            }

            if ($char === ';') {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $current = '';
                $i++;
                continue;
            }

            $current .= $char;
            $i++;
        }

        $trimmed = trim($current);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return array_values(array_filter(
            $statements,
            static fn (string $statement): bool => !preg_match('/^DELIMITER\b/i', $statement),
        ));
    }

    /**
     * Reads one quoted token and returns [decoded value, position after the closing quote].
     *
     * @return array{0: string, 1: int}
     */
    public static function readQuoted(string $text, int $start): array
    {
        $quote = $text[$start];
        $length = strlen($text);
        $value = '';
        $i = $start + 1;

        while ($i < $length) {
            $char = $text[$i];

            if ($char === '\\' && $quote !== '`' && $i + 1 < $length) {
                $escaped = $text[$i + 1];
                $value .= match ($escaped) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    '0' => "\0",
                    default => $escaped,
                };
                $i += 2;
                continue;
            }

            if ($char === $quote) {
                if (($text[$i + 1] ?? '') === $quote) {
                    $value .= $quote;
                    $i += 2;
                    continue;
                }
                $i++;
                break;
            }

            $value .= $char;
            $i++;
        }

        return [$value, $i];
    }
}

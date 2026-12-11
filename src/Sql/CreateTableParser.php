<?php

declare(strict_types=1);

namespace SqlToMigration\Sql;

/**
 * Parses one CREATE TABLE statement into a Table. Everything else in a dump is
 * ignored on purpose: this tool converts structure, not data.
 */
final class CreateTableParser
{
    public function parse(string $statement): ?Table
    {
        $sql = trim($statement);

        if ($sql === '' || preg_match('/^CREATE\s+(?:TEMPORARY\s+)?TABLE\b/i', $sql) !== 1) {
            return null;
        }

        preg_match('/^CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?/i', $sql, $match);
        $rest = ltrim(substr($sql, strlen($match[0])));

        if ($rest === '') {
            return null;
        }

        if ($rest[0] === '`') {
            [$name, $position] = StatementSplitter::readQuoted($rest, 0);
            $rest = substr($rest, $position);
        } elseif (preg_match('/^([\w$.]+)/', $rest, $nameMatch) === 1) {
            $name = $nameMatch[1];
            $rest = substr($rest, strlen($nameMatch[1]));
        } else {
            return null;
        }

        $rest = ltrim($rest);

        // `shop`.`orders`: keep the table, drop the schema.
        if ($rest !== '' && $rest[0] === '.') {
            $rest = ltrim(substr($rest, 1));

            if ($rest !== '' && $rest[0] === '`') {
                [$name, $position] = StatementSplitter::readQuoted($rest, 0);
                $rest = substr($rest, $position);
            } elseif (preg_match('/^([\w$]+)/', $rest, $qualifiedMatch) === 1) {
                $name = $qualifiedMatch[1];
                $rest = substr($rest, strlen($qualifiedMatch[1]));
            }
        }

        $rest = ltrim($rest);

        // CREATE TABLE ... LIKE other / AS SELECT carries no column definitions.
        if ($rest === '' || $rest[0] !== '(') {
            return null;
        }

        [$body, $position] = $this->readBalanced($rest, 0);
        $tail = substr($rest, $position);

        $table = new Table($this->cleanIdentifier($name));

        foreach ($this->splitTopLevel($body) as $definition) {
            $definition = trim($definition);
            if ($definition === '') {
                continue;
            }

            if ($this->isKeyDefinition($definition)) {
                $this->readKeyDefinition($definition, $table);
                continue;
            }

            $table->columns[] = $this->parseColumn($definition);
        }

        $this->readOptions($tail, $table);

        if ($table->columns === []) {
            return null;
        }

        return $table;
    }

    private function isKeyDefinition(string $definition): bool
    {
        return preg_match(
            '/^(?:CONSTRAINT\b|PRIMARY\s+KEY\b|UNIQUE\b|KEY\b|INDEX\b|FULLTEXT\b|SPATIAL\b|FOREIGN\s+KEY\b|CHECK\b)/i',
            $definition,
        ) === 1;
    }

    private function readKeyDefinition(string $definition, Table $table): void
    {
        $rest = trim($definition);

        if (preg_match('/^CONSTRAINT\s+(?:`[^`]+`|[\w$]+)\s+/i', $rest, $constraintMatch) === 1) {
            $rest = ltrim(substr($rest, strlen($constraintMatch[0])));
        }

        if (preg_match('/^CHECK\b/i', $rest) === 1) {
            $table->addNote('A CHECK constraint was skipped: Laravel migrations do not carry one.');

            return;
        }

        $foreignKey = $this->parseForeignKey($definition);
        if ($foreignKey !== null) {
            $table->foreignKeys[] = $foreignKey;

            return;
        }

        $index = $this->parseIndex($definition);
        if ($index === null) {
            return;
        }

        if ($index->hasPrefixLengths()) {
            $table->addNote(sprintf(
                'Index on %s used a prefix length, which Laravel cannot express; the full column is indexed instead.',
                implode(', ', $index->columnNames()),
            ));
        }

        $table->indexes[] = $index;
    }

    private function parseColumn(string $definition): Column
    {
        $length = strlen($definition);
        $i = 0;

        if ($definition[0] === '`') {
            [$name, $i] = StatementSplitter::readQuoted($definition, 0);
        } else {
            $name = '';
            while ($i < $length && !ctype_space($definition[$i])) {
                $name .= $definition[$i];
                $i++;
            }
        }

        while ($i < $length && ctype_space($definition[$i])) {
            $i++;
        }

        $type = '';
        while ($i < $length && (ctype_alpha($definition[$i]) || $definition[$i] === '_')) {
            $type .= $definition[$i];
            $i++;
        }

        if (strtolower($type) === 'double' && preg_match('/^\s+precision/i', substr($definition, $i), $precisionMatch) === 1) {
            $i += strlen($precisionMatch[0]);
        }

        $args = [];
        while ($i < $length && ctype_space($definition[$i])) {
            $i++;
        }

        if ($i < $length && $definition[$i] === '(') {
            [$inner, $i] = $this->readBalanced($definition, $i);
            foreach ($this->splitTopLevel($inner) as $arg) {
                $args[] = trim($arg, " \t\n\r'\"");
            }
        }

        $column = new Column($this->cleanIdentifier($name), $type, $args);
        $this->readAttributes(substr($definition, $i), $column);

        return $column;
    }

    private function readAttributes(string $attributes, Column $column): void
    {
        $tokens = $this->tokenize($attributes);
        $count = count($tokens);

        for ($k = 0; $k < $count; $k++) {
            $token = $tokens[$k];

            if ($token['type'] !== 'word') {
                continue;
            }

            $word = strtoupper($token['value']);
            $nextWord = isset($tokens[$k + 1]) && $tokens[$k + 1]['type'] === 'word'
                ? strtoupper($tokens[$k + 1]['value'])
                : '';
            $nextToken = $tokens[$k + 1] ?? null;

            switch ($word) {
                case 'UNSIGNED':
                    $column->unsigned = true;
                    break;

                case 'NOT':
                    if ($nextWord === 'NULL') {
                        $column->nullable = false;
                        $k++;
                    }
                    break;

                case 'NULL':
                    $column->nullable = true;
                    break;

                case 'DEFAULT':
                    $this->readDefault($tokens, $k, $column);
                    break;

                case 'AUTO_INCREMENT':
                    $column->autoIncrement = true;
                    break;

                case 'PRIMARY':
                    if ($nextWord === 'KEY') {
                        $column->primary = true;
                        $k++;
                    }
                    break;

                case 'KEY':
                    $column->primary = true;
                    break;

                case 'UNIQUE':
                    $column->unique = true;
                    if ($nextWord === 'KEY') {
                        $k++;
                    }
                    break;

                case 'COMMENT':
                    if ($nextToken !== null && $nextToken['type'] === 'string') {
                        $column->comment = $nextToken['value'];
                        $k++;
                    }
                    break;

                case 'CHARACTER':
                    if ($nextWord === 'SET' && isset($tokens[$k + 2])) {
                        $column->charset = $tokens[$k + 2]['value'];
                        $k += 2;
                    }
                    break;

                case 'CHARSET':
                    if ($nextToken !== null && $nextToken['type'] === 'word') {
                        $column->charset = $nextToken['value'];
                        $k++;
                    }
                    break;

                case 'COLLATE':
                    if ($nextToken !== null && $nextToken['type'] === 'word') {
                        $column->collation = $nextToken['value'];
                        $k++;
                    }
                    break;

                case 'ON':
                    if ($nextWord === 'UPDATE' && isset($tokens[$k + 2])) {
                        $column->onUpdate = strtoupper($tokens[$k + 2]['value']);
                        $k += 2;
                        if (isset($tokens[$k + 1]) && $tokens[$k + 1]['type'] === 'paren') {
                            $k++;
                        }
                    }
                    break;

                case 'GENERATED':
                    $column->generated = true;
                    break;

                case 'AS':
                    if ($nextToken !== null && $nextToken['type'] === 'paren') {
                        $column->generated = true;
                        $k++;
                    }
                    break;

                default:
                    break;
            }
        }
    }

    /**
     * @param list<array{type: string, value: string}> $tokens
     */
    private function readDefault(array $tokens, int &$k, Column $column): void
    {
        $next = $tokens[$k + 1] ?? null;

        if ($next === null) {
            return;
        }

        $column->hasDefault = true;

        if ($next['type'] === 'string') {
            $column->default = $next['value'];
            $k++;
            return;
        }

        if ($next['type'] === 'number') {
            $column->default = str_contains($next['value'], '.') ? (float) $next['value'] : (int) $next['value'];
            $k++;
            return;
        }

        if ($next['type'] === 'paren') {
            $column->default = $next['value'];
            $column->defaultIsExpression = true;
            $k++;
            return;
        }

        $value = strtoupper($next['value']);

        if ($value === 'NULL') {
            $column->hasDefault = false;
            $column->default = null;
            $column->nullable = true;
            $k++;
            return;
        }

        // b'0' and x'1f' arrive as a word plus a string.
        $following = $tokens[$k + 2] ?? null;
        if (in_array($value, ['B', 'X'], true) && $following !== null && $following['type'] === 'string') {
            $column->default = $value === 'B' ? (int) bindec($following['value']) : $following['value'];
            $k += 2;
            return;
        }

        $column->default = $next['value'];
        $column->defaultIsExpression = true;
        $k++;
    }

    private function parseIndex(string $definition): ?Index
    {
        $rest = trim($definition);
        $type = null;

        foreach ([
            'primary' => '/^PRIMARY\s+KEY\b/i',
            'unique' => '/^UNIQUE\s+(?:KEY|INDEX)\b/i',
            'fulltext' => '/^FULLTEXT\s+(?:KEY|INDEX)\b/i',
            'spatial' => '/^SPATIAL\s+(?:KEY|INDEX)\b/i',
            'index' => '/^(?:KEY|INDEX)\b/i',
        ] as $candidate => $pattern) {
            if (preg_match($pattern, $rest, $match) === 1) {
                $type = $candidate;
                $rest = ltrim(substr($rest, strlen($match[0])));
                break;
            }
        }

        if ($type === null && preg_match('/^UNIQUE\b/i', $rest, $match) === 1) {
            $type = 'unique';
            $rest = ltrim(substr($rest, strlen($match[0])));
        }

        if ($type === null) {
            return null;
        }

        $name = null;
        if ($rest !== '' && $rest[0] !== '(') {
            if ($rest[0] === '`') {
                [$name, $position] = StatementSplitter::readQuoted($rest, 0);
                $rest = ltrim(substr($rest, $position));
            } else {
                $parts = preg_split('/\s+/', $rest, 2);
                $name = $parts[0] ?? null;
                $rest = ltrim($parts[1] ?? '');
            }
        }

        if ($rest === '' || $rest[0] !== '(') {
            return null;
        }

        [$inner] = $this->readBalanced($rest, 0);
        $columns = [];

        foreach ($this->splitTopLevel($inner) as $part) {
            if (preg_match('/^(?:`([^`]+)`|([\w$]+))\s*(?:\(\s*(\d+)\s*\))?/', trim($part), $columnMatch, PREG_UNMATCHED_AS_NULL) !== 1) {
                continue;
            }
            $columns[] = [
                'name' => $this->cleanIdentifier(($columnMatch[1] ?? '') !== '' ? $columnMatch[1] : (string) $columnMatch[2]),
                'length' => isset($columnMatch[3]) && $columnMatch[3] !== null ? (int) $columnMatch[3] : null,
            ];
        }

        if ($columns === []) {
            return null;
        }

        return new Index($type, $columns, $name !== null ? $this->cleanIdentifier($name) : null);
    }

    private function parseForeignKey(string $definition): ?ForeignKey
    {
        $rest = trim($definition);
        $name = null;

        if (preg_match('/^CONSTRAINT\s+(?:`([^`]+)`|([\w$]+))\s+/i', $rest, $match, PREG_UNMATCHED_AS_NULL) === 1) {
            $name = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? null);
            $rest = ltrim(substr($rest, strlen($match[0])));
        }

        if (preg_match('/^FOREIGN\s+KEY\s*/i', $rest, $match) !== 1) {
            return null;
        }

        $rest = ltrim(substr($rest, strlen($match[0])));

        if ($rest === '' || $rest[0] !== '(') {
            return null;
        }

        [$columnsInner, $position] = $this->readBalanced($rest, 0);
        $columns = $this->identifierList($columnsInner);
        $rest = ltrim(substr($rest, $position));

        if (preg_match('/^REFERENCES\s+(?:`([^`]+)`|([\w$.]+))\s*/i', $rest, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        $referencedTable = $this->cleanIdentifier(($match[1] ?? '') !== '' ? $match[1] : (string) $match[2]);
        $rest = ltrim(substr($rest, strlen($match[0])));

        $referencedColumns = [];
        if ($rest !== '' && $rest[0] === '(') {
            [$referencedInner, $position] = $this->readBalanced($rest, 0);
            $referencedColumns = $this->identifierList($referencedInner);
            $rest = ltrim(substr($rest, $position));
        }

        $onDelete = null;
        $onUpdate = null;

        if (preg_match_all('/ON\s+(DELETE|UPDATE)\s+(RESTRICT|CASCADE|SET\s+NULL|NO\s+ACTION|SET\s+DEFAULT)/i', $rest, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $action = strtolower((string) preg_replace('/\s+/', ' ', $match[2]));
                if (strtoupper($match[1]) === 'DELETE') {
                    $onDelete = $action;
                } else {
                    $onUpdate = $action;
                }
            }
        }

        if ($columns === []) {
            return null;
        }

        return new ForeignKey(
            $columns,
            $referencedTable,
            $referencedColumns,
            $onDelete,
            $onUpdate,
            $name !== null ? $this->cleanIdentifier($name) : null,
        );
    }

    private function readOptions(string $tail, Table $table): void
    {
        if (preg_match('/\bENGINE\s*=\s*(\w+)/i', $tail, $match) === 1) {
            $table->engine = $match[1];
        }

        if (preg_match('/(?:DEFAULT\s+)?(?:CHARSET|CHARACTER\s+SET)\s*=?\s*(\w+)/i', $tail, $match) === 1) {
            $table->charset = $match[1];
        }

        if (preg_match('/\bCOLLATE\s*=?\s*(\w+)/i', $tail, $match) === 1) {
            $table->collation = $match[1];
        }

        if (preg_match("/\bCOMMENT\s*=\s*'((?:[^'\\\\]|\\\\.)*)'/", $tail, $match) === 1) {
            $table->comment = stripcslashes($match[1]);
        }

        if (preg_match('/\bROW_FORMAT\s*=/i', $tail) === 1) {
            $table->addNote('Row format was ignored: Laravel sets it at the connection level.');
        }
    }

    /**
     * @return list<string>
     */
    private function identifierList(string $inner): array
    {
        $names = [];
        foreach ($this->splitTopLevel($inner) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^(?:`([^`]+)`|([\w$]+))/', $part, $match, PREG_UNMATCHED_AS_NULL) === 1) {
                $names[] = $this->cleanIdentifier(($match[1] ?? '') !== '' ? $match[1] : (string) $match[2]);
            }
        }

        return $names;
    }

    /**
     * @return list<array{type: string, value: string}>
     */
    private function tokenize(string $text): array
    {
        $tokens = [];
        $length = strlen($text);
        $i = 0;

        while ($i < $length) {
            $char = $text[$i];

            if (ctype_space($char) || $char === ',') {
                $i++;
                continue;
            }

            if ($char === '(') {
                [$inner, $i] = $this->readBalanced($text, $i);
                $tokens[] = ['type' => 'paren', 'value' => $inner];
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                [$value, $i] = StatementSplitter::readQuoted($text, $i);
                $tokens[] = ['type' => $char === '`' ? 'word' : 'string', 'value' => $value];
                continue;
            }

            $start = $i;
            while (
                $i < $length
                && !ctype_space($text[$i])
                && $text[$i] !== ','
                && $text[$i] !== '('
                && $text[$i] !== "'"
                && $text[$i] !== '"'
            ) {
                $i++;
            }
            $word = substr($text, $start, $i - $start);
            $tokens[] = ['type' => is_numeric($word) ? 'number' : 'word', 'value' => $word];
        }

        return $tokens;
    }

    /**
     * Returns the text inside a pair of brackets plus the position after them.
     *
     * @return array{0: string, 1: int}
     */
    private function readBalanced(string $text, int $openPosition): array
    {
        $depth = 0;
        $length = strlen($text);
        $inner = '';
        $i = $openPosition;

        while ($i < $length) {
            $char = $text[$i];

            if ($char === "'" || $char === '"' || $char === '`') {
                $start = $i;
                [, $i] = StatementSplitter::readQuoted($text, $i);
                $inner .= substr($text, $start, $i - $start);
                continue;
            }

            if ($char === '(') {
                $depth++;
                if ($depth > 1) {
                    $inner .= $char;
                }
                $i++;
                continue;
            }

            if ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    return [$inner, $i + 1];
                }
                $inner .= $char;
                $i++;
                continue;
            }

            $inner .= $char;
            $i++;
        }

        return [$inner, $length];
    }

    /**
     * @return list<string>
     */
    private function splitTopLevel(string $text, string $delimiter = ','): array
    {
        $parts = [];
        $depth = 0;
        $length = strlen($text);
        $current = '';
        $i = 0;

        while ($i < $length) {
            $char = $text[$i];

            if ($char === "'" || $char === '"' || $char === '`') {
                $start = $i;
                [, $i] = StatementSplitter::readQuoted($text, $i);
                $current .= substr($text, $start, $i - $start);
                continue;
            }

            if ($char === '(') {
                $depth++;
                $current .= $char;
                $i++;
                continue;
            }

            if ($char === ')') {
                $depth--;
                $current .= $char;
                $i++;
                continue;
            }

            if ($char === $delimiter && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                $i++;
                continue;
            }

            $current .= $char;
            $i++;
        }

        if (trim($current) !== '') {
            $parts[] = trim($current);
        }

        return $parts;
    }

    private function cleanIdentifier(string $identifier): string
    {
        $identifier = trim($identifier, " `");

        if (str_contains($identifier, '.')) {
            $parts = explode('.', $identifier);
            $identifier = trim((string) end($parts), ' `');
        }

        return $identifier;
    }
}

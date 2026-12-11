<?php

declare(strict_types=1);

namespace SqlToMigration\Tests;

use PHPUnit\Framework\TestCase;
use SqlToMigration\Sql\StatementSplitter;

final class StatementSplitterTest extends TestCase
{
    public function test_splits_on_semicolons(): void
    {
        $statements = StatementSplitter::split('SELECT 1; SELECT 2;');

        self::assertCount(2, $statements);
        self::assertSame('SELECT 1', $statements[0]);
    }

    public function test_keeps_a_semicolon_inside_a_string(): void
    {
        $statements = StatementSplitter::split("INSERT INTO t VALUES ('a;b'); SELECT 2;");

        self::assertCount(2, $statements);
        self::assertStringContainsString("'a;b'", $statements[0]);
    }

    public function test_keeps_a_semicolon_inside_a_backticked_name(): void
    {
        $statements = StatementSplitter::split("CREATE TABLE `weird;name` (id int);");

        self::assertCount(1, $statements);
        self::assertStringContainsString('`weird;name`', $statements[0]);
    }

    public function test_strips_line_comments(): void
    {
        $statements = StatementSplitter::split("-- a comment; with a semicolon\nSELECT 1;");

        self::assertCount(1, $statements);
        self::assertStringNotContainsString('comment', $statements[0]);
    }

    public function test_strips_hash_comments(): void
    {
        $statements = StatementSplitter::split("# note\nSELECT 1;");

        self::assertSame(['SELECT 1'], $statements);
    }

    public function test_strips_block_comments(): void
    {
        $statements = StatementSplitter::split("/* a; block */ SELECT 1;");

        self::assertCount(1, $statements);
        self::assertStringNotContainsString('block', $statements[0]);
    }

    public function test_keeps_the_last_statement_without_a_semicolon(): void
    {
        $statements = StatementSplitter::split('SELECT 1; SELECT 2');

        self::assertSame(['SELECT 1', 'SELECT 2'], $statements);
    }

    public function test_drops_delimiter_lines_from_mysqldump_output(): void
    {
        $statements = StatementSplitter::split("DELIMITER ;;\nSELECT 1;;\nDELIMITER ;");

        self::assertCount(1, $statements);
    }

    public function test_reads_doubled_quotes_inside_a_string(): void
    {
        [$value] = StatementSplitter::readQuoted("'it''s'", 0);

        self::assertSame("it's", $value);
    }
}

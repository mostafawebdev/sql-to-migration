<?php

declare(strict_types=1);

namespace SqlToMigration\Tests;

use PHPUnit\Framework\TestCase;
use SqlToMigration\Sql\CreateTableParser;

final class ParserTest extends TestCase
{
    private CreateTableParser $parser;

    protected function setUp(): void
    {
        $this->parser = new CreateTableParser();
    }

    public function test_reads_the_table_name_and_columns(): void
    {
        $table = $this->parser->parse('CREATE TABLE `users` (`id` bigint unsigned NOT NULL, `email` varchar(191) NOT NULL)');

        self::assertNotNull($table);
        self::assertSame('users', $table->name);
        self::assertCount(2, $table->columns);
        self::assertSame('bigint', $table->columns[0]->type);
        self::assertTrue($table->columns[0]->unsigned);
        self::assertSame(['191'], $table->columns[1]->args);
    }

    public function test_accepts_bare_names_and_if_not_exists(): void
    {
        $table = $this->parser->parse('CREATE TABLE IF NOT EXISTS users (id int)');

        self::assertNotNull($table);
        self::assertSame('users', $table->name);
        self::assertSame('id', $table->columns[0]->name);
    }

    public function test_drops_the_database_prefix(): void
    {
        $table = $this->parser->parse('CREATE TABLE `shop`.`orders` (`id` int)');

        self::assertSame('orders', $table->name);
    }

    public function test_a_column_without_not_null_is_nullable(): void
    {
        $table = $this->parser->parse('CREATE TABLE t (a varchar(10), b varchar(10) NOT NULL)');

        self::assertTrue($table->columns[0]->nullable);
        self::assertFalse($table->columns[1]->nullable);
    }

    public function test_reads_defaults_of_every_kind(): void
    {
        $table = $this->parser->parse(
            "CREATE TABLE t (a int NOT NULL DEFAULT '0', b varchar(5) DEFAULT 'x', c datetime DEFAULT CURRENT_TIMESTAMP, d int DEFAULT NULL, e decimal(5,2) DEFAULT 1.5)"
        );

        self::assertSame('0', $table->columns[0]->default);
        self::assertSame('x', $table->columns[1]->default);
        self::assertSame('CURRENT_TIMESTAMP', $table->columns[2]->default);
        self::assertTrue($table->columns[2]->defaultIsExpression);
        self::assertFalse($table->columns[3]->hasDefault);
        self::assertTrue($table->columns[3]->nullable);
        self::assertSame(1.5, $table->columns[4]->default);
    }

    public function test_reads_a_bit_default(): void
    {
        $table = $this->parser->parse("CREATE TABLE t (flag bit(1) NOT NULL DEFAULT b'0')");

        self::assertSame(0, $table->columns[0]->default);
        self::assertFalse($table->columns[0]->defaultIsExpression);
    }

    public function test_reads_enum_values_with_commas(): void
    {
        $table = $this->parser->parse("CREATE TABLE t (state enum('new','in progress, later','done') NOT NULL)");

        self::assertSame(['new', 'in progress, later', 'done'], $table->columns[0]->args);
    }

    public function test_reads_column_comments_and_collation(): void
    {
        $table = $this->parser->parse("CREATE TABLE t (a varchar(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin COMMENT 'It''s a note')");

        self::assertSame('utf8mb4', $table->columns[0]->charset);
        self::assertSame('utf8mb4_bin', $table->columns[0]->collation);
        self::assertSame("It's a note", $table->columns[0]->comment);
    }

    public function test_reads_auto_increment_and_an_inline_primary_key(): void
    {
        $table = $this->parser->parse('CREATE TABLE t (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY)');

        self::assertTrue($table->columns[0]->autoIncrement);
        self::assertTrue($table->columns[0]->primary);
    }

    public function test_reads_indexes_with_names_and_columns(): void
    {
        $sql = <<<'SQL'
        CREATE TABLE t (
            a int,
            b varchar(10),
            PRIMARY KEY (a),
            UNIQUE KEY `t_b_unique` (b),
            KEY `t_ab_index` (a, b),
            FULLTEXT KEY `t_b_fulltext` (b)
        )
        SQL;

        $table = $this->parser->parse($sql);

        self::assertCount(4, $table->indexes);
        self::assertSame('primary', $table->indexes[0]->type);
        self::assertSame(['a'], $table->indexes[0]->columnNames());
        self::assertSame('unique', $table->indexes[1]->type);
        self::assertSame('t_b_unique', $table->indexes[1]->name);
        self::assertSame(['a', 'b'], $table->indexes[2]->columnNames());
        self::assertSame('fulltext', $table->indexes[3]->type);
    }

    public function test_flags_prefix_lengths_on_an_index(): void
    {
        $table = $this->parser->parse('CREATE TABLE t (a varchar(64), KEY `t_a_prefix` (a(16)))');

        self::assertTrue($table->indexes[0]->hasPrefixLengths());
        self::assertSame(16, $table->indexes[0]->columns[0]['length']);
        self::assertNotEmpty($table->notes);
    }

    public function test_reads_a_foreign_key_with_actions(): void
    {
        $sql = <<<'SQL'
        CREATE TABLE t (
            user_id bigint unsigned NOT NULL,
            CONSTRAINT `t_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE SET NULL
        )
        SQL;

        $table = $this->parser->parse($sql);
        $foreignKey = $table->foreignKeys[0];

        self::assertSame(['user_id'], $foreignKey->columns);
        self::assertSame('users', $foreignKey->referencedTable);
        self::assertSame(['id'], $foreignKey->referencedColumns);
        self::assertSame('cascade', $foreignKey->onDelete);
        self::assertSame('set null', $foreignKey->onUpdate);
        self::assertSame('t_user_id_foreign', $foreignKey->name);
    }

    public function test_reads_a_composite_foreign_key_without_a_name(): void
    {
        $sql = <<<'SQL'
        CREATE TABLE t (
            a bigint unsigned NOT NULL,
            b bigint unsigned NOT NULL,
            FOREIGN KEY (a, b) REFERENCES other (x, y)
        )
        SQL;

        $foreignKey = $this->parser->parse($sql)->foreignKeys[0];

        self::assertSame(['a', 'b'], $foreignKey->columns);
        self::assertSame(['x', 'y'], $foreignKey->referencedColumns);
        self::assertNull($foreignKey->name);
    }

    public function test_reads_table_options(): void
    {
        $sql = "CREATE TABLE t (id int) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Orders, archived nightly'";

        $table = $this->parser->parse($sql);

        self::assertSame('InnoDB', $table->engine);
        self::assertSame('utf8mb4', $table->charset);
        self::assertSame('utf8mb4_unicode_ci', $table->collation);
        self::assertSame('Orders, archived nightly', $table->comment);
    }

    public function test_skips_a_check_constraint_with_a_note(): void
    {
        $table = $this->parser->parse('CREATE TABLE t (a int, CONSTRAINT `t_a_check` CHECK (a > 0))');

        self::assertCount(1, $table->columns);
        self::assertStringContainsString('CHECK', $table->notes[0]);
    }

    public function test_ignores_a_column_type_with_a_space(): void
    {
        $table = $this->parser->parse('CREATE TABLE t (a double precision DEFAULT NULL)');

        self::assertSame('double', $table->columns[0]->type);
    }

    public function test_returns_null_for_other_statements(): void
    {
        self::assertNull($this->parser->parse('INSERT INTO t VALUES (1)'));
        self::assertNull($this->parser->parse('DROP TABLE t'));
        self::assertNull($this->parser->parse(''));
    }

    public function test_returns_null_for_create_table_like(): void
    {
        self::assertNull($this->parser->parse('CREATE TABLE t LIKE other'));
    }

    public function test_returns_null_for_create_table_as_select(): void
    {
        self::assertNull($this->parser->parse('CREATE TABLE t AS SELECT * FROM other'));
    }

    public function test_survives_a_comment_inside_the_definition(): void
    {
        $sql = "CREATE TABLE t (\n  a int, -- the counter\n  b varchar(4) DEFAULT 'x,y'\n)";

        $table = $this->parser->parse($sql);

        self::assertCount(2, $table->columns);
        self::assertSame('x,y', $table->columns[1]->default);
    }
}

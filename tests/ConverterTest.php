<?php

declare(strict_types=1);

namespace SqlToMigration\Tests;

use PHPUnit\Framework\TestCase;
use SqlToMigration\Generate\SchemaConverter;

final class ConverterTest extends TestCase
{
    private SchemaConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new SchemaConverter();
    }

    public function test_creates_tables_after_the_tables_they_point_at(): void
    {
        $sql = <<<'SQL'
        CREATE TABLE `orders` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT,
            `user_id` bigint unsigned NOT NULL,
            PRIMARY KEY (`id`),
            CONSTRAINT `orders_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        );
        CREATE TABLE `users` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT,
            PRIMARY KEY (`id`)
        );
        SQL;

        self::assertSame(['users', 'orders'], $this->converter->convert($sql, '2026_01_01_000000')->tableNames());
    }

    public function test_a_self_referencing_foreign_key_does_not_block_ordering(): void
    {
        $sql = <<<'SQL'
        CREATE TABLE `categories` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `parent_id` int unsigned DEFAULT NULL,
            PRIMARY KEY (`id`),
            CONSTRAINT `categories_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `categories` (`id`)
        );
        SQL;

        $result = $this->converter->convert($sql);

        self::assertSame(['categories'], $result->tableNames());
        self::assertSame([], $result->warnings);
    }

    public function test_warns_when_a_foreign_key_points_outside_the_dump(): void
    {
        $sql = <<<'SQL'
        CREATE TABLE `orders` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT,
            `user_id` bigint unsigned NOT NULL,
            PRIMARY KEY (`id`),
            CONSTRAINT `orders_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        );
        SQL;

        $result = $this->converter->convert($sql);

        self::assertStringContainsString('not in this dump', implode(' ', $result->warnings));
    }

    public function test_warns_about_a_loop_and_keeps_dump_order(): void
    {
        $sql = <<<'SQL'
        CREATE TABLE `a` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT,
            `b_id` bigint unsigned DEFAULT NULL,
            PRIMARY KEY (`id`),
            CONSTRAINT `a_b_foreign` FOREIGN KEY (`b_id`) REFERENCES `b` (`id`)
        );
        CREATE TABLE `b` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT,
            `a_id` bigint unsigned DEFAULT NULL,
            PRIMARY KEY (`id`),
            CONSTRAINT `b_a_foreign` FOREIGN KEY (`a_id`) REFERENCES `a` (`id`)
        );
        SQL;

        $result = $this->converter->convert($sql);

        self::assertSame(['a', 'b'], $result->tableNames());
        self::assertStringContainsString('loop', implode(' ', $result->warnings));
    }

    public function test_timestamps_step_by_one_second_so_the_order_holds(): void
    {
        $result = $this->converter->convert('CREATE TABLE a (id int); CREATE TABLE b (id int); CREATE TABLE c (id int);', '2026_01_01_000000');

        self::assertSame('2026_01_01_000000_create_a_table.php', $result->migrations[0]['filename']);
        self::assertSame('2026_01_01_000001_create_b_table.php', $result->migrations[1]['filename']);
        self::assertSame('2026_01_01_000002_create_c_table.php', $result->migrations[2]['filename']);
    }

    public function test_reports_statements_it_could_not_use(): void
    {
        $result = $this->converter->convert('SET NAMES utf8mb4; CREATE TABLE a (id int); INSERT INTO a VALUES (1);');

        self::assertSame(3, $result->statements);
        self::assertSame(2, $result->skippedStatements);
    }

    public function test_says_so_when_there_is_nothing_to_convert(): void
    {
        $result = $this->converter->convert('INSERT INTO a VALUES (1);');

        self::assertTrue($result->isEmpty());
        self::assertStringContainsString('No CREATE TABLE', $result->warnings[0]);
    }

    public function test_the_last_definition_of_a_duplicated_table_wins(): void
    {
        $result = $this->converter->convert('CREATE TABLE a (id int); CREATE TABLE a (id bigint);');

        self::assertCount(1, $result->migrations);
        self::assertStringContainsString("bigInteger('id')", $result->migrations[0]['code']);
        self::assertStringContainsString('more than once', implode(' ', $result->warnings));
    }
}

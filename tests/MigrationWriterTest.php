<?php

declare(strict_types=1);

namespace SqlToMigration\Tests;

use PHPUnit\Framework\TestCase;
use SqlToMigration\Generate\MigrationWriter;
use SqlToMigration\Sql\Column;
use SqlToMigration\Sql\ForeignKey;
use SqlToMigration\Sql\Index;
use SqlToMigration\Sql\Table;

final class MigrationWriterTest extends TestCase
{
    private MigrationWriter $writer;

    protected function setUp(): void
    {
        $this->writer = new MigrationWriter();
    }

    private function usersTable(): Table
    {
        return new Table(
            'users',
            [
                new Column('id', 'bigint', unsigned: true, nullable: false, autoIncrement: true),
                new Column('email', 'varchar', ['191'], nullable: false),
            ],
            [new Index('primary', [['name' => 'id', 'length' => null]])],
            engine: 'InnoDB',
            charset: 'utf8mb4',
        );
    }

    public function test_renders_a_complete_migration_file(): void
    {
        $code = $this->writer->render($this->usersTable());

        self::assertStringStartsWith('<?php', $code);
        self::assertStringContainsString('use Illuminate\\Database\\Migrations\\Migration;', $code);
        self::assertStringContainsString('return new class extends Migration', $code);
        self::assertStringContainsString("Schema::create('users', function (Blueprint \$table) {", $code);
        self::assertStringContainsString('$table->id();', $code);
        self::assertStringContainsString("Schema::dropIfExists('users');", $code);
        self::assertStringContainsString("\$table->engine = 'InnoDB';", $code);
        self::assertStringContainsString("\$table->charset = 'utf8mb4';", $code);
    }

    public function test_the_generated_file_is_valid_php(): void
    {
        $code = $this->writer->render($this->usersTable());
        $path = tempnam(sys_get_temp_dir(), 'mig') . '.php';
        file_put_contents($path, $code);

        exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($path)), $output, $status);
        unlink($path);

        self::assertSame(0, $status, implode("\n", $output));
    }

    public function test_a_single_column_index_is_not_wrapped_in_an_array(): void
    {
        $table = new Table('t', [new Column('a', 'int', nullable: false)], [
            new Index('index', [['name' => 'a', 'length' => null]], 't_a_index'),
        ]);

        self::assertStringContainsString("\$table->index('a', 't_a_index');", $this->writer->render($table));
    }

    public function test_a_composite_primary_key_is_written_as_an_array(): void
    {
        $table = new Table('order_items', [
            new Column('order_id', 'bigint', unsigned: true, nullable: false),
            new Column('line_no', 'smallint', unsigned: true, nullable: false),
        ], [
            new Index('primary', [['name' => 'order_id', 'length' => null], ['name' => 'line_no', 'length' => null]]),
        ]);

        self::assertStringContainsString("\$table->primary(['order_id', 'line_no']);", $this->writer->render($table));
    }

    public function test_foreign_keys_carry_their_actions(): void
    {
        $table = new Table(
            'orders',
            [new Column('user_id', 'bigint', unsigned: true, nullable: false)],
            [],
            [new ForeignKey(['user_id'], 'users', ['id'], 'cascade', 'set null', 'orders_user_id_foreign')],
        );

        self::assertStringContainsString(
            "\$table->foreign('user_id', 'orders_user_id_foreign')->references('id')->on('users')->onDelete('cascade')->onUpdate('set null');",
            $this->writer->render($table),
        );
    }

    public function test_a_table_comment_is_written_as_a_call(): void
    {
        $table = new Table('t', [new Column('a', 'int', nullable: false)], [], comment: 'Orders');

        self::assertStringContainsString("\$table->comment('Orders');", $this->writer->render($table));
    }

    public function test_the_db_facade_is_imported_only_when_needed(): void
    {
        self::assertStringNotContainsString('Facades\\DB;', $this->writer->render($this->usersTable()));

        $table = new Table('t', [
            new Column('token', 'varchar', ['36'], nullable: false, hasDefault: true, default: 'uuid()', defaultIsExpression: true),
        ]);

        self::assertStringContainsString('use Illuminate\\Support\\Facades\\DB;', $this->writer->render($table));
    }

    public function test_file_names_are_slugged(): void
    {
        self::assertSame(
            '2026_12_11_100000_create_order_items_table.php',
            $this->writer->fileName('2026_12_11_100000', new Table('order_items')),
        );
        self::assertSame(
            '2026_12_11_100000_create_shop_orders_table.php',
            $this->writer->fileName('2026_12_11_100000', new Table('shop.orders')),
        );
    }
}

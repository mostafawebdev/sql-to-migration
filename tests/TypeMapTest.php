<?php

declare(strict_types=1);

namespace SqlToMigration\Tests;

use PHPUnit\Framework\TestCase;
use SqlToMigration\Generate\TypeMap;
use SqlToMigration\Sql\Column;

final class TypeMapTest extends TestCase
{
    private TypeMap $map;

    protected function setUp(): void
    {
        $this->map = new TypeMap();
    }

    private function line(Column $column, bool $incrementing = false): string
    {
        return $this->map->columnLine($column, $incrementing);
    }

    public function test_bigint_auto_increment_named_id_becomes_id(): void
    {
        $column = new Column('id', 'bigint', unsigned: true, nullable: false, autoIncrement: true, primary: true);

        self::assertSame('$table->id();', $this->line($column, true));
    }

    public function test_other_auto_increment_names_keep_their_name(): void
    {
        self::assertSame(
            "\$table->bigIncrements('user_id');",
            $this->line(new Column('user_id', 'bigint', unsigned: true, nullable: false, autoIncrement: true), true),
        );
        self::assertSame(
            "\$table->increments('id');",
            $this->line(new Column('id', 'int', unsigned: true, nullable: false, autoIncrement: true), true),
        );
    }

    public function test_tinyint_one_is_boolean_but_tinyint_four_is_not(): void
    {
        self::assertSame("\$table->boolean('active');", $this->line(new Column('active', 'tinyint', ['1'], nullable: false)));
        self::assertSame("\$table->tinyInteger('level');", $this->line(new Column('level', 'tinyint', ['4'], nullable: false)));
    }

    public function test_unsigned_types_use_the_unsigned_method(): void
    {
        self::assertSame("\$table->unsignedBigInteger('owner_id');", $this->line(new Column('owner_id', 'bigint', unsigned: true, nullable: false)));
        self::assertSame("\$table->unsignedMediumInteger('weight');", $this->line(new Column('weight', 'mediumint', unsigned: true, nullable: false)));
    }

    public function test_strings_and_texts(): void
    {
        self::assertSame("\$table->string('email', 191);", $this->line(new Column('email', 'varchar', ['191'], nullable: false)));
        self::assertSame("\$table->string('name');", $this->line(new Column('name', 'varchar', [], nullable: false)));
        self::assertSame("\$table->char('currency', 3);", $this->line(new Column('currency', 'char', ['3'], nullable: false)));
        self::assertSame("\$table->longText('body')->nullable();", $this->line(new Column('body', 'longtext')));
    }

    public function test_decimal_keeps_precision_and_scale(): void
    {
        self::assertSame("\$table->decimal('total', 10, 2);", $this->line(new Column('total', 'decimal', ['10', '2'], nullable: false)));
    }

    public function test_enum_becomes_a_php_array(): void
    {
        $column = new Column('state', 'enum', ['new', 'done'], nullable: false);

        self::assertSame("\$table->enum('state', ['new', 'done']);", $this->line($column));
    }

    public function test_dates_json_and_spatial(): void
    {
        self::assertSame("\$table->dateTime('published_at')->nullable();", $this->line(new Column('published_at', 'datetime')));
        self::assertSame("\$table->timestamp('created_at');", $this->line(new Column('created_at', 'timestamp', nullable: false)));
        self::assertSame("\$table->json('payload')->nullable();", $this->line(new Column('payload', 'json')));
        self::assertSame("\$table->geometry('label_point')->nullable();", $this->line(new Column('label_point', 'point')));
    }

    public function test_types_without_a_laravel_equivalent_say_so(): void
    {
        [, , $setNote] = $this->map->map(new Column('tags', 'set', ['a', 'b']));
        self::assertStringContainsString('SET', $setNote);

        [, , $blobNote] = $this->map->map(new Column('data', 'mediumblob'));
        self::assertStringContainsString('binary', $blobNote);

        [, , $unknownNote] = $this->map->map(new Column('shape', 'polyhedron'));
        self::assertStringContainsString('string(255)', $unknownNote);
    }

    public function test_defaults_are_written_with_the_right_type(): void
    {
        $numeric = new Column('price', 'int', nullable: false, hasDefault: true, default: '0');
        self::assertSame("\$table->integer('price')->default(0);", $this->line($numeric));

        $text = new Column('state', 'varchar', ['10'], nullable: false, hasDefault: true, default: 'new');
        self::assertSame("\$table->string('state', 10)->default('new');", $this->line($text));

        $boolean = new Column('active', 'tinyint', ['1'], nullable: false, hasDefault: true, default: '1');
        self::assertSame("\$table->boolean('active')->default(true);", $this->line($boolean));
    }

    public function test_current_timestamp_defaults_become_use_current(): void
    {
        $column = new Column('created_at', 'timestamp', nullable: false, hasDefault: true, default: 'CURRENT_TIMESTAMP', defaultIsExpression: true);

        self::assertSame("\$table->timestamp('created_at')->useCurrent();", $this->line($column));
    }

    public function test_on_update_current_timestamp_becomes_use_current_on_update(): void
    {
        $column = new Column(
            'touched_at',
            'timestamp',
            nullable: false,
            hasDefault: true,
            default: 'CURRENT_TIMESTAMP',
            defaultIsExpression: true,
            onUpdate: 'CURRENT_TIMESTAMP',
        );

        self::assertStringContainsString('->useCurrentOnUpdate()', $this->line($column));
    }

    public function test_other_expressions_fall_back_to_db_raw(): void
    {
        $column = new Column('token', 'varchar', ['36'], nullable: false, hasDefault: true, default: 'uuid()', defaultIsExpression: true);

        self::assertSame("\$table->string('token', 36)->default(DB::raw('uuid()'));", $this->line($column));
    }

    public function test_comments_and_unique_are_kept(): void
    {
        $column = new Column('email', 'varchar', ['191'], nullable: false, unique: true, comment: "Owner's email");

        self::assertSame("\$table->string('email', 191)->unique()->comment('Owner\\'s email');", $this->line($column));
    }
}

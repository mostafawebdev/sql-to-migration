# SQL to Migration

Paste a MySQL dump, get Laravel migrations back. Types, defaults, indexes,
foreign keys and table options, one migration per table, ordered so the foreign
keys resolve.

![SQL to Migration](docs/screenshots/convert.png)

## What it does

- Reads `CREATE TABLE` statements out of a full dump: comments, `SET` lines,
  `INSERT`s and everything else are ignored and counted.
- Maps MySQL types to Blueprint calls, including the awkward ones: `tinyint(1)`
  becomes `boolean`, `bigint unsigned auto_increment` becomes `id()`, `enum`
  becomes an array, `CURRENT_TIMESTAMP` becomes `useCurrent()`.
- Keeps the details: unsigned, nullable, defaults, `ON UPDATE
  CURRENT_TIMESTAMP`, column comments, table comments, engine and charset.
- Converts keys: primary (single and composite), unique, plain, fulltext,
  spatial, and foreign keys with `ON DELETE` / `ON UPDATE`.
- Orders the migrations by their foreign keys, so a child table is created after
  the parent. Loops and keys pointing outside the dump are reported instead of
  producing a broken run.
- Two ways in: a CLI that writes straight into `database/migrations`, and a web
  page that shows the code with copy buttons and a `.zip`.

## The part that is actually hard

MySQL DDL is not a regular language. A naive regex over the dump breaks on the
first column comment containing a comma, the first `enum('a','b,c')`, the first
quoted default with a bracket in it, or a `;` inside a string.

So the parser is a small character scanner with four rules that carry the whole
thing: quoted tokens are read by one function that understands doubling and
backslashes, bracketed groups are read by another that counts depth, list
splitting happens only at depth zero, and statements are split only outside
quotes and comments. Everything else is built on those four. `StatementSplitter`
also drops `--`, `#` and `/* */` comments and `DELIMITER` lines from
`mysqldump` output.

The second half is deciding what Laravel code to write. Two rules matter:

- A column is nullable unless the DDL says `NOT NULL`, which is how MySQL reads
  it. Getting this backwards silently makes every optional column required.
- A quoted numeric default (`DEFAULT '0'`) is stored as the string MySQL gave,
  then written back as a number when the column is numeric, so the generated
  migration reads `->default(0)` rather than `->default('0')`.

Anything Laravel cannot express is written the closest way and listed under
"Worth knowing" instead of being dropped quietly: index prefix lengths, `SET`
columns, spatial columns, types with no equivalent, `CHECK` constraints.

## Run it

```bash
composer install

# CLI
php bin/sql2migration schema.sql
php bin/sql2migration schema.sql --out=database/migrations
php bin/sql2migration - < schema.sql
php bin/sql2migration schema.sql --print

# Web
php -S 127.0.0.1:8080 -t public
# then open http://127.0.0.1:8080/index.php?example=1
```

## Tests

59 tests, `php vendor/bin/phpunit`:

- `StatementSplitterTest` - semicolons inside strings, backticked names and
  comments; line, hash and block comments; `DELIMITER`; a final statement with
  no semicolon.
- `ParserTest` - bare and backticked names, `db.table`, nullable defaults,
  every kind of default, `bit(1) DEFAULT b'0'`, enums with commas inside
  values, column comments with an apostrophe, inline and separate primary keys,
  index types, prefix lengths, foreign keys with actions, table options,
  `CHECK` skipped with a note, `LIKE` and `AS SELECT` rejected.
- `TypeMapTest` - each type mapping, `id()` versus `increments()`, numeric
  defaults written as numbers, `useCurrent()`, `useCurrentOnUpdate()`,
  `DB::raw` for expressions, comment escaping.
- `MigrationWriterTest` - a whole file renders and passes `php -l`, single
  versus composite keys, foreign key actions, the `DB` import only when used,
  file name slugs.
- `ConverterTest` - dependency ordering, self references, a missing parent
  table, a loop, one-second timestamp steps, skipped statement counts,
  duplicate tables.

## Type mapping

| MySQL | Laravel |
| --- | --- |
| `bigint unsigned` + auto increment | `id()` |
| `int unsigned` + auto increment | `increments()` |
| `tinyint(1)` | `boolean()` |
| `tinyint` / `smallint` / `mediumint` / `int` / `bigint` | `tinyInteger()` ... `bigInteger()`, unsigned variants when unsigned |
| `varchar(n)` / `char(n)` | `string('x', n)` / `char('x', n)` |
| `text` family | `text()`, `mediumText()`, `longText()`, `tinyText()` |
| `decimal(p,s)` / `float` / `double` | `decimal('x', p, s)` / `float()` / `double()` |
| `enum(...)` | `enum('x', ['a', 'b'])` |
| `date`, `datetime`, `timestamp`, `time`, `year` | `date()`, `dateTime()`, `timestamp()`, `time()`, `year()` |
| `json` | `json()` |
| `blob` / `binary` family | `binary()`, with a note |
| `point`, `polygon`, ... | `geometry()`, with a note |
| `set(...)` | `string()`, with a note |

## What it does not do

It converts structure, not data: no `INSERT`s, no triggers, no views, no stored
procedures, no `ALTER TABLE` history. Index prefix lengths and `CHECK`
constraints have no Laravel equivalent and are reported. A loop of foreign keys
across two tables needs the constraint moved into its own migration by hand.

## Stack

| Layer | Choice |
| --- | --- |
| Language | PHP 8.2+, no runtime dependencies |
| Parsing | own scanner, no SQL parser library |
| Tests | PHPUnit 11 |
| Web | one PHP page, no framework, no build step |

## License

MIT, Mostafa Ahmed.

<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/* Guard T6 (technical debt, test-coverage assessment): every migration goes down to an empty database and comes up again, to the same
 * columns, indexes and constraints. */

beforeEach(fn () => fresh_test_database());

afterEach(fn () => fresh_test_database());

/**
 * The shape of the public schema, one line per column, index, constraint, trigger and function of our own.
 *
 * @return list<string>
 */
function schema_shape(): array
{
    $rows = DB::connection('pgsql_owner')->select(<<<'SQL'
        SELECT 'column ' || table_name || '.' || column_name || ' ' || data_type || ' ' || is_nullable || ' ' || coalesce(column_default, '') AS line
          FROM information_schema.columns WHERE table_schema = 'public'
        UNION ALL SELECT 'index ' || indexdef FROM pg_indexes WHERE schemaname = 'public'
        UNION ALL SELECT 'constraint ' || conrelid::regclass || ' ' || conname || ' ' || pg_get_constraintdef(oid)
          FROM pg_constraint WHERE connamespace = 'public'::regnamespace
        UNION ALL SELECT 'trigger ' || pg_get_triggerdef(oid) FROM pg_trigger WHERE NOT tgisinternal
        UNION ALL SELECT 'function ' || p.proname FROM pg_proc p WHERE p.pronamespace = 'public'::regnamespace
           AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid = p.oid AND d.deptype = 'e')
        SQL);
    $lines = array_map(fn (object $row) => (string) $row->line, $rows);
    sort($lines);

    return $lines;
}

it('rolls every migration back to an empty database and runs them again to the same schema', function () {
    $migrate = function (string $command): void {
        expect(Artisan::call($command, ['--database' => 'pgsql_owner', '--force' => true]))->toBe(0);
    };
    $before = schema_shape();

    $migrate('migrate:reset');
    $left = DB::connection('pgsql_owner')->select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'migrations'");
    expect(array_column(array_map(fn (object $row) => (array) $row, $left), 'tablename'))->toBe([]);
    $migrate('migrate');

    expect(schema_shape())->toBe($before);
});

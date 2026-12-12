<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One-time move of all data from the old PostgreSQL database into the
 * current (MySQL/MariaDB) connection. The target schema must already exist
 * (php artisan migrate). Ids are kept, so every link between tables stays.
 *
 *   SRC_DB_HOST=... SRC_DB_DATABASE=alamin_db SRC_DB_USERNAME=... SRC_DB_PASSWORD=... \
 *     php artisan ymd:copy-from-pgsql --verify
 */
class CopyFromPgsql extends Command
{
    protected $signature = 'ymd:copy-from-pgsql
        {--verify : Only compare row counts and money totals, copy nothing}
        {--chunk=500 : Rows per insert}';

    protected $description = 'Copy every table from the old PostgreSQL database into the MySQL database';

    /** Tables that only hold runtime state and are rebuilt by the app. */
    private const SKIP = ['cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions'];

    public function handle(): int
    {
        config(['database.connections.pgsql_source' => [
            'driver' => 'pgsql',
            'host' => env('SRC_DB_HOST', '127.0.0.1'),
            'port' => env('SRC_DB_PORT', '5432'),
            'database' => env('SRC_DB_DATABASE', 'alamin_db'),
            'username' => env('SRC_DB_USERNAME', 'postgres'),
            'password' => env('SRC_DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
            // Times come back in the app's own zone, the way the app writes them to MySQL.
            'timezone' => config('app.timezone'),
        ]]);

        $src = DB::connection('pgsql_source');
        $src->statement('SET TIME ZONE '.$src->getPdo()->quote(config('app.timezone')));
        $dst = DB::connection();

        if ($dst->getDriverName() === 'pgsql') {
            $this->error('Target connection is PostgreSQL; point DB_CONNECTION at the MySQL database.');

            return self::FAILURE;
        }

        $tables = collect($src->select("select tablename from pg_tables where schemaname = 'public' order by tablename"))
            ->pluck('tablename')
            ->reject(fn ($t) => in_array($t, self::SKIP, true))
            ->values();

        $missing = $tables->reject(fn ($t) => Schema::hasTable($t));
        if ($missing->isNotEmpty()) {
            $this->error('Missing in target (run migrate first): '.$missing->implode(', '));

            return self::FAILURE;
        }

        if (! $this->option('verify')) {
            $this->copy($tables->all(), $src, $dst);
        }

        return $this->verify($tables->all(), $src, $dst) ? self::SUCCESS : self::FAILURE;
    }

    private function copy(array $tables, $src, $dst): void
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $dst->statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            foreach ($tables as $table) {
                $dstCols = Schema::getColumnListing($table);
                $srcCols = array_column($src->select(
                    "select column_name from information_schema.columns where table_schema = 'public' and table_name = ? order by ordinal_position",
                    [$table]
                ), 'column_name');
                $cols = array_values(array_intersect($srcCols, $dstCols));
                $dropped = array_diff($srcCols, $dstCols);
                if ($dropped) {
                    $this->warn("$table: columns not in target, skipped: ".implode(', ', $dropped));
                }

                $dst->table($table)->truncate();

                $order = in_array('id', $cols, true) ? 'id' : $cols[0];
                $n = 0;
                $src->table($table)->select($cols)->orderBy($order)->chunk($chunk, function ($rows) use ($dst, $table, &$n) {
                    $batch = [];
                    foreach ($rows as $row) {
                        $batch[] = array_map([$this, 'convert'], (array) $row);
                    }
                    $dst->table($table)->insert($batch);
                    $n += count($batch);
                });

                $this->line(sprintf('%-40s %6d rows', $table, $n));
            }
        } finally {
            $dst->statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    /** PostgreSQL values -> values MySQL accepts. */
    public function convert($v)
    {
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        if (is_string($v) && preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(\.\d+)?([+-]\d{2}(:?\d{2})?)$/', $v, $m)) {
            return $m[1];
        }

        return $v;
    }

    private function verify(array $tables, $src, $dst): bool
    {
        $ok = true;
        $this->newLine();
        $this->info('Verification (rows / sum of money and quantity columns):');

        foreach ($tables as $table) {
            $cols = collect($src->select(
                "select column_name from information_schema.columns where table_schema = 'public' and table_name = ? and data_type in ('numeric','integer','bigint','double precision','real','smallint') and column_name not like '%\\_id' and column_name <> 'id'",
                [$table]
            ))->pluck('column_name')->filter(fn ($c) => Schema::hasColumn($table, $c))->values();

            $a = ['rows' => $src->table($table)->count()];
            $b = ['rows' => $dst->table($table)->count()];
            foreach ($cols as $c) {
                $a[$c] = round((float) $src->table($table)->sum($c), 3);
                $b[$c] = round((float) $dst->table($table)->sum($c), 3);
            }

            $diff = array_keys(array_filter($a, fn ($v, $k) => abs($v - $b[$k]) > 0.0005, ARRAY_FILTER_USE_BOTH));
            if ($diff) {
                $ok = false;
                foreach ($diff as $k) {
                    $this->error(sprintf('%s.%s  old=%s new=%s', $table, $k, $a[$k], $b[$k]));
                }
            } else {
                $this->line(sprintf('OK  %-38s %6d rows, %d totals match', $table, $a['rows'], count($a) - 1));
            }
        }

        $ok ? $this->info('All tables match.') : $this->error('Differences found, see above.');

        return $ok;
    }
}

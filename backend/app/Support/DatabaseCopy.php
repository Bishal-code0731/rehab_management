<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/** Shared parts of db:backup and db:restore. */
class DatabaseCopy
{
    /** Sign-in sessions, caches and queues: only their (empty) structure is copied, never live sessions or reset links. */
    public const TEMPORARY = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'];

    /** @return list<string> */
    public static function tables(): array
    {
        $names = array_map(fn ($t) => $t['name'], Schema::getTables(DB::getDatabaseName()));
        sort($names);

        return $names;
    }

    /** Row count and a SHA-256 over every value of every row, so a copy can be proven identical. */
    public static function fingerprint(string $table): array
    {
        $primary = collect(Schema::getIndexes($table))->firstWhere('primary', true)['columns'] ?? Schema::getColumnListing($table);
        $query = DB::table($table);
        foreach ($primary as $column) {
            $query->orderBy($column);
        }
        $hash = hash_init('sha256');
        $rows = 0;
        foreach ($query->cursor() as $row) {
            hash_update($hash, json_encode((array) $row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n");
            $rows++;
        }

        return ['rows' => $rows, 'sha256' => hash_final($hash)];
    }

    /** Lets a restore notice a wrong APP_KEY without ever storing the key itself. */
    public static function keyFingerprint(): string
    {
        return substr(hash_hmac('sha256', 'rms-backup', (string) config('app.key')), 0, 16);
    }

    /** Runs mysqldump / mysql with the app's own connection. The password goes through the environment, not the command line. */
    public static function client(string $program, array $arguments, ?string $bin, mixed $input = null): Process
    {
        $c = config('database.connections.'.config('database.default'));
        $path = $bin ? rtrim($bin, '/\\').DIRECTORY_SEPARATOR.$program : $program;
        $command = [$path, '--host='.$c['host'], '--port='.$c['port'], '--user='.$c['username'], '--default-character-set=utf8mb4'];
        if ($ca = $c['options'][\PDO::MYSQL_ATTR_SSL_CA] ?? null) {
            $command[] = '--ssl-ca='.$ca;
        }
        $process = new Process([...$command, ...$arguments], null, ['MYSQL_PWD' => (string) $c['password']], $input, null);
        $process->run();

        return $process;
    }
}

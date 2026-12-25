<?php

namespace App\Console\Commands;

use App\Support\DatabaseCopy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Writes the SQL that creates three database users with only the rights each needs. Run it again with --grants-only
 * after an update that adds tables.
 */
class DatabaseRoles extends Command
{
    /** Money and audit rows are permanent: the website's own user cannot change or delete them, even if the site is broken into. */
    private const APPEND_ONLY = ['account_charges', 'account_payments', 'audit_logs'];

    protected $signature = 'db:roles {file : Where to write the SQL} {--host=localhost : Address the website connects from} {--no-tls : Only when the database is on the same machine} {--grants-only : Keep existing users and passwords}';

    protected $description = 'Write SQL for least-privilege database users (rms_app, rms_migrate, rms_backup)';

    public function handle(): int
    {
        $file = $this->argument('file');
        $host = (string) $this->option('host');
        if (File::exists($file)) {
            $this->error('That file already exists.');

            return self::FAILURE;
        }
        if (! preg_match('/^[A-Za-z0-9.%_:\-]+$/', $host)) {
            $this->error('Give a host name or address, e.g. localhost or 10.0.0.5.');

            return self::FAILURE;
        }
        $db = '`'.str_replace('`', '', DB::getDatabaseName()).'`';
        $tls = $this->option('no-tls') ? '' : ' REQUIRE SSL';
        $sql = ['-- Holds passwords: run it as the database administrator, copy the passwords into .env, then delete this file.'];
        foreach (['rms_app' => 'the website', 'rms_migrate' => 'php artisan migrate / db:restore', 'rms_backup' => 'php artisan db:backup'] as $user => $for) {
            $sql[] = "\n-- $user: for $for";
            if (! $this->option('grants-only')) {
                $sql[] = "CREATE USER '$user'@'$host' IDENTIFIED BY '".Str::password(32, symbols: false)."'$tls;";
            }
            if ($user === 'rms_migrate') {
                $sql[] = "GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW, TRIGGER, CREATE ROUTINE, ALTER ROUTINE, EVENT, EXECUTE, LOCK TABLES ON $db.* TO '$user'@'$host';";
            } elseif ($user === 'rms_backup') {
                $sql[] = "GRANT SELECT, SHOW VIEW, TRIGGER, EVENT, LOCK TABLES ON $db.* TO '$user'@'$host';";
            } else {
                foreach (DatabaseCopy::tables() as $table) {
                    $rights = match (true) {
                        $table === 'migrations' => 'SELECT',
                        in_array($table, self::APPEND_ONLY, true) => 'SELECT, INSERT',
                        default => 'SELECT, INSERT, UPDATE, DELETE',
                    };
                    $sql[] = "GRANT $rights ON $db.`$table` TO '$user'@'$host';";
                }
            }
        }
        File::put($file, implode("\n", $sql)."\n");
        @chmod($file, 0600);
        $this->info("Written to $file. Run it as the database administrator, then delete it.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Support\DatabaseCopy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** Puts a db:backup folder into an EMPTY database, then proves that every row and file arrived unchanged. */
class RestoreDatabase extends Command
{
    protected $signature = 'db:restore {folder} {--bin= : Folder that holds mysql, if it is not in PATH}';

    protected $description = 'Restore a db:backup folder into an empty database and verify it';

    public function handle(): int
    {
        $folder = rtrim($this->argument('folder'), '/\\');
        $manifest = File::exists("$folder/manifest.json") ? File::json("$folder/manifest.json") : null;
        if (! $manifest) {
            return $this->stop('manifest.json was not found in that folder.');
        }
        if ($manifest['app_key_fingerprint'] !== DatabaseCopy::keyFingerprint()) {
            return $this->stop('APP_KEY in .env is not the key this backup was made with. Copy the old APP_KEY first.');
        }
        if (DatabaseCopy::tables() !== []) {
            return $this->stop('The database "'.DB::getDatabaseName().'" is not empty. Restore only into a new, empty database.');
        }
        foreach ($manifest['files'] as $relative => $hash) {
            $target = storage_path("app/private/$relative");
            if (str_contains($relative, '..') || (File::exists($target) && hash_file('sha256', $target) !== $hash)) {
                return $this->stop("A different file is already at storage/app/private/$relative. Nothing was changed.");
            }
        }

        foreach (['1-structure.sql', '2-data.sql'] as $file) {
            $input = fopen("$folder/$file", 'rb');
            $run = DatabaseCopy::client('mysql', [DB::getDatabaseName()], $this->option('bin'), $input);
            fclose($input);
            if (! $run->isSuccessful()) {
                return $this->stop("Importing $file failed: ".trim($run->getErrorOutput()));
            }
        }
        foreach (array_keys($manifest['files']) as $relative) {
            $target = storage_path("app/private/$relative");
            File::ensureDirectoryExists(dirname($target));
            File::copy("$folder/files/$relative", $target);
        }

        $wrong = [];
        foreach ($manifest['tables'] as $table => $expected) {
            if (DatabaseCopy::fingerprint($table) !== $expected) {
                $wrong[] = $table;
            }
        }
        foreach ($manifest['files'] as $relative => $hash) {
            if (hash_file('sha256', storage_path("app/private/$relative")) !== $hash) {
                $wrong[] = $relative;
            }
        }
        if ($wrong) {
            return $this->stop('Restored, but these differ from the original: '.implode(', ', $wrong));
        }
        $this->info(count($manifest['tables']).' tables and '.count($manifest['files']).' files restored. Every row and file matches the original.');

        return self::SUCCESS;
    }

    private function stop(string $why): int
    {
        $this->error($why);

        return self::FAILURE;
    }
}

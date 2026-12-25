<?php

namespace App\Console\Commands;

use App\Support\DatabaseCopy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** Copies the whole system (tables, data, uploaded files) into one new folder, with proof of what was copied. */
class BackupDatabase extends Command
{
    protected $signature = 'db:backup {folder : A new folder, outside the project} {--bin= : Folder that holds mysqldump, if it is not in PATH}';

    protected $description = 'Full copy of the database and uploaded files (contains private patient data)';

    public function handle(): int
    {
        $folder = rtrim($this->argument('folder'), '/\\');
        if (File::exists($folder)) {
            $this->error('That folder already exists. Give a new name, so an older backup is never overwritten.');

            return self::FAILURE;
        }
        File::makeDirectory($folder, 0700, true);
        $db = DB::getDatabaseName();
        $common = ['--single-transaction', '--skip-lock-tables', '--hex-blob', '--no-tablespaces'];
        $skip = array_map(fn ($t) => "--ignore-table=$db.$t", DatabaseCopy::TEMPORARY);
        $steps = [
            '1-structure.sql' => [...$common, '--no-data', '--routines', '--triggers', '--events'],
            '2-data.sql' => [...$common, '--no-create-info', '--skip-triggers', '--complete-insert', ...$skip],
        ];
        foreach ($steps as $file => $arguments) {
            $run = DatabaseCopy::client('mysqldump', [...$arguments, "--result-file=$folder/$file", $db], $this->option('bin'));
            if (! $run->isSuccessful()) {
                $this->error('mysqldump failed: '.trim($run->getErrorOutput()));
                File::deleteDirectory($folder);

                return self::FAILURE;
            }
        }

        // Newer MariaDB writes a first line that MySQL and older clients cannot read.
        foreach (array_keys($steps) as $file) {
            $this->dropSandboxLine("$folder/$file");
        }

        $tables = [];
        foreach (array_diff(DatabaseCopy::tables(), DatabaseCopy::TEMPORARY) as $table) {
            $tables[$table] = DatabaseCopy::fingerprint($table);
        }
        $files = [];
        $source = storage_path('app/private');
        File::makeDirectory("$folder/files");
        foreach (File::isDirectory($source) ? File::allFiles($source) : [] as $f) {
            $relative = str_replace('\\', '/', $f->getRelativePathname());
            File::ensureDirectoryExists(dirname("$folder/files/$relative"));
            File::copy($f->getPathname(), "$folder/files/$relative");
            $files[$relative] = hash_file('sha256', $f->getPathname());
        }
        File::put("$folder/manifest.json", json_encode([
            'created_at' => now()->toIso8601String(), 'server' => DB::selectOne('select version() v')->v, 'app_key_fingerprint' => DatabaseCopy::keyFingerprint(),
            'tables' => $tables, 'files' => $files,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $this->info(count($tables).' tables, '.array_sum(array_column($tables, 'rows')).' rows and '.count($files)." files copied to $folder");
        $this->warn('This folder holds private patient data: keep it encrypted, and never put it in git.');
        $this->warn('Also carry over APP_KEY from backend/.env, separately from this folder. Without it, 2FA apps and saved email passwords cannot be read.');

        return self::SUCCESS;
    }

    private function dropSandboxLine(string $path): void
    {
        $in = fopen($path, 'rb');
        $first = fgets($in);
        if ($first === false || ! str_contains($first, 'enable the sandbox mode')) {
            fclose($in);

            return;
        }
        $out = fopen("$path.tmp", 'wb');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        File::move("$path.tmp", $path);
    }
}

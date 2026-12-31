<?php

use Spatie\DbDumper\Compressors\Compressor;
use Spatie\DbDumper\Compressors\GzipCompressor;
use Spatie\DbDumper\Databases\MariaDb;
use Spatie\DbDumper\Databases\MySql;
use Spatie\DbDumper\DbDumper;
use Spatie\DbDumper\Exceptions\DumpFailed;

beforeEach(function () {
    $this->directory = sys_get_temp_dir() . '/db-dumper-' . uniqid();
    $this->dumpFile = $this->directory . '/dump.sql';

    mkdir($this->directory);

    // Stands in for the dump binaries, so the exit code of a dump can be chosen
    $this->createDumper = function (string $class, int $exitCode): DbDumper {
        foreach (['mysqldump', 'mariadb-dump'] as $binary) {
            file_put_contents(
                "{$this->directory}/{$binary}",
                "#!/bin/sh\necho 'first line'\necho ') ENGINE=InnoDB AUTO_INCREMENT=3 ;'\nexit {$exitCode}\n",
            );
            chmod("{$this->directory}/{$binary}", 0755);
        }

        return $class::create()
            ->setDumpBinaryPath($this->directory)
            ->setDbName('dbname')
            ->setUserName('username')
            ->setPassword('password');
    };
});

afterEach(function () {
    array_map('unlink', glob("{$this->directory}/*"));
    rmdir($this->directory);
});

dataset('piped dumps', [
    'skipping auto increment' => [MySql::class, fn (DbDumper $dumper) => $dumper->skipAutoIncrement()],
    'skipping auto increment in append mode' => [MySql::class, fn (DbDumper $dumper) => $dumper->skipAutoIncrement()->useAppendMode()],
    'skipping auto increment with compression' => [MySql::class, fn (DbDumper $dumper) => $dumper->skipAutoIncrement()->useCompressor(new GzipCompressor())],
    'without sandbox mode' => [MariaDb::class, fn (DbDumper $dumper) => $dumper->withoutSandboxMode()],
    'with compression' => [MySql::class, fn (DbDumper $dumper) => $dumper->useCompressor(new GzipCompressor())],
]);

it('fails when the dump command of a pipe fails', function (string $class, Closure $configure) {
    $dumper = $configure(($this->createDumper)($class, 2));

    expect(fn () => $dumper->dumpToFile($this->dumpFile))->toThrow(DumpFailed::class);
})->with('piped dumps');

it('succeeds when all commands of a pipe succeed', function (string $class, Closure $configure) {
    $configure(($this->createDumper)($class, 0))->dumpToFile($this->dumpFile);

    expect(implode('', gzfile($this->dumpFile)))->toContain('ENGINE=InnoDB');
})->with('piped dumps');

it('fails when the compressor fails', function () {
    $compressor = new class () implements Compressor {
        public function useCommand(): string
        {
            return "sh -c 'cat; exit 1'";
        }

        public function useExtension(): string
        {
            return 'gz';
        }
    };

    $dumper = ($this->createDumper)(MySql::class, 0)->useCompressor($compressor);

    expect(fn () => $dumper->dumpToFile($this->dumpFile))->toThrow(DumpFailed::class);
});

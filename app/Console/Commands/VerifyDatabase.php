<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class VerifyDatabase extends Command
{
    protected $signature = 'setup:verify-database
        {--driver= : Approved Laravel database driver}
        {--database= : Approved schema name or absolute SQLite file}
        {--host= : Approved network host}
        {--port= : Approved network port}
        {--server= : Approved @@hostname of the live database server}
        {--server-port= : Approved @@port of the live database server}
        {--remote-development : Require the development environment with debug disabled}';

    protected $description = 'Check the configured and live database target without changing database data';

    public function handle(): int
    {
        $driver = (string) $this->option('driver');
        $database = (string) $this->option('database');

        if (! in_array($driver, ['mariadb', 'mysql', 'sqlite'], true) || $database === '') {
            $this->error('Supply the approved driver and database.');

            return self::FAILURE;
        }

        if ($this->option('remote-development')
            && (! $this->laravel->environment('development') || config('app.debug')
                || $driver === 'sqlite' || ! $this->option('server') || ! $this->option('server-port'))) {
            $this->error('Remote development requires debug off and an approved network database server and port.');

            return self::FAILURE;
        }

        try {
            $connection = DB::connection();

            if ($connection->getDriverName() !== $driver) {
                $this->error('Configured database driver does not match.');

                return self::FAILURE;
            }

            if ($driver === 'sqlite') {
                $expected = realpath($database);
                $configured = realpath($connection->getDatabaseName());
                if (! $expected || $expected !== $configured || ! is_file($expected)) {
                    $this->error('Configured SQLite file does not match.');

                    return self::FAILURE;
                }

                $actual = collect($connection->select('PRAGMA database_list', [], false))
                    ->firstWhere('name', 'main');

                if (! $actual || realpath($actual->file) !== $expected) {
                    $this->error('Live SQLite file does not match.');

                    return self::FAILURE;
                }
            } else {
                $host = (string) $this->option('host');
                $port = (string) $this->option('port');
                $server = (string) $this->option('server');
                $serverPort = (string) $this->option('server-port');
                if ($host === '' || $port === '' || ($this->laravel->environment('development') && $server === '')
                    || $connection->getConfig('host') !== $host
                    || (string) $connection->getConfig('port') !== $port
                    || $connection->getDatabaseName() !== $database
                    || $connection->getConfig('unix_socket')
                    || $connection->getConfig('write')) {
                    $this->error('Configured network database target does not match.');

                    return self::FAILURE;
                }

                $actual = $connection->selectOne(
                    'SELECT DATABASE() AS database_name, @@hostname AS server_name, @@port AS server_port',
                    [],
                    false,
                );
                if ($actual->database_name !== $database
                    || ($server !== '' && $actual->server_name !== $server)
                    || ($serverPort !== '' && (string) $actual->server_port !== $serverPort)) {
                    $this->error('Live database identity does not match.');

                    return self::FAILURE;
                }
            }
        } catch (Throwable) {
            $this->error('Could not verify the database connection. Check the environment and service.');

            return self::FAILURE;
        }

        $this->info('Database target verified.');

        return self::SUCCESS;
    }
}

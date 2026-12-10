<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use PDO;
use PDOException;

#[Signature('menimpa:ensure-database')]
#[Description('Membuat database MySQL/MariaDB aplikasi bila belum ada (dipakai scripts/setup.ps1).')]
class EnsureDatabase extends Command
{
    public function handle(): int
    {
        $connection = (string) config('database.default');
        /** @var array{driver?: string, host?: string, port?: int|string, database?: string, username?: string, password?: string, charset?: string, collation?: string} $config */
        $config = (array) config("database.connections.{$connection}", []);
        $driver = $config['driver'] ?? '';

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->components->info("Koneksi [{$connection}] memakai driver [{$driver}]; tidak perlu membuat database.");

            return self::SUCCESS;
        }

        $database = (string) ($config['database'] ?? '');
        if (! preg_match('/^[A-Za-z0-9_]{1,64}$/', $database)) {
            $this->components->error('DB_DATABASE harus berisi huruf, angka, atau garis bawah (maks. 64 karakter).');

            return self::FAILURE;
        }

        $charset = (string) ($config['charset'] ?? 'utf8mb4');
        $collation = (string) ($config['collation'] ?? 'utf8mb4_unicode_ci');
        if (! preg_match('/^[A-Za-z0-9_]+$/', $charset) || ! preg_match('/^[A-Za-z0-9_]+$/', $collation)) {
            $this->components->error('Charset/collation database tidak valid.');

            return self::FAILURE;
        }

        $dsn = sprintf('mysql:host=%s;port=%s', $config['host'] ?? '127.0.0.1', $config['port'] ?? 3306);

        try {
            $pdo = new PDO($dsn, $config['username'] ?? 'root', $config['password'] ?? '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET {$charset} COLLATE {$collation}");
        } catch (PDOException $e) {
            $this->components->error("Tidak bisa membuat database [{$database}]: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->components->info("Database [{$database}] siap.");

        return self::SUCCESS;
    }
}

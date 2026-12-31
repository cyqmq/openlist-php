<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Database dialect helpers shared by Config, Store and DiagnosticsService.
 *
 * The OpenList PHP port persists SQLite-flavored SQL everywhere; MySQL and
 * PostgreSQL connections are supported through SqlCompatPdo which translates
 * that SQL on the fly. This class only deals with naming, DSN construction and
 * safe connection descriptions (no PDO connection is opened here).
 */
final class SqlDialect
{
    public const SQLITE = 'sqlite3';
    public const MYSQL = 'mysql';
    public const POSTGRES = 'postgres';

    /** Normalize configured database type aliases to the internal dialect name. */
    public static function normalize(string $type): string
    {
        $t = strtolower(trim($type));
        return match ($t) {
            '', 'sqlite', 'sqlite3', 'sqlite2' => self::SQLITE,
            'mysql', 'mariadb' => self::MYSQL,
            'postgres', 'postgresql', 'pgsql' => self::POSTGRES,
            default => $t,
        };
    }

    public static function isSupported(string $dialect): bool
    {
        return in_array(self::normalize($dialect), [self::SQLITE, self::MYSQL, self::POSTGRES], true);
    }

    /** Human / Worker-compatible driver name (SQLite reports "sqlite"). */
    public static function driverName(string $dialect): string
    {
        return match (self::normalize($dialect)) {
            self::SQLITE => 'sqlite',
            self::MYSQL => 'mysql',
            self::POSTGRES => 'postgres',
            default => self::normalize($dialect),
        };
    }

    /** Required PDO extension for a dialect. */
    public static function extension(string $dialect): string
    {
        return match (self::normalize($dialect)) {
            self::MYSQL => 'pdo_mysql',
            self::POSTGRES => 'pdo_pgsql',
            default => 'pdo_sqlite',
        };
    }

    /**
     * Build a PDO DSN from a database config array.
     *
     * Expected keys: dsn, db_file, host, port, name, ssl_mode (all optional).
     * An explicit non-empty `dsn` always wins for MySQL/PostgreSQL.
     *
     * @param array<string,mixed> $db
     */
    public static function buildDsn(string $dialect, array $db): string
    {
        $dialect = self::normalize($dialect);
        $custom = trim((string) ($db['dsn'] ?? ''));

        if ($dialect === self::SQLITE) {
            $file = trim((string) ($db['db_file'] ?? 'data.db'));
            if ($file === '') {
                $file = 'data.db';
            }
            return 'sqlite:' . $file;
        }

        if ($custom !== '') {
            return $custom;
        }

        $host = trim((string) ($db['host'] ?? ''));
        if ($host === '') {
            $host = 'localhost';
        }
        $port = (int) ($db['port'] ?? 0);
        $name = (string) ($db['name'] ?? '');
        $sslMode = trim((string) ($db['ssl_mode'] ?? ''));

        if ($dialect === self::MYSQL) {
            if ($port <= 0) {
                $port = 3306;
            }
            return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name);
        }

        if ($dialect === self::POSTGRES) {
            if ($port <= 0) {
                $port = 5432;
            }
            $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $name);
            if ($sslMode !== '') {
                $dsn .= ';sslmode=' . $sslMode;
            }
            return $dsn;
        }

        // Unknown dialect: return something deterministic for diagnostics/tests;
        // Store will reject unsupported types before connecting.
        return $dialect . ':host=' . $host . ';port=' . $port . ';dbname=' . $name;
    }

    /** Hide password fragments when describing a DSN in diagnostics. */
    public static function redactDsn(string $dsn): string
    {
        $dsn = preg_replace('/(password\s*=\s*)[^;]*/i', '$1***', $dsn) ?? $dsn;
        $dsn = preg_replace('#(://[^:/@\s]+:)[^@\s]+(@)#', '$1***$2', $dsn) ?? $dsn;
        return $dsn;
    }
}

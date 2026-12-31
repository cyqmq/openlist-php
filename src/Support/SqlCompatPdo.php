<?php

declare(strict_types=1);

namespace OpenList\Support;

use PDO;
use PDOException;
use PDOStatement;

/**
 * PDO subclass that translates SQLite-flavored SQL to MySQL / PostgreSQL.
 *
 * The SQLite path is an exact pass-through: when the dialect is sqlite3 every
 * method forwards the original SQL to PDO unchanged, so existing SQLite
 * behavior is not affected. MySQL and PostgreSQL connections use the static
 * translate() logic for DDL and DML emitted by the SQLite-first services.
 */
final class SqlCompatPdo extends PDO
{
    private string $dialect;
    /** @var array<string,array<string,string>> table => column => base type */
    private array $schema = [];

    /**
     * @param array<int,mixed> $options
     */
    public function __construct(string $dsn, ?string $username, ?string $password, array $options, string $dialect = SqlDialect::SQLITE)
    {
        parent::__construct($dsn, $username, $password, $options);
        $this->dialect = SqlDialect::normalize($dialect);
    }

    public function dialect(): string
    {
        return $this->dialect;
    }

    public function exec(string $statement): int|false
    {
        if ($this->dialect === SqlDialect::SQLITE) {
            return parent::exec($statement);
        }
        $result = 0;
        foreach (self::splitStatements($statement) as $part) {
            if (trim($part) === '') {
                continue;
            }
            $this->rememberSchema($part);
            $sql = self::translateOne($part, $this->dialect, $this->schema);
            try {
                $r = parent::exec($sql);
                if ($r !== false) {
                    $result = $r;
                }
            } catch (PDOException $e) {
                if ($this->isIgnorableDdlError($e, $part)) {
                    continue;
                }
                throw $e;
            }
        }
        return $result;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->dialect === SqlDialect::SQLITE) {
            return parent::prepare($query, $options);
        }
        $this->rememberSchema($query);
        return parent::prepare(self::translateOne($query, $this->dialect, $this->schema), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($this->dialect === SqlDialect::SQLITE) {
            if ($fetchMode === null) {
                return parent::query($query);
            }
            return parent::query($query, $fetchMode, ...$fetchModeArgs);
        }
        $this->rememberSchema($query);
        $sql = self::translateOne($query, $this->dialect, $this->schema);
        if ($fetchMode === null) {
            return parent::query($sql);
        }
        return parent::query($sql, $fetchMode, ...$fetchModeArgs);
    }

    /**
     * Public, side-effect-free translator (used by Store and unit tests).
     *
     * @param array<string,array<string,string>> $schema optional known table column types
     */
    public static function translate(string $sql, string $dialect, array $schema = []): string
    {
        $dialect = SqlDialect::normalize($dialect);
        if ($dialect === SqlDialect::SQLITE) {
            return $sql;
        }
        $parts = self::splitStatements($sql);
        if (count($parts) <= 1) {
            return self::translateOne($parts[0] ?? $sql, $dialect, $schema);
        }
        $out = [];
        foreach ($parts as $part) {
            if (trim($part) === '') {
                continue;
            }
            $out[] = self::translateOne($part, $dialect, $schema);
        }
        return implode(";\n", $out);
    }

    /**
     * @param array<string,array<string,string>> $schema
     */
    private static function translateOne(string $sql, string $dialect, array $schema): string
    {
        $sql = rtrim($sql);
        if (str_ends_with($sql, ';')) {
            $sql = rtrim(substr($sql, 0, -1));
        }

        // PRAGMA table_info(...) is used by MediaService for additive columns.
        $pragma = self::translatePragma($sql, $dialect);
        if ($pragma !== null) {
            return $pragma;
        }

        // Version probe / diagnostics queries.
        if ($dialect === SqlDialect::MYSQL) {
            $sql = preg_replace('/\bsqlite_version\s*\(\s*\)/i', 'VERSION()', $sql) ?? $sql;
        } else {
            $sql = preg_replace('/\bsqlite_version\s*\(\s*\)/i', "current_setting('server_version')", $sql) ?? $sql;
        }

        // Transaction start equivalents.
        if (preg_match('/^\s*BEGIN\s+(?:IMMEDIATE|EXCLUSIVE|DEFERRED)\b/i', $sql)) {
            $keyword = $dialect === SqlDialect::MYSQL ? 'START TRANSACTION' : 'BEGIN';
            $sql = preg_replace('/^\s*BEGIN\s+(?:IMMEDIATE|EXCLUSIVE|DEFERRED)\b/i', $keyword, $sql, 1) ?? $sql;
        }

        // sqlite_master catalog queries -> information_schema.tables.
        if (preg_match('/\bFROM\s+sqlite_master\b/i', $sql)) {
            if ($dialect === SqlDialect::MYSQL) {
                $derived = "(SELECT table_name AS name, 'table' AS type, NULL AS sql FROM information_schema.tables WHERE table_schema = DATABASE()) AS _schema_tables";
            } else {
                $derived = "(SELECT table_name AS name, 'table' AS type, NULL::text AS sql FROM information_schema.tables WHERE table_schema = current_schema()) AS _schema_tables";
            }
            $sql = preg_replace('/\bFROM\s+sqlite_master\b/i', 'FROM ' . $derived, $sql) ?? $sql;
        }

        // FTS5 virtual tables cannot exist outside SQLite: use a plain table so
        // startup/schema creation succeeds. MATCH queries will still fail on
        // MySQL/PostgreSQL and callers must disable FTS search there.
        $sql = self::translateVirtualTable($sql);

        // INSERT OR REPLACE ...
        if (preg_match('/^\s*INSERT\s+OR\s+REPLACE\s+INTO\b/i', $sql)) {
            if ($dialect === SqlDialect::MYSQL) {
                $sql = preg_replace('/^(\s*)INSERT\s+OR\s+REPLACE\s+INTO\b/i', '$1REPLACE INTO', $sql, 1) ?? $sql;
            } else {
                $sql = self::translateInsertOrReplacePg($sql);
            }
        } elseif (preg_match('/^\s*INSERT\s+OR\s+IGNORE\s+INTO\b/i', $sql)) {
            if ($dialect === SqlDialect::MYSQL) {
                $sql = preg_replace('/^(\s*)INSERT\s+OR\s+IGNORE\s+INTO\b/i', '$1INSERT IGNORE INTO', $sql, 1) ?? $sql;
            } else {
                $sql = preg_replace('/^(\s*)INSERT\s+OR\s+IGNORE\s+INTO\b/i', '$1INSERT INTO', $sql, 1) ?? $sql;
                if (!preg_match('/\bON\s+CONFLICT\b/i', $sql)) {
                    $sql .= ' ON CONFLICT DO NOTHING';
                }
            }
        }

        // Upsert syntax.
        if ($dialect === SqlDialect::MYSQL) {
            $sql = self::translateOnConflictMysql($sql);
        }

        // DDL translations.
        if ($dialect === SqlDialect::MYSQL) {
            $sql = self::translateMysqlDdl($sql, $schema);
        } else {
            $sql = self::translatePgDdl($sql);
        }

        // SQLite rowid pseudo-column: every table touched by the services has
        // an "id" primary key, which is the portable ordering column.
        $sql = preg_replace('/\browid\b/i', '"id"', $sql) ?? $sql;

        // COLLATE NOCASE -> LOWER(identifier) for deterministic behavior on
        // MySQL (regardless of default collation) and PostgreSQL.
        $sql = preg_replace(
            '/((?:"(?:[^"]|"")+"|`[^`]+`|[A-Za-z_][A-Za-z0-9_.]*))\s+COLLATE\s+NOCASE\b/i',
            'LOWER($1)',
            $sql
        ) ?? $sql;
        $sql = preg_replace('/\s+COLLATE\s+NOCASE\b/i', '', $sql) ?? $sql;

        return $sql;
    }

    private static function translatePragma(string $sql, string $dialect): ?string
    {
        if (!preg_match('/^\s*PRAGMA\s+(?:table_info|table_xinfo)\s*\(\s*(?:"((?:[^"]|"")*)"|\'((?:[^\']|\'\')*)\'|([A-Za-z0-9_$.]+))\s*\)\s*;?\s*$/i', $sql, $m)) {
            return null;
        }
        $table = '';
        if (($m[1] ?? '') !== '') {
            $table = str_replace('""', '"', $m[1]);
        } elseif (($m[2] ?? '') !== '') {
            $table = str_replace("''", "'", $m[2]);
        } else {
            $table = (string) ($m[3] ?? '');
        }
        $lit = str_replace("'", "''", $table);
        if ($dialect === SqlDialect::MYSQL) {
            return "SELECT COLUMN_NAME AS name, DATA_TYPE AS type, ORDINAL_POSITION - 1 AS cid, "
                . "CASE WHEN IS_NULLABLE = 'NO' THEN 1 ELSE 0 END AS notnull, "
                . "COLUMN_DEFAULT AS dflt_value, CASE WHEN COLUMN_KEY = 'PRI' THEN 1 ELSE 0 END AS pk "
                . "FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{$lit}' "
                . "ORDER BY ORDINAL_POSITION";
        }
        return "SELECT column_name AS name, data_type AS type, ordinal_position - 1 AS cid, "
            . "CASE WHEN is_nullable = 'NO' THEN 1 ELSE 0 END AS notnull, "
            . "column_default AS dflt_value, 0 AS pk "
            . "FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = '{$lit}' "
            . "ORDER BY ordinal_position";
    }

    private static function translateVirtualTable(string $sql): string
    {
        if (!preg_match('/^\s*CREATE\s+VIRTUAL\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?((?:"(?:[^"]|"")+"|`[^`]+`|[A-Za-z0-9_$.]+))\s+USING\s+\w+.*$/is', $sql, $m)) {
            return $sql;
        }
        $if = trim((string) ($m[1] ?? ''));
        $ifSql = $if !== '' ? 'IF NOT EXISTS ' : '';
        return 'CREATE TABLE ' . $ifSql . $m[2]
            . ' ("parent" TEXT, "name" TEXT, "is_dir" INTEGER, "size" INTEGER)';
    }

    private static function translateInsertOrReplacePg(string $sql): string
    {
        $pattern = '/^(\s*)INSERT\s+OR\s+REPLACE\s+INTO\s+((?:"(?:[^"]|"")+"|`[^`]+`|[A-Za-z0-9_$.]+))\s*\(([^)]*)\)\s*(.*)$/is';
        if (!preg_match($pattern, $sql, $m)) {
            return preg_replace('/^(\s*)INSERT\s+OR\s+REPLACE\s+INTO\b/i', '$1INSERT INTO', $sql, 1) ?? $sql;
        }
        $cols = self::extractIdentList($m[3]);
        $hasId = false;
        $sets = [];
        foreach ($cols as $col) {
            if (strtolower($col) === 'id') {
                $hasId = true;
                continue;
            }
            $quoted = '"' . str_replace('"', '""', $col) . '"';
            $sets[] = $quoted . '=excluded.' . $quoted;
        }
        if ($hasId) {
            $suffix = $sets === []
                ? 'ON CONFLICT ("id") DO NOTHING'
                : 'ON CONFLICT ("id") DO UPDATE SET ' . implode(', ', $sets);
        } else {
            $suffix = 'ON CONFLICT DO NOTHING';
        }
        return $m[1] . 'INSERT INTO ' . $m[2] . ' (' . $m[3] . ') ' . trim($m[4]) . ' ' . $suffix;
    }

    private static function translateOnConflictMysql(string $sql): string
    {
        // DO NOTHING has no direct MySQL equivalent; a no-op self assignment on
        // the first conflict column preserves duplicate-key suppression.
        $sql = preg_replace_callback(
            '/\bON\s+CONFLICT\s*(?:\(([^)]*)\))?\s*DO\s+NOTHING\b/is',
            static function (array $m): string {
                $cols = self::extractIdentList((string) ($m[1] ?? ''));
                $col = $cols[0] ?? 'id';
                $q = '`' . str_replace('`', '``', $col) . '`';
                return 'ON DUPLICATE KEY UPDATE ' . $q . '=' . $q;
            },
            $sql
        ) ?? $sql;

        return preg_replace_callback(
            '/\bON\s+CONFLICT\s*\(([^)]*)\)\s*DO\s+UPDATE\s+SET\s+(.*)$/is',
            static function (array $m): string {
                $assignments = self::splitTopLevel($m[2], ',');
                $out = [];
                foreach ($assignments as $assignment) {
                    if (trim($assignment) === '') {
                        continue;
                    }
                    if (preg_match(
                        '/^\s*("(?:[^"]|"")+"|`[^`]+`|[A-Za-z_][A-Za-z0-9_]*)\s*=\s*excluded\.("(?:[^"]|"")+"|`[^`]+`|[A-Za-z_][A-Za-z0-9_]*)\s*$/i',
                        $assignment,
                        $mm
                    )) {
                        $col = self::unquoteIdent($mm[1]);
                        $q = '`' . str_replace('`', '``', $col) . '`';
                        $out[] = $q . '=VALUES(' . $q . ')';
                    } else {
                        $out[] = trim($assignment);
                    }
                }
                return 'ON DUPLICATE KEY UPDATE ' . implode(', ', $out);
            },
            $sql
        ) ?? $sql;
    }

    /**
     * @param array<string,array<string,string>> $schema
     */
    private static function translateMysqlDdl(string $sql, array $schema): string
    {
        // Double-quoted default literals (SQLite tolerates DEFAULT "inherit").
        $sql = preg_replace('/\bDEFAULT\s+"([^"]*)"/i', "DEFAULT '$1'", $sql) ?? $sql;

        if (preg_match('/^\s*CREATE\s+TABLE\s+/i', $sql)) {
            $sql = self::translateMysqlCreateTable($sql);
        }

        // CREATE [UNIQUE] INDEX IF NOT EXISTS is unsupported on MySQL 8.
        if (preg_match('/^\s*CREATE\s+(?:UNIQUE\s+)?INDEX\b/i', $sql)) {
            $sql = self::translateMysqlCreateIndex($sql, $schema);
        }

        // ALTER TABLE ... ADD COLUMN TEXT DEFAULT '...' (and any remaining
        // CREATE TABLE column missed by the structured pass). Literal defaults
        // are dropped because MySQL cannot use them on LONGTEXT columns.
        $sql = preg_replace_callback(
            '/\bTEXT\b((?:\s+NOT\s+NULL)?)\s+DEFAULT\s+\'(?:[^\']|\'\')*\'/i',
            static fn (array $m): string => 'LONGTEXT' . $m[1],
            $sql
        ) ?? $sql;

        // AUTOINCREMENT -> AUTO_INCREMENT in the canonical column position.
        $sql = preg_replace(
            '/\b(integer|int)\s+PRIMARY\s+KEY\s+AUTOINCREMENT\b/i',
            '$1 AUTO_INCREMENT PRIMARY KEY',
            $sql
        ) ?? $sql;
        $sql = preg_replace('/\bAUTOINCREMENT\b/i', 'AUTO_INCREMENT', $sql) ?? $sql;

        return $sql;
    }

    private static function translateMysqlCreateTable(string $sql): string
    {
        $pattern = '/^(\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?)((?:"(?:[^"]|"")+"|`[^`]+`|[A-Za-z0-9_$.]+))(\s*)\((.*)\)(\s*)$/is';
        if (!preg_match($pattern, $sql, $m)) {
            return $sql;
        }
        $body = $m[4];
        $parts = self::splitTopLevel($body, ',');

        // First pass: find columns that take part in a PRIMARY KEY or UNIQUE
        // constraint; MySQL cannot key a TEXT/BLOB column without a prefix.
        $indexed = [];
        foreach ($parts as $part) {
            $trim = ltrim($part);
            if ($trim === '') {
                continue;
            }
            if (preg_match('/^(PRIMARY\s+KEY|UNIQUE\b|CONSTRAINT\b|FOREIGN\s+KEY|CHECK\b|KEY\b|INDEX\b)/i', $trim)) {
                if (preg_match_all('/(?:PRIMARY\s+KEY|UNIQUE(?:\s+(?:KEY|INDEX))?(?:\s+(?:"(?:[^"]|"")+"|`[^`]+`|[A-Za-z_][A-Za-z0-9_]*))?)\s*\(([^)]*)\)/i', $trim, $cm)) {
                    foreach ($cm[1] as $colList) {
                        foreach (self::extractIdentList($colList) as $col) {
                            $indexed[strtolower($col)] = true;
                        }
                    }
                }
                continue;
            }
            if (preg_match('/^("(?:[^"]|"")+"|`[^`]+`|[A-Za-z_][A-Za-z0-9_]*)\s+/', $trim, $im)) {
                $col = strtolower(self::unquoteIdent($im[1]));
                if (preg_match('/\b(?:PRIMARY\s+KEY|UNIQUE)\b/i', $trim)) {
                    $indexed[$col] = true;
                }
            }
        }

        $outParts = [];
        foreach ($parts as $part) {
            $trim = ltrim($part);
            if ($trim === '') {
                $outParts[] = $part;
                continue;
            }
            if (preg_match('/^(PRIMARY\s+KEY|UNIQUE\b|CONSTRAINT\b|FOREIGN\s+KEY|CHECK\b|KEY\b|INDEX\b)/i', $trim)) {
                $outParts[] = $part;
                continue;
            }
            if (!preg_match('/^(\s*)("(?:[^"]|"")+"|`[^`]+`|[A-Za-z_][A-Za-z0-9_]*)(\s+)([A-Za-z]+)\b(.*)$/s', $part, $cm)) {
                $outParts[] = $part;
                continue;
            }
            $leading = $cm[1];
            $name = $cm[2];
            $space = $cm[3];
            $type = $cm[4];
            $rest = $cm[5];
            $colKey = strtolower(self::unquoteIdent($name));
            $typeLower = strtolower($type);

            $isText = in_array($typeLower, ['text', 'tinytext', 'mediumtext', 'longtext', 'blob', 'tinyblob', 'mediumblob', 'longblob'], true);
            if ($isText && isset($indexed[$colKey])) {
                // Indexed text must be bounded (and present in the observed schema
                // so CREATE INDEX can add a prefix when needed).
                $type = 'VARCHAR(512)';
            } elseif ($isText && preg_match('/\bDEFAULT\s+\'/i', $rest)) {
                // MySQL cannot use a literal default on TEXT/BLOB columns. Large
                // non-indexed fields (plugin scripts, media descriptions/posters,
                // etc.) must stay LONGTEXT, so drop the literal default rather
                // than truncating them to VARCHAR(255).
                $type = 'LONGTEXT';
                $rest = preg_replace('/\s+DEFAULT\s+\'(?:[^\']|\'\')*\'/i', '', $rest, 1) ?? $rest;
            }
            $outParts[] = $leading . $name . $space . $type . $rest;
        }

        return $m[1] . $m[2] . $m[3] . '(' . implode(',', $outParts) . ')' . $m[5];
    }

    /**
     * @param array<string,array<string,string>> $schema
     */
    private static function translateMysqlCreateIndex(string $sql, array $schema): string
    {
        $sql = preg_replace('/^(\s*CREATE\s+(?:UNIQUE\s+)?INDEX)\s+IF\s+NOT\s+EXISTS\s+/i', '$1 ', $sql, 1) ?? $sql;
        $pattern = '/^(\s*CREATE\s+(?:UNIQUE\s+)?INDEX\s+)((?:"(?:[^"]|"")+"|`[^`]+`|\S+))(\s+ON\s+)((?:"(?:[^"]|"")+"|`[^`]+`|\S+))(\s*\()([^)]*)(\)\s*)$/is';
        if (!preg_match($pattern, $sql, $m)) {
            return $sql;
        }
        $tableKey = strtolower(self::unquoteIdent($m[4]));
        $cols = self::splitTopLevel($m[6], ',');
        $outCols = [];
        foreach ($cols as $col) {
            if (trim($col) === '') {
                continue;
            }
            if (preg_match('/^(\s*)("(?:[^"]|"")+"|`[^`]+`|[A-Za-z_][A-Za-z0-9_]*)(\s*(?:\(\s*\d+\s*\))?\s*)$/', $col, $cm)) {
                $ident = $cm[2];
                $suffix = $cm[3];
                $colKey = strtolower(self::unquoteIdent($ident));
                $type = $schema[$tableKey][$colKey] ?? '';
                if (trim($suffix) === '' && in_array($type, ['text', 'tinytext', 'mediumtext', 'longtext', 'blob', 'tinyblob', 'mediumblob', 'longblob'], true)) {
                    $suffix = '(191)';
                }
                $outCols[] = $cm[1] . $ident . $suffix;
            } else {
                $outCols[] = $col;
            }
        }
        return $m[1] . $m[2] . $m[3] . $m[4] . $m[5] . implode(', ', $outCols) . $m[7];
    }

    private static function translatePgDdl(string $sql): string
    {
        $sql = preg_replace('/\bDEFAULT\s+"([^"]*)"/i', "DEFAULT '$1'", $sql) ?? $sql;
        $sql = preg_replace('/\bDEFAULT\s+true\b/i', 'DEFAULT 1', $sql) ?? $sql;
        $sql = preg_replace('/\bDEFAULT\s+false\b/i', 'DEFAULT 0', $sql) ?? $sql;
        $sql = preg_replace(
            '/\b(integer|int)\s+PRIMARY\s+KEY\s+AUTOINCREMENT\b/i',
            'SERIAL PRIMARY KEY',
            $sql
        ) ?? $sql;
        $sql = preg_replace('/\bAUTOINCREMENT\b/i', '', $sql) ?? $sql;
        return $sql;
    }

    private function rememberSchema(string $sql): void
    {
        if (!preg_match('/^\s*CREATE\s+(VIRTUAL\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?((?:"(?:[^"]|"")+"|`[^`]+`|[A-Za-z0-9_$.]+))/i', $sql, $m)) {
            return;
        }
        $table = strtolower(self::unquoteIdent($m[2]));
        if (($m[1] ?? '') !== '') {
            $this->schema[$table] = ['parent' => 'text', 'name' => 'text', 'is_dir' => 'integer', 'size' => 'integer'];
            return;
        }
        $open = strpos($sql, '(');
        $close = strrpos($sql, ')');
        if ($open === false || $close === false || $close <= $open) {
            return;
        }
        $body = substr($sql, $open + 1, $close - $open - 1);
        $cols = [];
        foreach (self::splitTopLevel($body, ',') as $part) {
            if (preg_match('/^\s*("(?:[^"]|"")+"|`[^`]+`|[A-Za-z_][A-Za-z0-9_]*)\s+([A-Za-z]+)\b/', $part, $cm)) {
                $trim = ltrim($part);
                if (preg_match('/^(PRIMARY\s+KEY|UNIQUE\b|CONSTRAINT\b|FOREIGN\s+KEY|CHECK\b|KEY\b|INDEX\b)/i', $trim)) {
                    continue;
                }
                $cols[strtolower(self::unquoteIdent($cm[1]))] = strtolower($cm[2]);
            }
        }
        if ($cols !== []) {
            $this->schema[$table] = $cols;
        }
    }

    private function isIgnorableDdlError(PDOException $e, string $originalSql): bool
    {
        if ($this->dialect !== SqlDialect::MYSQL) {
            return false;
        }
        if (!preg_match('/^\s*CREATE\s+(?:UNIQUE\s+)?INDEX\s+IF\s+NOT\s+EXISTS\b/i', $originalSql)) {
            return false;
        }
        $driverCode = $e->errorInfo[1] ?? null;
        return $driverCode === 1061 || stripos($e->getMessage(), 'Duplicate key name') !== false;
    }

    /** @return array<int,string> */
    private static function splitStatements(string $sql): array
    {
        return self::splitTopLevel($sql, ';');
    }

    /** @return array<int,string> */
    private static function splitTopLevel(string $s, string $delim): array
    {
        $out = [];
        $cur = '';
        $depth = 0;
        $quote = null;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];
            if ($quote !== null) {
                $cur .= $ch;
                if ($ch === $quote) {
                    if ($i + 1 < $len && $s[$i + 1] === $quote) {
                        $cur .= $s[++$i];
                    } else {
                        $quote = null;
                    }
                } elseif ($ch === '\\' && $quote !== '`' && $i + 1 < $len) {
                    $cur .= $s[++$i];
                }
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $cur .= $ch;
                continue;
            }
            if ($ch === '(') {
                $depth++;
                $cur .= $ch;
                continue;
            }
            if ($ch === ')') {
                $depth--;
                $cur .= $ch;
                continue;
            }
            if ($ch === $delim && $depth === 0) {
                $out[] = $cur;
                $cur = '';
                continue;
            }
            $cur .= $ch;
        }
        if (trim($cur) !== '' || $out === []) {
            $out[] = $cur;
        }
        return $out;
    }

    private static function unquoteIdent(string $ident): string
    {
        $ident = trim($ident);
        $len = strlen($ident);
        if ($len >= 2) {
            $first = $ident[0];
            $last = $ident[$len - 1];
            if (($first === '"' && $last === '"') || ($first === '`' && $last === '`')) {
                $inner = substr($ident, 1, -1);
                return str_replace($first . $first, $first, $inner);
            }
        }
        return $ident;
    }

    /** @return array<int,string> */
    private static function extractIdentList(string $list): array
    {
        $out = [];
        foreach (self::splitTopLevel($list, ',') as $item) {
            if (preg_match('/^\s*("(?:[^"]|"")+"|`(?:[^`]|``)+`|[A-Za-z_][A-Za-z0-9_]*)/', $item, $m)) {
                $out[] = self::unquoteIdent($m[1]);
            }
        }
        return $out;
    }
}

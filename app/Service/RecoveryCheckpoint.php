<?php
declare(strict_types=1);

namespace Luna\Service;

use PDO;
use RuntimeException;

/** Evidence for frozen, isolated copies only. Never restores data or authorizes a switch. */
final class RecoveryCheckpoint
{
    private const FORMAT = 'luna2-recovery-v1';
    private const PARTS = ['database', 'storage'];

    public static function capture(PDO $db, string $storage, string $phase): array
    {
        if (!in_array($phase, ['before-update', 'frozen-reference', 'restored-candidate'], true)
            || $db->inTransaction()) {
            throw new RuntimeException('Contesto di verifica non valido.');
        }
        // The operator must stop writers before capturing DB and files.
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            [$instance, $database] = self::database($db);
            $files = self::storage($storage);
        } finally {
            $db->rollBack();
        }
        return [
            'format' => self::FORMAT,
            'phase' => $phase,
            'instance' => hash('sha256', $instance),
            'database' => $database,
            'storage' => $files,
        ];
    }

    /** Compare against the final frozen state, not just against the backup. */
    public static function compare(array $before, array $reference, array $candidate): array
    {
        self::validate($before, 'before-update');
        self::validate($reference, 'frozen-reference');
        self::validate($candidate, 'restored-candidate');
        if ($before['instance'] !== $reference['instance'] || $reference['instance'] !== $candidate['instance']) {
            throw new RuntimeException('Checkpoint di installazioni diverse.');
        }
        $delta = $different = [];
        foreach (self::PARTS as $part) {
            $delta[$part] = self::changed($before[$part], $reference[$part]);
            $different[$part] = self::changed($reference[$part], $candidate[$part]);
        }
        return [
            'status' => array_sum($different) === 0 ? 'MATCH_FROZEN_REFERENCE' : 'BLOCKED_DIFFERENT_FROM_FROZEN_REFERENCE',
            'changed_objects_since_backup' => $delta,
            'different_objects_in_candidate' => $different,
        ];
    }

    private static function database(PDO $db): array
    {
        // Do not silently interpret unsupported schema objects as base tables.
        foreach (['VIEWS'=>'TABLE_SCHEMA', 'TRIGGERS'=>'TRIGGER_SCHEMA', 'ROUTINES'=>'ROUTINE_SCHEMA',
            'EVENTS'=>'EVENT_SCHEMA'] as $object => $scope) {
            $catalog = $db->query("SELECT COUNT(*) FROM information_schema.{$object} WHERE {$scope}=DATABASE()");
            $count = (int) $catalog->fetchColumn();
            $catalog->closeCursor();
            if ($count !== 0) {
                throw new RuntimeException('Schema con oggetti non supportati: verifica manuale richiesta.');
            }
        }
        $tables = $db->query(
            'SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
             ORDER BY TABLE_NAME LIMIT 513'
        )->fetchAll(PDO::FETCH_ASSOC);
        if (count($tables) > 512) {
            throw new RuntimeException('Limite di inventario tabelle superato.');
        }
        $names = array_column($tables, 'TABLE_NAME');
        foreach (['instance_identity', 'migrations', 'documents', 'journal_entries', 'payments', 'audit_logs'] as $required) {
            if (!in_array($required, $names, true)) {
                throw new RuntimeException('Copia incompleta: mancano tabelle essenziali di Luna2.');
            }
        }
        $identities = $db->query('SELECT installation_uuid FROM instance_identity LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
        if (count($identities) !== 1 || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', (string) $identities[0])) {
            throw new RuntimeException('Identità installazione mancante o non valida.');
        }

        $keys = $db->prepare(
            "SELECT COLUMN_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX"
        );
        $result = [];
        $deadline = hrtime(true) + 60_000_000_000;
        foreach ($tables as $table) {
            if ($table['TABLE_TYPE'] !== 'BASE TABLE' || strcasecmp((string) $table['ENGINE'], 'InnoDB') !== 0) {
                throw new RuntimeException('Copia con tabelle non InnoDB: verifica manuale richiesta.');
            }
            $name = $table['TABLE_NAME'];
            $quoted = self::identifier($name);
            $definition = $db->query("SHOW CREATE TABLE {$quoted}");
            $ddl = $definition->fetch(PDO::FETCH_NUM);
            $definition->closeCursor();
            if (!is_string($ddl[1] ?? null)) {
                throw new RuntimeException('Impossibile verificare lo schema di una tabella.');
            }
            $keys->execute([$name]);
            $primary = $keys->fetchAll(PDO::FETCH_COLUMN);
            if ($primary === []) {
                throw new RuntimeException('Tabella priva di chiave primaria: confronto non disponibile.');
            }
            $order = implode(',', array_map(self::identifier(...), $primary));
            $rows = $db->query("SELECT * FROM {$quoted} ORDER BY {$order}");
            $count = 0;
            $digest = hash_init('sha256');
            hash_update($digest, $ddl[1] . "\0");
            while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                if (++$count > 1_000_000 || hrtime(true) > $deadline) {
                    throw new RuntimeException('Limite di verifica database superato.');
                }
                foreach ($row as $value) {
                    if ($value === null) {
                        hash_update($digest, 'N');
                    } else {
                        $bytes = (string) $value;
                        hash_update($digest, 'V' . strlen($bytes) . ':');
                        hash_update($digest, $bytes);
                    }
                }
                hash_update($digest, "\0");
            }
            $rows->closeCursor();
            $result[hash('sha256', 'table:' . $name)] = hash_final($digest);
        }
        return [$identities[0], $result];
    }

    private static function identifier(string $value): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $value)) {
            throw new RuntimeException('Identificatore di schema non supportato.');
        }
        return chr(96) . $value . chr(96);
    }

    private static function storage(string $storage): array
    {
        $root = realpath($storage);
        if ($root === false || !is_dir($root) || is_link($storage)) {
            throw new RuntimeException('Copia dello storage non disponibile.');
        }
        foreach (['imports', 'private', 'exports'] as $name) {
            if (!is_dir($root . DIRECTORY_SEPARATOR . $name)) {
                throw new RuntimeException('Copia dello storage incompleta.');
            }
        }
        $tree = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        $result = [];
        $deadline = hrtime(true) + 60_000_000_000;
        foreach ($tree as $entry) {
            $path = $entry->getPathname();
            $resolved = $entry->getRealPath();
            if (count($result) >= 100000 || hrtime(true) > $deadline) {
                throw new RuntimeException('Limite di verifica storage superato.');
            }
            if ($entry->isLink() || $resolved === false || $resolved !== $path
                || !str_starts_with($resolved, $root . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('Elemento storage non regolare o collegamento non supportato.');
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($root) + 1));
            if ($entry->isDir()) {
                $digest = hash('sha256', 'dir');
            } elseif ($entry->isFile() && is_readable($path)) {
                $digest = hash_file('sha256', $path);
                if ($digest === false) {
                    throw new RuntimeException('File storage non leggibile.');
                }
            } else {
                throw new RuntimeException('Elemento storage non leggibile.');
            }
            $result[hash('sha256', ($entry->isDir() ? 'dir:' : 'file:') . $relative)] = $digest;
        }
        return $result;
    }

    private static function validate(array $checkpoint, string $phase): void
    {
        if (($checkpoint['format'] ?? null) !== self::FORMAT || ($checkpoint['phase'] ?? null) !== $phase
            || !self::isDigest($checkpoint['instance'] ?? null)) {
            throw new RuntimeException('Formato o fase del checkpoint non valida.');
        }
        foreach (self::PARTS as $part) {
            if (!is_array($checkpoint[$part] ?? null) || count($checkpoint[$part]) < 3) {
                throw new RuntimeException('Checkpoint incompleto.');
            }
            foreach ($checkpoint[$part] as $key => $value) {
                if (!self::isDigest($key) || !self::isDigest($value)) {
                    throw new RuntimeException('Impronta del checkpoint non valida.');
                }
            }
        }
    }

    private static function isDigest(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private static function changed(array $left, array $right): int
    {
        return count(array_diff_assoc($left, $right)) + count(array_diff_key($right, $left));
    }
}

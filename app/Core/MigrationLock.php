<?php

declare(strict_types=1);

namespace Luna\Core;

use PDO;
use RuntimeException;
use Throwable;

final class MigrationLock
{
    public static function acquire(PDO $db): string
    {
        $database = (string) $db->query('SELECT DATABASE()')->fetchColumn();
        if ($database === '') {
            throw new RuntimeException('Nessun database selezionato per la migrazione.');
        }

        // Advisory locks belong to the server session, survive DDL commits and
        // are shared only by runners operating on the same logical database.
        $name = 'luna2:migrate:' . substr(hash('sha256', strtolower($database)), 0, 48);
        $statement = $db->prepare('SELECT GET_LOCK(?, 0)');
        $statement->execute([$name]);
        $result = $statement->fetchColumn();
        $statement->closeCursor();
        if ((int) $result !== 1) {
            if ($result === 0 || $result === '0') {
                throw new RuntimeException('Migrazione già in esecuzione per questo database. Riprova dopo il termine.');
            }
            throw new RuntimeException('Impossibile acquisire il lock della migrazione.');
        }
        return $name;
    }

    public static function release(PDO $db, string $name): void
    {
        try {
            $statement = $db->prepare('SELECT RELEASE_LOCK(?)');
            $statement->execute([$name]);
            $statement->closeCursor();
        } catch (Throwable) {
            // A lost connection already releases its locks. Do not mask the
            // original migration exception while unwinding.
            error_log('Luna2: impossibile rilasciare il lock di migrazione.');
        }
    }
}

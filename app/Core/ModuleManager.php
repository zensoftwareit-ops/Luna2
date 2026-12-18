<?php

declare(strict_types=1);

namespace Luna\Core;

use PDO;
use PDOException;
use Throwable;

final class ModuleManager
{
    private ?array $states = null;

    public function __construct(
        private readonly PDO $db,
        private readonly array $catalog,
        private readonly int $organizationId,
    ) {
    }

    public function all(): array
    {
        if ($this->states !== null) {
            return $this->states;
        }

        $overrides = [];
        $configurationAvailable = true;
        if ($this->organizationId > 0) {
            try {
                $statement = $this->db->prepare('SELECT module_key, enabled FROM module_settings WHERE organization_id = ?');
                $statement->execute([$this->organizationId]);
                foreach ($statement->fetchAll() as $row) {
                    $overrides[(string) $row['module_key']] = (bool) $row['enabled'];
                }
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1146) {
                    throw $exception;
                }
                // Incomplete schema: keep setup visible, but do not assume modules are on.
                $configurationAvailable = false;
            }
        }

        $this->states = [];
        foreach ($this->catalog as $key => $feature) {
            $configured = $configurationAvailable && ($overrides[$key] ?? (bool) ($feature['default'] ?? true));
            $this->states[$key] = $feature + [
                'key' => $key,
                'configured_enabled' => $configured,
                'enabled' => $configured,
            ];
        }
        return $this->states;
    }

    public function enabled(string $key): bool
    {
        return (bool) ($this->all()[$key]['enabled'] ?? false);
    }

    public function operationallyEnabled(string $key): bool
    {
        return $this->enabled($key);
    }

    public function update(array $enabledKeys): void
    {
        $enabledLookup = array_fill_keys($enabledKeys, true);
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'INSERT INTO module_settings (organization_id, module_key, enabled, created_at, updated_at)
                 VALUES (?, ?, ?, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), updated_at = NOW()'
            );
            foreach (array_keys($this->catalog) as $key) {
                $statement->execute([$this->organizationId, $key, isset($enabledLookup[$key]) ? 1 : 0]);
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
        $this->states = null;
    }
}

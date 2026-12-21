<?php

declare(strict_types=1);

namespace Luna\Service;

use InvalidArgumentException;
use PDO;

/** Advisory only: never changes party data or references. */
final class PartyReviewService
{
    public const GROUPS_PER_PAGE = 20;
    public const MEMBERS_PER_GROUP = 20;
    public const IDENTIFIERS = ['vat_number' => 'Partita IVA', 'tax_code' => 'Codice fiscale'];

    public function __construct(private readonly PDO $db, private readonly int $organizationId)
    {
    }

    /** @return array{groups:array, more:bool} */
    public function scan(string $table, string $field, int $page = 1): array
    {
        if (!in_array($table, ['customers', 'suppliers'], true) || !isset(self::IDENTIFIERS[$field])) {
            throw new InvalidArgumentException('Archivio o identificativo non disponibile.');
        }
        if ($page < 1 || $page > 500) {
            throw new InvalidArgumentException('Pagina del controllo non valida.');
        }
        // Only ASCII separators are ignored. No fuzzy matching, country inference or tax validation.
        $key = "CAST(UPPER(REPLACE(REPLACE(REPLACE(TRIM(`{$field}`), ' ', ''), '.', ''), '-', '')) AS BINARY)";
        $offset = ($page - 1) * self::GROUPS_PER_PAGE;
        $query = $this->db->prepare(
            "WITH normalized AS (
                SELECT id, code, business_name, country_code, active, {$key} AS match_key FROM `{$table}`
                 WHERE organization_id = ? AND `{$field}` IS NOT NULL
            ), candidates AS (
                SELECT match_key, COUNT(*) AS members FROM normalized
                 WHERE match_key REGEXP '^[A-Z0-9]{5,32}$'
                 GROUP BY match_key HAVING COUNT(*) > 1 ORDER BY match_key LIMIT " . (self::GROUPS_PER_PAGE + 1) . " OFFSET {$offset}
            ), ranked AS (
                SELECT n.*, c.members, ROW_NUMBER() OVER (PARTITION BY n.match_key ORDER BY n.active DESC, n.id) AS position_in_group
                  FROM normalized n JOIN candidates c ON c.match_key = n.match_key
            )
            SELECT id, code, business_name, country_code, active, match_key, members FROM ranked
             WHERE position_in_group <= " . self::MEMBERS_PER_GROUP . " ORDER BY match_key, position_in_group"
        );
        $query->execute([$this->organizationId]);
        $groups = [];
        $more = false;
        foreach ($query as $row) {
            $identifier = (string) $row['match_key'];
            if (!isset($groups[$identifier]) && count($groups) >= self::GROUPS_PER_PAGE) {
                $more = true;
                break;
            }
            $groups[$identifier]['identifier'] = $identifier;
            $groups[$identifier]['total'] = (int) $row['members'];
            $groups[$identifier]['records'][] = $row;
        }
        return ['groups' => array_values($groups), 'more' => $more];
    }
}

<?php

declare(strict_types=1);

namespace Luna\Service;

use Luna\Core\ModuleManager;
use Luna\Core\PermissionGate;
use PDO;
use RuntimeException;
use Throwable;

final class ReleaseNotes
{
    public const CATEGORIES = [
        'feature' => 'Nuova funzionalità', 'improvement' => 'Miglioramento',
        'fix' => 'Correzione', 'important' => 'Comunicazione importante',
    ];
    private const AUDIENCES = [
        'anagraphics' => ['anagraphics.read'],
        'ecommerce' => ['ecommerce.read'],
        'sales' => ['sales.read', 'sales.write', 'sales.export'],
        'purchases' => ['purchases.read', 'purchases.write', 'purchases.export'],
        'imports' => ['imports.read', 'imports.write'],
        'accounting' => ['accounting.read', 'accounting.export', 'accounting.write'],
        'vehicles' => ['vehicles.read'],
        'rental' => ['rental.read'],
    ];
    private const TARGETS = [
        'whats-new' => ['feature', '/help/whats-new', null, 'workspace.read'],
        'navigation' => ['guide', '/help/guide#navigazione', null, 'workspace.read'],
        'lists-documentation' => ['documentation', '/help/guide#elenchi', null, 'workspace.read'],
        'imports' => ['guide', '/help/guide#importazioni', 'imports', 'imports.read'],
        'sales-invoices' => ['feature', '/documents/invoices', 'sales', 'sales.read'],
        'purchase-invoices' => ['feature', '/documents/purchase-invoices', 'purchases', 'purchases.read'],
        'vehicles' => ['feature', '/operations/vehicles', 'vehicles', 'vehicles.read'],
        'fleet-rental' => ['feature', '/operations/rental/planning', 'rental', 'rental.read'],
    ];

    public static function importsAudience(string $role): bool
    {
        return in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'MANAGER', 'OPERATOR'], true);
    }

    public function __construct(private readonly PDO $db, private readonly array $config, private readonly string $directory)
    {
    }

    private static function check(bool $valid): void
    {
        if (!$valid) {
            throw new RuntimeException('Catalogo novità non valido.');
        }
    }

    private static function json(string $file, int $max): array
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException('Catalogo novità non disponibile.');
        }
        $raw = @file_get_contents($file, false, null, 0, $max + 1);
        self::check(is_string($raw) && strlen($raw) <= $max);
        $value = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
        self::check(is_array($value));
        return $value;
    }

    private static function fields(array $value, array $required, array $optional = []): void
    {
        self::check(!array_diff($required, array_keys($value)) && !array_diff(array_keys($value), [...$required, ...$optional]));
    }

    private static function label(mixed $value, int $max): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= $max && !preg_match('/[\x00-\x1F<>]/u', $value);
    }

    /** Runtime skips a damaged historical file; packaging validates the entire catalog strictly. */
    public static function catalog(string $directory, string $appVersion, bool $strict = false): array
    {
        $manifest = self::json($directory . '/manifest.json', 8192);
        self::fields($manifest, ['schema_version', 'app_version', 'first_announcement_order', 'current_release', 'releases']);
        self::check($manifest['schema_version'] === 1 && $manifest['app_version'] === $appVersion
            && is_int($manifest['first_announcement_order']) && $manifest['first_announcement_order'] >= 1
            && is_array($manifest['releases']) && array_is_list($manifest['releases']) && count($manifest['releases']) <= 128);
        $releases = $orders = $versions = [];
        $current = $manifest['current_release'];
        self::check($current === null || (is_string($current) && $current === end($manifest['releases'])));
        $lastOrder = 0;
        $lastDate = '';
        foreach ($manifest['releases'] as $id) {
            try {
                self::check(is_string($id) && preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $id) === 1 && !isset($releases[$id]));
                $release = self::json($directory . '/' . $id . '.json', 48000);
                self::fields($release, ['schema_version', 'release_id', 'display_version', 'release_order', 'published_on', 'entries']);
                $order = $release['release_order'];
                $date = $release['published_on'];
                $dateParts = is_string($date) && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $date, $parts) ? $parts : null;
                self::check($release['schema_version'] === 1 && $id === $release['release_id']
                    && is_int($order) && $order > $lastOrder && !isset($orders[$order])
                    && self::label($release['display_version'], 30) && !isset($versions[$release['display_version']])
                    && $dateParts !== null && checkdate((int) $dateParts[2], (int) $dateParts[3], (int) $dateParts[1]) && $date >= $lastDate
                    && is_array($release['entries']) && array_is_list($release['entries']) && count($release['entries']) <= 20);
                $entries = [];
                foreach ($release['entries'] as $entry) {
                    self::check(is_array($entry));
                    self::fields($entry, ['entry_id', 'category', 'title', 'summary'], ['audience', 'links']);
                    self::check(is_string($entry['entry_id']) && preg_match('/\A[a-z0-9-]{1,64}\z/D', $entry['entry_id']) === 1
                        && !isset($entries[$entry['entry_id']]) && is_string($entry['category']) && isset(self::CATEGORIES[$entry['category']])
                        && self::label($entry['title'], 120) && self::label($entry['summary'], 700));
                    $entries[$entry['entry_id']] = true;
                    if (array_key_exists('audience', $entry)) {
                        self::check(is_array($entry['audience']));
                        self::fields($entry['audience'], ['module', 'permission']);
                        ['module' => $module, 'permission' => $permission] = $entry['audience'];
                        self::check(is_string($module) && is_string($permission) && in_array($permission, self::AUDIENCES[$module] ?? [], true));
                    }
                    $links = $entry['links'] ?? [];
                    self::check(is_array($links) && array_is_list($links) && count($links) <= 3);
                    foreach ($links as $link) {
                        self::check(is_array($link));
                        self::fields($link, ['kind', 'target', 'label']);
                        self::check(is_string($link['target']) && isset(self::TARGETS[$link['target']])
                            && $link['kind'] === self::TARGETS[$link['target']][0] && self::label($link['label'], 80));
                    }
                }
                $orders[$order] = $versions[$release['display_version']] = true;
                $lastOrder = $order;
                $lastDate = $date;
                $releases[$id] = $release;
            } catch (Throwable $e) {
                if ($strict) {
                    throw $e;
                }
                error_log('Luna2: una versione delle novità non è leggibile.');
            }
        }
        return [
            'releases' => array_reverse($releases, true), 'first' => $manifest['first_announcement_order'],
            'current' => is_string($current) && isset($releases[$current]) ? $current : null,
            'ready_for_prompt' => $current === null || isset($releases[$current]),
        ];
    }

    public function available(int $userId, int $organizationId, bool $pending): array
    {
        $catalog = self::catalog($this->directory, $this->config['app']['version']);
        if ($pending && !$catalog['ready_for_prompt']) {
            return [];
        }
        $query = $this->db->prepare('SELECT u.role, u.created_at FROM users u JOIN organizations o ON o.id = ?
            WHERE u.id = ? AND u.active = 1 AND o.active = 1 AND (u.organization_id = o.id OR u.role = \'SUPERUSER\')');
        $query->execute([$organizationId, $userId]);
        $account = $query->fetch();
        if (!$account) {
            return [];
        }
        $gate = new PermissionGate($this->config['permissions']);
        $modules = new ModuleManager($this->db, $this->config['features'], $organizationId);
        $allowed = static fn (?string $module, string $permission): bool => $gate->allows($account['role'], $permission)
            && ($module !== 'imports' || self::importsAudience($account['role']))
            && (!in_array($module, ['sales', 'purchases'], true) || in_array($account['role'], ['OWNER','ADMIN','ACCOUNTANT','SALES','WAREHOUSE','VIEWER','MANAGER','OPERATOR'], true))
            && ($module === null || $modules->enabled($module));
        if (!$allowed(null, 'workspace.read')) {
            return [];
        }
        $seen = [];
        if ($pending) {
            $query = $this->db->prepare('SELECT release_id FROM release_acknowledgements WHERE user_id = ?');
            $query->execute([$userId]);
            $seen = array_fill_keys($query->fetchAll(PDO::FETCH_COLUMN), true);
        }
        $result = [];
        foreach ($catalog['releases'] as $id => $release) {
            if ($pending && (isset($seen[$id]) || $release['release_order'] < $catalog['first']
                || ($id !== $catalog['current'] && $release['published_on'] < substr((string) $account['created_at'], 0, 10)))) {
                continue;
            }
            $visible = [];
            foreach ($release['entries'] as $entry) {
                $audience = $entry['audience'] ?? null;
                if ($audience !== null && !$allowed($audience['module'], $audience['permission'])) {
                    continue;
                }
                $links = [];
                foreach ($entry['links'] ?? [] as $link) {
                    [, $url, $module, $permission] = self::TARGETS[$link['target']];
                    if ($allowed($module, $permission)) {
                        $links[] = ['url' => $url, 'label' => $link['label']];
                    }
                }
                unset($entry['audience']);
                $entry['links'] = $links;
                $entry['category_label'] = self::CATEGORIES[$entry['category']];
                $visible[] = $entry;
            }
            if ($visible) {
                $release['entries'] = $visible;
                $result[$id] = $release;
            }
        }
        return $result;
    }

    public function acknowledge(int $userId, int $organizationId, string $id): bool
    {
        $visible = $this->available($userId, $organizationId, false);
        if (!isset($visible[$id])) {
            return false;
        }
        $query = $this->db->prepare('INSERT INTO release_acknowledgements (user_id, release_id, seen_at)
            VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE seen_at = seen_at');
        $query->execute([$userId, $id]);
        return true;
    }
}

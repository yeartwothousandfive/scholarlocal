<?php
declare(strict_types=1);

/**
 * System Settings Helper
 * Reads and updates toggles stored in the `system_settings` table.
 */

/**
 * Load all system settings as a key => value map (cached per request).
 *
 * @return array<string, string>
 */
function get_all_settings(bool $refresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$refresh) {
        return $cache;
    }

    $cache = [];
    try {
        $pdo = get_db();
        $rows = $pdo->query('SELECT setting_key, setting_value FROM system_settings')->fetchAll();
        foreach ($rows as $row) {
            $cache[(string) $row['setting_key']] = (string) $row['setting_value'];
        }
    } catch (Throwable $ex) {
        error_log('[ScholarLocal Settings] ' . $ex->getMessage());
    }
    return $cache;
}

function get_setting(string $key, string $default = 'enabled'): string
{
    $all = get_all_settings();
    return $all[$key] ?? $default;
}

function is_setting_enabled(string $key, bool $default = true): bool
{
    $fallback = $default ? 'enabled' : 'disabled';
    return strtolower(get_setting($key, $fallback)) === 'enabled';
}

function set_setting(string $key, string $value): bool
{
    if ($key === 'schema_version') {
        return false;
    }
    $allowedValues = ['enabled', 'disabled'];
    if (!in_array($value, $allowedValues, true)) {
        return false;
    }
    $pdo = get_db();
    $stmt = $pdo->prepare('UPDATE system_settings SET setting_value = ?, updated_at = CURRENT_TIMESTAMP WHERE setting_key = ?');
    $stmt->execute([$value, $key]);
    get_all_settings(true);
    return $stmt->rowCount() > 0;
}
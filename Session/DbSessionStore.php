<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\Session;

use Matomo\Dependencies\McpServer\Mcp\Server\Session\SessionStoreInterface;
use Matomo\Dependencies\McpServer\Symfony\Component\Uid\Uuid;
use Piwik\Common;
use Piwik\Config;
use Piwik\Db;
use Piwik\Piwik;

class DbSessionStore implements SessionStoreInterface
{
    private const DEFAULT_TTL_SECONDS = 3600;
    private const GC_BATCH_SIZE = 1000;

    private string $tableName;
    private int $ttl;

    public function __construct(?int $ttlSeconds = null)
    {
        $this->tableName = Common::prefixTable(DbSessionTable::TABLE_NAME);
        $this->ttl = self::normalizeTtl($ttlSeconds) ?? self::resolveConfiguredTtl();
    }

    public static function resolveConfiguredTtl(): int
    {
        $configuredTtl = Config::getInstance()->McpServer['session_ttl'] ?? null;
        $ttl = self::normalizeTtl($configuredTtl);

        return $ttl ?? self::DEFAULT_TTL_SECONDS;
    }

    /**
     * Same existence rule as {@see read()} without fetching the data, since the SDK calls this
     * before every save. Expired rows are left for {@see gc()}.
     */
    public function exists(Uuid $id): bool
    {
        $sql = sprintf(
            'SELECT 1 FROM `%s` WHERE id = ? AND login = ? AND expires_at > ? AND data IS NOT NULL',
            $this->tableName,
        );

        return (bool) Db::fetchOne($sql, [$id->toRfc4122(), $this->resolveCurrentLogin(), time()]);
    }

    public function read(Uuid $id): string|false
    {
        $sql = sprintf(
            'SELECT data, expires_at FROM `%s` WHERE id = ? AND login = ?',
            $this->tableName,
        );

        $row = Db::fetchRow($sql, [$id->toRfc4122(), $this->resolveCurrentLogin()]);
        if (!$row) {
            return false;
        }

        if ((int) ($row['expires_at'] ?? 0) <= time()) {
            $this->destroy($id);
            return false;
        }

        if (!isset($row['data'])) {
            $this->destroy($id);
            return false;
        }

        return self::withOpeningPrincipal((string) $row['data']);
    }

    /**
     * `mcp/sdk` 0.10 records who opened a session under `_mcp.principal` and answers a session
     * without that entry with 404. This plugin passes the SDK no principal, so every session it
     * opens records `null`; a session stored by an older SDK, before the upgrade or by an older
     * worker during a rollout, gets the same `null` here instead of being dropped. Who may use a
     * session is decided by the login filter of every query in this store, not by that entry.
     */
    private static function withOpeningPrincipal(string $data): string
    {
        $decoded = json_decode($data, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return $data;
        }

        $sdkState = $decoded['_mcp'] ?? [];
        if (!is_array($sdkState) || array_key_exists('principal', $sdkState)) {
            return $data;
        }

        $sdkState['principal'] = null;
        $decoded['_mcp'] = $sdkState;

        return json_encode($decoded, JSON_THROW_ON_ERROR);
    }

    public function write(Uuid $id, string $data): bool
    {
        $now = time();
        $expiresAt = $now + $this->ttl;
        $login = $this->resolveCurrentLogin();
        $sql = sprintf(
            'INSERT INTO `%s` (id, login, expires_at, data) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE login = VALUES(login), expires_at = VALUES(expires_at), data = VALUES(data)',
            $this->tableName,
        );

        Db::query($sql, [$id->toRfc4122(), $login, $expiresAt, $data]);

        return true;
    }

    public function destroy(Uuid $id): bool
    {
        $sql = sprintf('DELETE FROM `%s` WHERE id = ? AND login = ?', $this->tableName);

        Db::query($sql, [$id->toRfc4122(), $this->resolveCurrentLogin()]);

        return true;
    }

    public function gc(): array
    {
        $deletedRows = self::GC_BATCH_SIZE;
        $now = time();

        while ($deletedRows === self::GC_BATCH_SIZE) {
            $sql = sprintf(
                'DELETE FROM `%s` WHERE expires_at <= ? ORDER BY expires_at LIMIT %d',
                $this->tableName,
                self::GC_BATCH_SIZE,
            );

            $query = Db::query($sql, [$now]);
            $deletedRows = (int) $query->rowCount();
        }

        return [];
    }

    private static function normalizeTtl(mixed $ttl): ?int
    {
        if (!is_numeric($ttl)) {
            return null;
        }

        $normalized = (int) $ttl;

        if ($normalized <= 0) {
            return null;
        }

        return $normalized;
    }

    private function resolveCurrentLogin(): string
    {
        return Piwik::getCurrentUserLogin();
    }
}

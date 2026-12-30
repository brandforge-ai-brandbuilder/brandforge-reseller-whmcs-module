<?php

namespace BrandForge\Addon;

use WHMCS\Database\Capsule;

/**
 * Manages the WHMCS server record and server group for the BrandForge module.
 * All operations use direct DB queries so they work across all WHMCS versions.
 */
class WhmcsServerManager
{
    const MODULE     = 'brandforge';
    const GROUP_NAME = 'BrandForge Servers';

    /** Return the first BrandForge server record, or null if none exists. */
    public static function getServer(): ?\stdClass
    {
        return Capsule::table('tblservers')
            ->where('type', self::MODULE)
            ->first() ?: null;
    }

    /** Return or create the "BrandForge Servers" server group. */
    public static function findOrCreateServerGroup(): int
    {
        $group = Capsule::table('tblservergroups')
            ->where('name', self::GROUP_NAME)
            ->first();

        if ($group) {
            return (int) $group->id;
        }

        return (int) Capsule::table('tblservergroups')->insertGetId([
            'name'     => self::GROUP_NAME,
            'filltype' => 0, // sequential
        ]);
    }

    /**
     * Insert a server record into tblservers and link it to the given group.
     * The API key is encrypted using WHMCS's global encrypt() function.
     */
    public static function createServer(string $apiUrl, string $apiKey, int $groupId): int
    {
        // Store the bare hostname (no protocol) so WHMCS hostname validation passes
        // and Test Connection on the server edit page works correctly.
        $hostname = preg_replace('#^https?://#i', '', rtrim($apiUrl, '/'));

        $serverId = (int) Capsule::table('tblservers')->insertGetId([
            'name'        => 'BrandForge',
            'hostname'    => $hostname,
            'ipaddress'   => '',
            'username'    => '',
            'password'    => encrypt($apiKey),
            'accesshash'  => '',
            'type'        => self::MODULE,
            'maxaccounts' => 0,
            'active'      => 1,
            'secure'      => 1,    // always HTTPS
            'port'        => 443,
            'nameserver1' => '',
            'nameserver2' => '',
            'nameserver3' => '',
            'nameserver4' => '',
        ]);

        if (Capsule::schema()->hasTable('tblserversgroups')) {
            Capsule::table('tblserversgroups')->insert([
                'serverid' => $serverId,
                'groupid'  => $groupId,
            ]);
        }

        return $serverId;
    }

    /**
     * Keep the BrandForge server record in step with the addon's API URL and
     * key, which is where the reseller enters (and later regenerates) them.
     * Every product reads its credentials from this record.
     */
    public static function syncCredentials(string $apiUrl, string $apiKey): void
    {
        $server = self::getServer();
        if ($server === null) {
            return;
        }

        $hostname = preg_replace('#^https?://#i', '', rtrim($apiUrl, '/'));
        if ($server->hostname !== $hostname || (string) decrypt($server->password) !== $apiKey) {
            Capsule::table('tblservers')->where('id', $server->id)->update([
                'hostname' => $hostname,
                'password' => encrypt($apiKey),
            ]);
        }
    }

    /** Delete all BrandForge server records and their group memberships. */
    public static function deleteAll(): void
    {
        $ids = Capsule::table('tblservers')
            ->where('type', self::MODULE)
            ->pluck('id')
            ->toArray();

        if (!empty($ids)) {
            if (Capsule::schema()->hasTable('tblserversgroups')) {
                Capsule::table('tblserversgroups')
                    ->whereIn('serverid', $ids)
                    ->delete();
            }

            Capsule::table('tblservers')
                ->whereIn('id', $ids)
                ->delete();
        }
    }
}

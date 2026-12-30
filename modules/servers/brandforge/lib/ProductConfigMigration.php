<?php

namespace BrandForge;

use WHMCS\Database\Capsule;

/**
 * Moves BrandForge products and WHMCS Addons from the old ten-field Module
 * Settings layout to the current one-field layout:
 *
 *   old: configoption1-8, 10 = API URL/key, debug, branding (now global)
 *        configoption9       = Godmode Plan Code (Addons only)
 *   new: configoption1       = Godmode Plan Code (Addons only)
 *
 * Only rows still in the old layout (Settings::isLegacyLayout()) are
 * touched, so running it again changes nothing. The module reads both
 * layouts (Settings::planCode()), so nothing breaks before this has run.
 *
 * Runs when a product's Module Settings tab is drawn (brandforge_ConfigOptions())
 * and when the addon's Package Sync page opens, whichever comes first.
 */
class ProductConfigMigration
{
    private const MODULE      = 'brandforge';
    private const SERVER_GROUP = 'BrandForge Servers';

    private static bool $ran = false;

    /** run(), at most once per request. Never throws. */
    public static function runOnce(): void
    {
        if (self::$ran) {
            return;
        }
        self::$ran = true;
        try {
            self::run();
        } catch (\Throwable $e) {
            // The module reads both layouts; retried on the next request.
        }
    }

    /** @return array{products:int, addons:int} rows moved */
    public static function run(): array
    {
        return ['products' => self::migrateProducts(), 'addons' => self::migrateAddons()];
    }

    private static function migrateProducts(): int
    {
        $moved = 0;
        $rows  = Capsule::table('tblproducts')->where('servertype', self::MODULE)->get();
        foreach ($rows as $row) {
            $options = (array) $row;
            if (!Settings::isLegacyLayout($options)) {
                continue;
            }
            $values = ['configoption1' => trim((string) ($options['configoption9'] ?? ''))];
            for ($n = 2; $n <= 10; $n++) {
                $values['configoption' . $n] = '';
            }
            // Older One-Click Setup versions left the server group empty.
            $groupId = self::serverGroupId();
            if ((int) ($options['servergroup'] ?? 0) === 0 && $groupId > 0) {
                $values['servergroup'] = $groupId;
            }
            Capsule::table('tblproducts')->where('id', $row->id)->update($values);
            $moved++;
        }
        return $moved;
    }

    private static function serverGroupId(): int
    {
        $group = Capsule::table('tblservergroups')->where('name', self::SERVER_GROUP)->first();
        return $group ? (int) $group->id : 0;
    }

    /** WHMCS Product Addons keep module settings in tblmodule_configuration. */
    private static function migrateAddons(): int
    {
        $schema = Capsule::schema();
        if (!$schema->hasTable('tblmodule_configuration') || !$schema->hasTable('tbladdons')) {
            return 0;
        }

        $moved = 0;
        foreach (Capsule::table('tbladdons')->where('module', self::MODULE)->get() as $addon) {
            $query = fn () => Capsule::table('tblmodule_configuration')
                ->where('entity_type', 'addon')
                ->where('entity_id', $addon->id);

            $options = [];
            foreach ($query()->get() as $setting) {
                $options[(string) $setting->setting_name] = (string) $setting->value;
            }
            if (!Settings::isLegacyLayout($options)) {
                continue;
            }

            $planCode = trim($options['configoption9'] ?? '');
            if (array_key_exists('configoption1', $options)) {
                $query()->where('setting_name', 'configoption1')->update(['value' => $planCode]);
            } elseif ($planCode !== '') {
                $now = date('Y-m-d H:i:s');
                Capsule::table('tblmodule_configuration')->insert([
                    'entity_type'   => 'addon',
                    'entity_id'     => $addon->id,
                    'setting_name'  => 'configoption1',
                    'friendly_name' => 'Godmode Plan Code (Addons only)',
                    'value'         => $planCode,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);
            }
            $query()
                ->whereIn('setting_name', array_map(fn ($n) => 'configoption' . $n, range(2, 10)))
                ->update(['value' => '']);
            $moved++;
        }
        return $moved;
    }
}

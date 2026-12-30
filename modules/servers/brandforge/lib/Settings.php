<?php

namespace BrandForge;

use WHMCS\Database\Capsule;

/**
 * Where the module's settings come from.
 *
 * Everything reseller-wide lives in ONE place:
 *   - branding / display: the addon's Configure page
 *     (Setup → Addon Modules → BrandForge Package Sync → Configure),
 *   - Godmode credentials: the BrandForge server record, which the addon
 *     keeps in step with its own API URL / key.
 *
 * A product's Module Settings tab has a single field, "Godmode Plan Code
 * (Addons only)", stored as configoption1.
 *
 * Older module versions had ten product fields, with the plan code in
 * configoption9. planCode() reads both layouts, so a product works before
 * the addon has moved its data (see Addon\ProductConfigMigration).
 */
class Settings
{
    private const ADDON_MODULE = 'brandforge';

    private const DEFAULT_BRAND_NAME = 'BrandForge';
    private const DEFAULT_COLOR      = '#6366f1';
    private const DEFAULT_LANGUAGE   = 'english';

    /** @var array<string,string>|null */
    private static ?array $globals = null;

    /**
     * The reseller's global client-area settings.
     *
     * @return array{brand_name:string, brand_color:string, brand_accent:string,
     *               frontend_url:string, powered_by:string, language:string, debug:bool}
     */
    public static function client(): array
    {
        $brandName  = self::global('default_brand_name') ?: self::DEFAULT_BRAND_NAME;
        $brandColor = self::global('default_brand_color') ?: self::DEFAULT_COLOR;

        return [
            'brand_name'   => $brandName,
            'brand_color'  => $brandColor,
            'brand_accent' => self::global('default_brand_accent') ?: $brandColor,
            'frontend_url' => self::global('default_frontend_url'),
            'powered_by'   => self::global('default_powered_by') ?: $brandName,
            'language'     => self::global('default_language') ?: self::DEFAULT_LANGUAGE,
            'debug'        => self::global('debug_mode') === 'on',
        ];
    }

    /**
     * The product's "Godmode Plan Code (Addons only)" value, '' when unset.
     *
     * @param array $options configoptionN values: module $params, a tblproducts
     *                       row cast to array, or an addon's module settings.
     */
    public static function planCode(array $options): string
    {
        $slot = self::isLegacyLayout($options) ? 9 : 1;
        return trim((string) ($options['configoption' . $slot] ?? ''));
    }

    /**
     * True when the values are still in the old ten-field layout: slot 1 then
     * held the API URL, and slots 2-10 held credentials and branding. In the
     * new layout only slot 1 (the plan code, never a URL) is used.
     */
    public static function isLegacyLayout(array $options): bool
    {
        if (preg_match('#^https?://#i', trim((string) ($options['configoption1'] ?? '')))) {
            return true;
        }
        for ($n = 2; $n <= 10; $n++) {
            if (trim((string) ($options['configoption' . $n] ?? '')) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Godmode API URL and key: the server the service sits on, else the
     * BrandForge server record. The fallback matters because products made
     * by older One-Click Setup versions have no server group, so their
     * services carry no server fields.
     *
     * @return array{url:string, key:string}
     */
    public static function credentials(string $serverHost = '', string $serverKey = ''): array
    {
        $url = trim($serverHost);
        $key = trim($serverKey);

        if ($url === '' || $key === '') {
            try {
                $server = Capsule::table('tblservers')
                    ->where('type', self::ADDON_MODULE)
                    ->where('disabled', 0)
                    ->orderBy('id')
                    ->first();
                if ($server) {
                    $url = $url ?: trim((string) $server->hostname);
                    $key = $key ?: trim((string) (\function_exists('decrypt') ? \decrypt($server->password) : ''));
                }
            } catch (\Throwable $e) {
                // Leave whatever was found; the API call reports the gap.
            }
        }

        if ($url !== '' && !preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url; // the server record stores a bare hostname
        }

        return ['url' => $url, 'key' => $key];
    }

    /** One global setting from the addon's Configure page ('' when unset). */
    public static function global(string $key): string
    {
        if (self::$globals === null) {
            self::$globals = [];
            try {
                $rows = Capsule::table('tbladdonmodules')
                    ->where('module', self::ADDON_MODULE)
                    ->get(['setting', 'value']);
                foreach ($rows as $row) {
                    self::$globals[(string) $row->setting] = (string) $row->value;
                }
            } catch (\Throwable $e) {
                // Addon not activated / table unavailable: built-in defaults apply.
            }
        }

        return trim(self::$globals[$key] ?? '');
    }
}

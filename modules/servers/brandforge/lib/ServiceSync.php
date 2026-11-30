<?php

namespace BrandForge;

use WHMCS\Database\Capsule;

/**
 * Pushes the CURRENT WHMCS state of a BrandForge service to Godmode
 * (POST /provision/sync_service), from hooks.php.
 *
 * Covers the changes WHMCS makes without calling a module command:
 * a cancellation request, an admin changing the status dropdown, a service
 * being deleted, a client being closed. Module commands (Create, Suspend,
 * Terminate, ...) still do the real provisioning; this only keeps Godmode's
 * view in step in between.
 *
 * Every call is a full snapshot, not a command, so Godmode can apply the
 * same one twice without harm. Errors are never thrown: a hook runs inside
 * a live WHMCS page (the customer's cancellation form, the admin's Save
 * button), and Godmode being slow or down must never break that page.
 */
class ServiceSync
{
    /** Hooks run inside a page request: keep Godmode calls short. */
    private const TIMEOUT_SECONDS = 5;
    private const CONNECT_TIMEOUT = 3;

    /** WHMCS statuses after which the service is gone for good. */
    private const ENDED_STATUSES = ['Terminated', 'Cancelled'];

    /**
     * Sync one service by its WHMCS service ID (tblhosting.id).
     *
     * @param string      $event          Hook name, logged by Godmode.
     * @param string|null $statusOverride Send this status instead of
     *                                    tblhosting's (ServiceDelete /
     *                                    ClientClose, where the row may be
     *                                    gone or not yet updated).
     */
    public static function syncService(int $serviceId, string $event, ?string $statusOverride = null): void
    {
        try {
            $record = ServiceRepository::findByServiceId($serviceId);
            // Not a BrandForge service, or never provisioned: nothing to sync.
            if ($record === null || empty($record->godmode_service_id)) {
                return;
            }

            $hosting  = Capsule::table('tblhosting')->where('id', $serviceId)->first();
            $status   = $statusOverride ?? ($hosting ? (string) $hosting->domainstatus : null);
            if ($status === null) {
                return;
            }

            $productId = (int) ($hosting->packageid ?? $record->whmcs_product_id);
            $product   = Capsule::table('tblproducts')->where('id', $productId)->first();
            $client    = self::buildClient($product, $hosting ? (int) $hosting->server : 0);
            if ($client === null) {
                self::logFailure($serviceId, $event, 'no Godmode API URL/key configured for this product or server');
                return;
            }

            $client->syncService(self::snapshot($record, $product, $serviceId, $status, $event));

            // Godmode accepted it: record the end locally too, so this client's
            // next order starts a fresh account (same as the module Terminate).
            // Only once, so re-saving a terminated service keeps the original date.
            $ended = \in_array($status, self::ENDED_STATUSES, true) || $status === 'Deleted';
            if ($ended && $record->terminated_at === null) {
                ServiceRepository::markTerminated($serviceId);
            }
        } catch (\Throwable $e) {
            // GodmodeClient already wrote the request/response to the Module
            // Log; this puts a readable line in the Activity Log as well.
            self::logFailure($serviceId, $event, $e->getMessage());
        }
    }

    /**
     * Sync every still-active BrandForge service a client holds.
     */
    public static function syncClient(int $clientId, string $event, ?string $statusOverride = null): void
    {
        try {
            foreach (ServiceRepository::findActiveByClientId($clientId) as $row) {
                self::syncService((int) $row->whmcs_service_id, $event, $statusOverride);
            }
        } catch (\Throwable $e) {
            self::logFailure(0, $event, 'client #' . $clientId . ': ' . $e->getMessage());
        }
    }

    /**
     * The payload Godmode's sync_service expects.
     */
    private static function snapshot(\stdClass $record, ?\stdClass $product, int $serviceId, string $status, string $event): array
    {
        $planCode = trim((string) ($product->configoption9 ?? ''))
            ?: (string) (PackageLookup::packageSlug((int) $record->whmcs_product_id) ?? '');

        $payload = [
            'service_id'       => (string) $record->godmode_service_id,
            'whmcs_service_id' => $serviceId,
            'event'            => $event,
            'whmcs_status'     => $status,
            'cancellation'     => self::openCancellationRequest($serviceId, $status),
            'occurred_at'      => date('c'),
        ];
        if ($planCode !== '') {
            $payload['plan_code'] = $planCode;
        }

        return $payload;
    }

    /**
     * The service's cancellation request, or null when it has none (never
     * requested, or the admin deleted it, which Godmode then clears).
     * Once the service has ended the request has been carried out, so it
     * is not sent any more.
     */
    private static function openCancellationRequest(int $serviceId, string $status): ?array
    {
        if (\in_array($status, self::ENDED_STATUSES, true) || $status === 'Deleted') {
            return null;
        }

        $request = Capsule::table('tblcancelrequests')
            ->where('relid', $serviceId)
            ->orderBy('id', 'desc')
            ->first();

        if (!$request) {
            return null;
        }

        return [
            'type'         => (string) $request->type,   // "Immediate" | "End of Billing Period"
            'reason'       => (string) $request->reason,
            'requested_at' => (string) $request->date,
        ];
    }

    /**
     * Same credential rules as brandforge_buildClient(): the product's
     * Module Settings first, then the server record the service sits on.
     */
    private static function buildClient(?\stdClass $product, int $serverId): ?GodmodeClient
    {
        $apiUrl = trim((string) ($product->configoption1 ?? ''));
        $apiKey = trim((string) ($product->configoption2 ?? ''));

        if ($apiUrl === '' || $apiKey === '') {
            $server = $serverId > 0
                ? Capsule::table('tblservers')->where('id', $serverId)->first()
                : Capsule::table('tblservers')->where('type', 'brandforge')->where('disabled', 0)->orderBy('id')->first();

            if ($server) {
                $apiUrl = $apiUrl ?: trim((string) $server->hostname);
                $apiKey = $apiKey ?: trim((string) (\function_exists('decrypt') ? \decrypt($server->password) : ''));
            }
        }

        if ($apiUrl === '' || $apiKey === '') {
            return null;
        }
        if (!preg_match('#^https?://#i', $apiUrl)) {
            $apiUrl = 'https://' . $apiUrl;
        }

        $debugMode = (($product->configoption3 ?? 'no') === 'on');

        return new GodmodeClient($apiUrl, $apiKey, new Logger($debugMode), self::TIMEOUT_SECONDS, self::CONNECT_TIMEOUT);
    }

    private static function logFailure(int $serviceId, string $event, string $message): void
    {
        if (\function_exists('logActivity')) {
            \logActivity('BrandForge: could not sync ' . $event
                . ($serviceId > 0 ? ' for service #' . $serviceId : '')
                . ' to Godmode: ' . $message);
        }
    }
}

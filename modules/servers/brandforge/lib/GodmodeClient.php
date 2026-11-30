<?php

namespace BrandForge;

use BrandForge\Exceptions\GodmodeApiException;
use BrandForge\Exceptions\GodmodeAuthException;
use BrandForge\Exceptions\GodmodeConnectionException;
use BrandForge\Exceptions\GodmodeTimeoutException;

class GodmodeClient
{
    private const TIMEOUT_SECONDS  = 30;
    private const CONNECT_TIMEOUT  = 10;

    private string $apiUrl;
    private string $apiKey;
    private Logger $logger;
    private int $timeout;
    private int $connectTimeout;

    /**
     * Module commands keep the default 30s/10s. Hooks (see ServiceSync) pass
     * short timeouts, because they run inside a live WHMCS page request.
     */
    public function __construct(
        string $apiUrl,
        string $apiKey,
        Logger $logger,
        int $timeout = self::TIMEOUT_SECONDS,
        int $connectTimeout = self::CONNECT_TIMEOUT
    ) {
        $this->apiUrl         = rtrim($apiUrl, '/');
        $this->apiKey         = $apiKey;
        $this->logger         = $logger;
        $this->timeout        = $timeout;
        $this->connectTimeout = $connectTimeout;
    }

    // -----------------------------------------------------------------------
    // Public API actions
    // -----------------------------------------------------------------------

    public function testConnection(): array
    {
        return $this->request('GET', '/api/godmode/v1/provision/ping', [], 'TestConnection');
    }

    public function createAccount(array $payload): array
    {
        return $this->request('POST', '/api/godmode/v1/provision/create', $payload, 'CreateAccount');
    }

    public function suspendAccount(array $payload): array
    {
        return $this->request('POST', '/api/godmode/v1/provision/suspend', $payload, 'SuspendAccount');
    }

    public function unsuspendAccount(array $payload): array
    {
        return $this->request('POST', '/api/godmode/v1/provision/unsuspend', $payload, 'UnsuspendAccount');
    }

    public function terminateAccount(array $payload): array
    {
        return $this->request('POST', '/api/godmode/v1/provision/terminate', $payload, 'TerminateAccount');
    }

    /**
     * Not called by this module's ChangePackage hook as of multi-package
     * support — change_package replaces EVERY active plan on the account,
     * not just one, which broke as soon as a customer could hold more than
     * one. Left here since it's still a real, valid Godmode endpoint; the
     * module now composes addPlan()+terminatePlan() for a single-plan swap
     * instead. See brandforge_ChangePackage().
     */
    public function changePackage(array $payload): array
    {
        return $this->request('POST', '/api/godmode/v1/provision/change_package', $payload, 'ChangePackage');
    }

    /**
     * Attaches an additional plan to an existing account. Response includes
     * an active_plans[] list but NOT workspace_id/user_id — callers reuse
     * those from whichever existing service row they resolved the target
     * account through.
     */
    public function addPlan(array $payload): array
    {
        return $this->request('POST', '/api/godmode/v1/provision/add_plan', $payload, 'AddPlan');
    }

    /**
     * Suspends ONE plan on the account — siblings, and account-level
     * status, are untouched.
     */
    public function suspendPlan(array $payload): array
    {
        return $this->request('POST', '/api/godmode/v1/provision/suspend_plan', $payload, 'SuspendPlan');
    }

    /**
     * Reactivates ONE suspended plan — never call this expecting it to
     * touch account-level status or any sibling plan. That's exactly the
     * property that makes it safe: reactivating one paid-up plan must never
     * accidentally reactivate a different, still-unpaid one.
     */
    public function unsuspendPlan(array $payload): array
    {
        return $this->request('POST', '/api/godmode/v1/provision/unsuspend_plan', $payload, 'UnsuspendPlan');
    }

    /**
     * Terminates (archives) ONE plan. Godmode already reassigns primary to
     * another active plan if this one was it.
     */
    public function terminatePlan(array $payload): array
    {
        return $this->request('POST', '/api/godmode/v1/provision/terminate_plan', $payload, 'TerminatePlan');
    }

    public function getPackages(): array
    {
        return $this->request('GET', '/api/godmode/v1/provision/packages', [], 'GetPackages');
    }

    /**
     * Fetch live service info: credits, workspaces, and package limits.
     * Returns an empty array when the endpoint is unavailable.
     */
    public function getServiceInfo(string $serviceId): array
    {
        return $this->request(
            'GET',
            '/api/godmode/v1/provision/status?service_id=' . urlencode($serviceId),
            [],
            'GetServiceInfo'
        );
    }

    /**
     * Exchange a subscription ID for a one-time SSO login URL.
     *
     * @param string $returnPath  Optional path on the BrandForge app to land on after login.
     */
    /**
     * POST /api/godmode/v1/provision/sync_service
     * Push the current WHMCS state of one service (sent from hooks.php,
     * built by ServiceSync::snapshot()). Safe to send repeatedly.
     */
    public function syncService(array $payload): array
    {
        return $this->request('POST', '/api/godmode/v1/provision/sync_service', $payload, 'SyncService');
    }

    public function sso(string $serviceId, string $returnPath = ''): array
    {
        $payload = ['service_id' => $serviceId];
        if ($returnPath !== '') {
            $payload['return_path'] = $returnPath;
        }
        return $this->request('POST', '/api/godmode/v1/provision/sso', $payload, 'SSO');
    }

    // -----------------------------------------------------------------------
    // Core HTTP
    // -----------------------------------------------------------------------

    /**
     * @throws GodmodeApiException
     */
    private function request(string $method, string $path, array $payload, string $action): array
    {
        $url     = $this->apiUrl . $path;
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_SSL_VERIFYPEER    => true,
            CURLOPT_SSL_VERIFYHOST    => 2,
            CURLOPT_FOLLOWLOCATION    => true,  // follow http→https / non-www→www redirects
            CURLOPT_MAXREDIRS         => 5,
            CURLOPT_UNRESTRICTED_AUTH => true,  // keep Authorization header through redirects
        ]);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            if (!empty($payload)) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            }
        }

        $rawResponse = curl_exec($ch);
        $statusCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError   = curl_error($ch);
        $curlErrno   = curl_errno($ch);
        // curl_close() is a no-op from PHP 8.0 onward and deprecated in 8.5
        // Unsetting the handle releases the resource immediately on all versions.
        unset($ch);

        // Log every call regardless of outcome. Two independent redaction
        // layers, deliberately not relying on just one:
        //  1. sanitizePayload() replaces sensitive VALUES in the logged
        //     request array itself (e.g. 'password' => '***REDACTED***').
        //  2. $replacements is WHMCS's own logModuleCall() masking — it
        //     scrubs the literal secret value wherever it appears in EITHER
        //     the request or the raw response text, which (1) alone can't
        //     do (e.g. if an error response ever happened to echo a field
        //     back). The API key was already covered this way; any payload
        //     carrying a password gets the same treatment.
        $replacements = [$this->apiKey];
        if (!empty($payload['password'])) {
            $replacements[] = $payload['password'];
        }
        $this->logger->logApiCall($action, $this->sanitizePayload($payload), $rawResponse, $replacements);

        if ($curlErrno === CURLE_OPERATION_TIMEDOUT) {
            throw new GodmodeTimeoutException("Request timed out for action: {$action}", 0);
        }

        if ($curlErrno !== 0) {
            throw new GodmodeConnectionException("cURL error [{$curlErrno}]: {$curlError}", 0);
        }

        $decoded = json_decode($rawResponse, true);
        if (!\is_array($decoded)) {
            throw new GodmodeApiException("Invalid JSON response from Godmode API for action: {$action}", $statusCode);
        }

        if ($statusCode === 401) {
            throw new GodmodeAuthException("Unauthorized — check your Godmode API Key", $statusCode, $decoded);
        }

        if ($statusCode >= 400) {
            $message = $decoded['message'] ?? $decoded['error'] ?? "API error {$statusCode}";
            throw new GodmodeApiException($message, $statusCode, $decoded);
        }

        return $decoded;
    }

    /**
     * Replace sensitive values so they don't appear in WHMCS logs.
     *
     * Previously a no-op despite the docblock's promise — logApiCall() below
     * fires unconditionally on every request (not gated behind debug mode),
     * so this was the only thing standing between a sensitive field and a
     * permanent, plaintext entry in Admin → Utilities → Logs → Module Log.
     * Extend $sensitiveKeys if a future payload ever carries another secret.
     */
    private function sanitizePayload(array $payload): array
    {
        $sensitiveKeys = ['password'];

        foreach ($sensitiveKeys as $key) {
            if (array_key_exists($key, $payload) && $payload[$key] !== '') {
                $payload[$key] = '***REDACTED***';
            }
        }

        return $payload;
    }
}

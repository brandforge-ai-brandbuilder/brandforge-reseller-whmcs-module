<?php
/**
 * BrandForge WHMCS hooks.
 *
 * WHMCS loads this file automatically because it sits in the provisioning
 * module's folder, so resellers need no extra install step.
 *
 * Module commands (Create, Suspend, Unsuspend, Terminate, ChangePackage)
 * already reach Godmode. These hooks cover the changes WHMCS makes WITHOUT a
 * module command, and tell Godmode within a second instead of waiting:
 *
 *   CancellationRequest  customer/admin asks to cancel (service stays live
 *                        until WHMCS processes the request and runs Terminate)
 *   ServiceEdit          admin saves a service, e.g. changes the status
 *                        dropdown by hand, or after deleting a cancel request
 *   ServiceDelete        service deleted in WHMCS
 *   ClientClose          client closed; WHMCS cancels all their services
 *
 * Every hook sends the service's full current state (ServiceSync), and never
 * throws: a Godmode outage must not break the WHMCS page that fired it.
 */

if (!defined('WHMCS')) {
    die('Access denied.');
}

$libDir = __DIR__ . '/lib/';
require_once $libDir . 'Exceptions.php';
require_once $libDir . 'Logger.php';
require_once $libDir . 'GodmodeClient.php';
require_once $libDir . 'PackageLookup.php';
require_once $libDir . 'ServiceRepository.php';
require_once $libDir . 'Settings.php';
require_once $libDir . 'ServiceSync.php';

use BrandForge\ServiceSync;

add_hook('CancellationRequest', 1, function (array $vars) {
    ServiceSync::syncService((int) ($vars['relid'] ?? 0), 'CancellationRequest');
});

add_hook('ServiceEdit', 1, function (array $vars) {
    ServiceSync::syncService((int) ($vars['serviceid'] ?? 0), 'ServiceEdit');
});

add_hook('ServiceDelete', 1, function (array $vars) {
    // The tblhosting row may already be gone: send the status explicitly.
    ServiceSync::syncService((int) ($vars['serviceid'] ?? 0), 'ServiceDelete', 'Deleted');
});

add_hook('ClientClose', 1, function (array $vars) {
    // Closing a client sets all their services to Cancelled without running
    // the module's Terminate, and the rows may not be updated yet when this
    // fires: send Cancelled explicitly.
    ServiceSync::syncClient((int) ($vars['userid'] ?? 0), 'ClientClose', 'Cancelled');
});

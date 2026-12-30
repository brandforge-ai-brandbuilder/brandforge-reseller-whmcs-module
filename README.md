# BrandForge Reseller WHMCS Module

WHMCS provisioning and addon module that connects WHMCS product lifecycle events to the [BrandForge](https://brandforge.software) Godmode API — automating workspace provisioning, suspension, termination, package upgrades, SSO login, and client area dashboards for resellers and their customers.

---

## Modules

| Module | Type | Purpose |
|---|---|---|
| `modules/servers/brandforge` | Server / Provisioning | Full service lifecycle, SSO, and client area dashboard |
| `modules/addons/brandforge` | Addon | Admin UI for One-Click Setup and Godmode package sync |

---

## Requirements

- WHMCS 8.x
- PHP 7.4+ (PHP 8.0+ recommended)
- cURL extension enabled
- A BrandForge Godmode API URL and API Key (provided by BrandForge)

---

## Installation

### Option A — One-Click Setup (recommended)

1. Copy the `modules/` folder into the root of your WHMCS installation:

```
/path/to/whmcs/
└── modules/
    ├── servers/brandforge/
    └── addons/brandforge/
```

2. **Activate the Addon module**
   `Admin → Setup → Addon Modules → BrandForge Package Sync → Activate → Configure`
   - Godmode API URL: `https://brandforge.software`
   - Godmode API Key: your bearer token
   - Access Control: tick your admin role
   - Click **Save Changes**

3. **Open the addon**
   `Admin → Addons → BrandForge Package Sync`

4. Click **One-Click Setup** — this automatically:
   - Verifies your API credentials
   - Creates a WHMCS server record
   - Syncs all packages from Godmode
   - Creates a fully-configured WHMCS product for each package

5. Set pricing on each product (`Admin → Products/Services → [Product] → Pricing`) and you are ready to sell.

---

### Option B — Manual Setup

1. Copy the `modules/` folder as above.

2. Activate and configure the Addon module (step 2 above).

3. **Add a Server record**
   `Admin → Setup → Servers → Add Server`
   - Module: `BrandForge`
   - Hostname: `https://brandforge.software`
   - Password: your Godmode API Key
   - Click **Test Connection** to verify

4. **Create products**
   `Admin → Products/Services → Create New Product`
   - Set Module to `BrandForge` and assign the server

5. **Sync packages and link products**
   `Admin → Addons → BrandForge Package Sync → Sync All`
   For each package, click **Auto Create** or use the **Link** dropdown to attach an existing product.

6. Set pricing and publish products.

---

## Configuration Options

Settings are made **once, globally**, under `Setup → Addon Modules → BrandForge Package Sync → Configure`:

| Option | Description | Default |
|---|---|---|
| Godmode API URL / API Key | Your Godmode credentials. Copied to the BrandForge server record, which every product uses; regenerate the key here and open the Package Sync page once to apply it | — |
| Debug Mode | Log all API calls to the WHMCS Module Log, for every product | Off |
| Brand Name | Product name shown in the client area and on the Launch button | `BrandForge` |
| Powered By Name | Your company name in the dashboard footer's "Powered by" line. Blank = Brand Name | — |
| Brand Primary / Accent Color | Hex colours for buttons and the header gradient. Blank accent = solid primary | `#6366f1` / — |
| Frontend App URL | Your branded app domain (e.g. `https://app.yourdomain.com`). Blank = default BrandForge URL | — |
| Client Area Language | Language of the client-area dashboard and SSO page | `english` |

A product's `Module Settings` tab has **one field only: Godmode Plan Code (Addons only)**. It's needed only when the module is assigned to a WHMCS Addon, because Package Sync can't map addons. Leave it blank on regular products. Branding and credentials are not set per product.

> **Upgrading from an older version:** earlier versions had ten product fields, with the Plan Code in the 9th. The first time you open a product's Module Settings tab or the Package Sync page, each BrandForge product and WHMCS Addon has its Plan Code moved to the single remaining field and the old values cleared. Until then the module still reads the old layout, so nothing breaks in between. Per-product branding or credentials from the old fields are no longer used: set them in the global settings.

---

## Service Lifecycle

A customer can hold more than one BrandForge package at once — ordering a second package never replaces the first, it adds to it. There's no per-product setting for this; every package behaves identically, and which Godmode call fires is decided automatically by whether the customer already has an active service on record:

| WHMCS Event | First package for this customer | Every package after that |
|---|---|---|
| Order activated | `POST /provision/create` — new account, new workspace | `POST /provision/add_plan` — attaches to the existing account |
| Service suspended | `POST /provision/suspend_plan` — this package only, siblings untouched | same |
| Service unsuspended | `POST /provision/unsuspend_plan` — this package only. **Never** falls back to account-level unsuspend, even for a customer's only package — that call reactivates every suspended plan on the account, which would incorrectly restore a different, still-unpaid package | same |
| Service terminated | `POST /provision/terminate_plan`, then — only if this was the customer's last remaining package — also `POST /provision/terminate` as a safety confirmation that the whole account closes out | same |
| Package upgraded/downgraded | `POST /provision/add_plan` (new plan) then `POST /provision/terminate_plan` (old plan) — a single-plan swap, composed from two calls rather than `POST /provision/change_package`, which replaces *every* active plan on the account, not just one | same |

**Ordering a package the customer already holds is allowed, deliberately** — same real-world shape as buying two separate hosting accounts of the identical tier (one per site, say). Each order is its own genuinely new WHMCS service with its own invoice, so it's never an accidental resubmit — each purchase grants its own independent entitlement, stacking with whatever the customer already had.

**Upgrading/downgrading across Product Groups:** WHMCS's native upgrade/downgrade picker in the client area is scoped to a product's own Product Group. If you want customers switching between two packages in one click (e.g. Solo → Agency), put them in the same Product Group when setting up pricing. Packages in different groups can still be ordered independently — they just won't show up in each other's upgrade picker.

### Real-time sync hooks

Some WHMCS changes never run a module command. `modules/servers/brandforge/hooks.php` (loaded by WHMCS automatically, no extra install step) tells Godmode about them right away via `POST /provision/sync_service`:

| WHMCS hook | When | What Godmode does |
|---|---|---|
| `CancellationRequest` | Customer or admin submits a cancellation request | Records the pending request (type, reason, date) on the plan. The plan **stays active** — it is only terminated when WHMCS processes the request and runs TerminateAccount as usual |
| `ServiceEdit` | Admin saves a service, e.g. changes the status dropdown by hand | Mirrors the status (Suspended/Fraud → suspended, Active → reactivated, Terminated/Cancelled → archived) and clears a cancellation request the admin deleted |
| `ServiceDelete` | Service deleted in WHMCS | Archives the plan |
| `ClientClose` | Client closed (WHMCS cancels all their services) | Archives each of the client's plans |

Each call sends the service's full current state, so repeats are harmless. Calls time out after 5 seconds and never throw: if Godmode is unreachable the WHMCS page still works, the request/response is in the Module Log and a `BrandForge: could not sync …` line is written to the Activity Log. Only services provisioned by this module are synced; WHMCS product addons are not covered yet.

---

## Client Area Dashboard

Customers see a branded dashboard on their WHMCS product page:

- Service status badge (Active / Suspended / Cancelled)
- Package name, Subscription ID, Provisioned date
- **AI Credits** — live progress bar showing used / allocated credits and reset date (requires Godmode `/provision/status` endpoint)
- **Workspaces** — workspace count and list from Godmode (requires Godmode `/provision/status` endpoint)

> **Known limitation for multi-package customers:** `/provision/status` currently only reports the account's *primary* plan's credits and package info, not the sum across every active package — unlike `add_plan`/`suspend_plan`/`unsuspend_plan`/`terminate_plan`, which already return the full `active_plans` list. A customer with two packages will see this dashboard under-report their real usage until Godmode adds that to `/provision/status`. Provisioning and billing are unaffected — this is a display-only gap.
- **Launch BrandForge** — calls `POST /provision/sso`, receives a one-time login URL with embedded profile, and redirects the customer directly into their BrandForge workspace
- **Upgrade Plan** — links to the WHMCS package upgrade flow
- **View Workspace** — SSO redirect targeting the workspace view

Customers never manually log into BrandForge — SSO handles it entirely.

---

## SSO Flow

```
Customer clicks "Launch BrandForge"
        ↓
WHMCS calls POST /api/godmode/v1/provision/sso  {service_id}
        ↓
Godmode returns: token + login_url + user + entity + package + credits
        ↓
Plugin appends profile as ?profile=<base64url> to login_url
        ↓
Customer browser lands on /sso?token=...&profile=...
        ↓
Frontend exchanges token + profile via /api/auth/sso → session created
        ↓
Customer lands on BrandForge dashboard ✓
```

The `profile` query param carries `user`, `entity`, `package`, and `credits` from the Godmode SSO response — eliminating any extra round-trip to Godmode from the frontend.

---

## Reseller Branding

**Brand Name** and **Brand Primary Color** (Module Settings) white-label the client area for your brand. Both are injected as Smarty variables (`{$brand_name}`, `{$brand_color}`) into all templates.

**Frontend App URL** (Module Settings) replaces the Godmode host in SSO redirect URLs so customers land on your branded domain (e.g. `https://app.resellerdomain.com/sso?token=...`) instead of `brandforge.software`.

---

## Database Tables

**`mod_brandforge_packages`** — Godmode package → WHMCS product mapping

| Column | Type | Description |
|---|---|---|
| `godmode_package_id` | varchar | Godmode package identifier |
| `godmode_slug` | varchar | Package slug (plan_code sent to Godmode) |
| `godmode_name` | varchar | Display name from Godmode |
| `whmcs_product_id` | int | Linked WHMCS product ID (nullable) |

**`mod_brandforge_services`** — provisioned service records

| Column | Type | Description |
|---|---|---|
| `whmcs_client_id` | int | WHMCS client ID |
| `whmcs_service_id` | int | WHMCS service ID (unique) |
| `whmcs_product_id` | int | WHMCS product ID |
| `godmode_service_id` | varchar | UUID returned by `/provision/create` — used for all subsequent API calls |
| `godmode_workspace_id` | varchar | Godmode workspace identifier |
| `godmode_user_id` | varchar | Godmode user identifier |

---

## Project Structure

```
modules/
├── servers/brandforge/
│   ├── brandforge.php              # Module entry point — all WHMCS lifecycle hooks
│   ├── hooks.php                   # WHMCS hooks → Godmode sync_service (no module command)
│   ├── lib/
│   │   ├── Settings.php            # Global settings, credentials, plan-code lookup
│   │   ├── ProductConfigMigration.php # Moves old 10-field product settings to the 1-field layout
│   │   ├── ServiceSync.php         # Builds and sends a service's current state for hooks.php
│   │   ├── GodmodeClient.php       # HTTP client (Bearer auth, timeouts, error handling)
│   │   ├── SsoHandler.php          # SSO URL generation with profile encoding
│   │   ├── ServiceRepository.php   # mod_brandforge_services CRUD + migration
│   │   ├── PackageLookup.php       # WHMCS product → Godmode plan slug resolution
│   │   ├── Mapper.php              # WHMCS params → Godmode API payloads
│   │   ├── Logger.php              # WHMCS Module Log wrapper
│   │   └── Exceptions.php          # GodmodeApiException hierarchy
│   └── templates/
│       ├── clientarea.tpl          # Customer service dashboard (credits, workspaces, SSO)
│       └── sso_redirect.tpl        # SSO auto-redirect page
│
└── addons/brandforge/
    ├── brandforge.php              # Addon entry point + admin page (One-Click Setup)
    └── lib/
        ├── PackageRepository.php   # mod_brandforge_packages CRUD
        ├── PackageSync.php         # Godmode → WHMCS package sync orchestration
        ├── WhmcsProductManager.php # WHMCS product creation and group management
        └── WhmcsServerManager.php  # WHMCS server record creation and management
```

---

## Godmode API Endpoints Used

| Method | Path | Used by |
|---|---|---|
| `GET` | `/api/godmode/v1/provision/ping` | Test Connection |
| `GET` | `/api/godmode/v1/provision/packages` | Package Sync |
| `GET` | `/api/godmode/v1/provision/status?service_id=` | Client area credits and workspace display |
| `POST` | `/api/godmode/v1/provision/create` | CreateAccount — this customer's first package only |
| `POST` | `/api/godmode/v1/provision/add_plan` | CreateAccount (every package after the first) · ChangePackage (grants the new plan) |
| `POST` | `/api/godmode/v1/provision/suspend_plan` | SuspendAccount |
| `POST` | `/api/godmode/v1/provision/unsuspend_plan` | UnsuspendAccount |
| `POST` | `/api/godmode/v1/provision/terminate_plan` | TerminateAccount · ChangePackage (removes the old plan) |
| `POST` | `/api/godmode/v1/provision/suspend` | Not called by the module's hooks — see Service Lifecycle |
| `POST` | `/api/godmode/v1/provision/unsuspend` | Not called by the module's hooks — see Service Lifecycle |
| `POST` | `/api/godmode/v1/provision/terminate` | TerminateAccount — only as a safety confirmation when a customer's last remaining package is terminated |
| `POST` | `/api/godmode/v1/provision/change_package` | Not called by the module's hooks — replaces every active plan on an account, unsafe once a customer can hold more than one. See Service Lifecycle |
| `POST` | `/api/godmode/v1/provision/sso` | Launch BrandForge / View Workspace |
| `POST` | `/api/godmode/v1/provision/sync_service` | `hooks.php` — cancellation requests, manual status changes, deleted services, closed clients. See Real-time sync hooks |

> The `/provision/status` endpoint is optional. If unavailable, the client area dashboard degrades gracefully — credits and workspace sections are hidden but all other functionality continues normally.

---

## Addon Admin Features

`Admin → Addons → BrandForge Package Sync` provides:

- **Setup status** — colored indicator dots for: API credentials, server record, packages synced, products created
- **One-Click Setup** — fully automated wizard (server + packages + products in one click)
- **Sync All** — pull latest packages from Godmode
- **Per-package controls** — Auto Create product, Link to existing product, or Unlink
- **Reset Everything** — clears all plugin data and recreates tables (no phpMyAdmin needed)

---

## License

Proprietary — BrandForge. All rights reserved.

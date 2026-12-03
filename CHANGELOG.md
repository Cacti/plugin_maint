# ChangeLog

Documentation update (unreleased): Refresh README release/source compatibility,
installation guidance and source-checked behavior.

--- develop ---

* dev: Replace constructs deprecated in PHP 8.5 in the integration test client (`$http_response_header`); the replacements also run on PHP 8.2
* security: Require the Maintenance Schedules realm for the device maintenance actions; users with only the Devices realm no longer see the actions or the schedule list, and the actions refuse them
* issue: Read the device action form values through Cacti's request helpers and act only on POST requests; a non-numeric schedule type, interval or schedule id now stops with Cacti's validation error
* issue#84: Treat maintenance windows as start-inclusive and end-exclusive so a poller run at the exact scheduled start is covered
* dev: Run the CI poller with the shared runner group so RRD files and structured directories pass permission verification
* security: Replace the confirmation pages' inline `onClick='cactiReturnTo()'` Cancel buttons with the CSP-safe `cactiReturnTo` class so the pages no longer trip Cacti's Content-Security-Policy script-src-attr directive; see the README for the one-time `applySkin()` snippet needed when running Cacti below 1.2.31 (1.2.31+ binds the class automatically)
* issue: Fix an uncaught `TypeError` from `html_nav_bar()` (the schedules, devices, webseer and servcheck lists passed the `page`/`rows`/`total_rows` request values as strings, which the typed core signature rejects under `declare(strict_types=1)`); the paging arguments are now cast to `int`
* refactor: Move schema management into includes/database.php (the thold model) and relocate functions.php into includes/; setup.php delegates via require_once, and plugin_maint_check_upgrade() now refreshes the schema via db_update_table(), re-registers the is_device_in_maintenance hook against includes/functions.php, and updates the full plugin_config row on a version change. Switches every file inclusion from include/include_once to require/require_once
* dev: Enforce patch coverage of changed lines in CI and remove the inert COMPOSER_ROOT_VERSION env from the Pest step
* dev: Pin the CI database image and shared test dependencies, disable persisted checkout credentials, and limit workflow permissions and runtime
* feature: Add a standard Cacti search filter to the Maintenance Schedules list that also matches the hostname/description/location/site name of associated Thold devices and the hostname/description of associated Servcheck tests
* security: Add a version-safe CSP nonce (`plugin_maint_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* issue: PHPStan level 8 typing pass - hardened parse_ini_file()/db_fetch_row_prepared() result narrowing, widened 2 over-narrow scratch stub types, fixed several !empty()-vs-is_array() narrowing gaps

--- 1.3 ---

* security: Unsafe unserialization when working with schedules
* issue: Fix to keep same local hour for standard and daylight saving time
* issue: Initial start/end date/time no longer kept, always has next interval
* issue: Log calculated next interval
* issue: Fix some PHP 8.1.2 compatibility issues
* issue#15: Fix webseer tab to not show items before schedule is created
* feature#14: Webseer tab functional (webseer plugin update required to use schedule)
* feature#18: Device tab filter
* feature#29: Add Servcheck

--- 1.2 ---

* issue#11: PHP 7.2 compatibility: The each() function is deprecated
* issue#9: Maintenance filtering causes undefined variable error
* feature: New hook for maintenance checks (is_device_in_maintenance)

--- 1.1 ---

* Updates for i18n by contributors
* feature: Update Spanish translation


--- 1.0 ---

* Updates for Cacti 1.0

--- 0.3 ---

* Add dropdown for quick updating of the Scheduled Time
* Add User Friendly Way of Associating/Disassociating Objects
* Allow Plugins to Hook Maintenance Plugin

--- 0.2 ---

* Order by Name by default
* Don't check disabled schedules

--- 0.1 ---

* Initial Version

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.

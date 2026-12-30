# ChangeLog

--- develop ---

* issue#117: Keep the start and end time of recurring schedules across clock changes. When a window started or ended in the hour that daylight saving time skips, the shifted time was stored and every later window was one hour late, shorter, or empty. Now only the window on the day of the change moves, and it starts at the end of the skipped hour. Schedules that were already shifted cannot be corrected automatically, because the original times are not stored: check the start and end of your recurring schedules once after the upgrade (see "Recurring schedules and clock changes" in the README). A recurring schedule that does not end after its start is now reported in the Cacti log
* issue#117: Advance recurring schedules in the time zone of the server when a page is shown in the time zone of the browser, and keep a recurring schedule active at the moment one window ends and the next one starts
* issue#117: Refuse a start or end that does not exist because the clocks go forward at that time, and name it in the message. It was saved as a later time, which a recurring schedule then kept for all windows
* issue#117: Refuse to save a schedule whose start or end is empty or is not a date; an unreadable start was saved as 1970, which put the devices in maintenance at once
* issue#117: Show the devices, WebSeer URLs and Servcheck tests of a schedule when it also holds an object of another type with the same id; the list was empty, or showed objects as part of the schedule that were not
* issue#117: Count the linked WebSeer URLs and Servcheck tests correctly, so that every page of the list can be opened

--- 2.0.1 ---

* issue#110: Declare the PHP version the plugin needs: `INFO` now says `php = 8.0` (the plugin calls `str_starts_with()`, which PHP 8.0 added; nothing in it needs a later PHP), and `setup.php` refuses to install, upgrade or enable the plugin on an older PHP, with a translated message in the Cacti log instead of an undefined-function error, as Thold does

--- 2.0 ---

* security: Require POST, and with it Cacti's CSRF token, for saving a maintenance schedule and for the schedule list and association bulk actions (delete, update time, associate and disassociate devices, WebSeer URLs and Servcheck tests); a GET now changes nothing and returns to the schedule list
* security: Refuse to associate object id 0 from the schedule pages or the Devices page actions; id 0 is the type-wide wildcard that puts every device, WebSeer URL or Servcheck test of that type in maintenance
* security: Require the Maintenance Schedules realm for the device maintenance actions; users with only the Devices realm no longer see the actions or the schedule list, and the actions refuse them
* security: Use prepared statements for the schedule and association queries, and escape the schedule name and the request values echoed into the schedule pages
* security: Add a version-safe CSP nonce (`plugin_maint_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* security: Replace the confirmation pages' inline `onClick='cactiReturnTo()'` Cancel buttons with the CSP-safe `cactiReturnTo` class so the pages no longer trip Cacti's Content-Security-Policy script-src-attr directive; see the README for the one-time `applySkin()` snippet needed when running Cacti below 1.2.31 (1.2.31+ binds the class automatically)
* issue#84: Treat maintenance windows as start-inclusive and end-exclusive so a poller run at the exact scheduled start is covered
* issue#90: Fix the pt-PT plural formula and remove the orphan `ka.mo` catalog
* issue: Refuse to save a schedule whose end is not after its start (the check only raised a message and the schedule was saved anyway), a schedule with an unknown type, or a recurring schedule that does not repeat every day or every week
* issue: Stop a recurring schedule with a zero or non-whole-day interval from looping forever or aborting the poller; the schedule stays inactive and a warning is logged
* issue: Fix `Unknown column t.display_name` errors when filtering Servcheck tests (plugin_servcheck 0.3 renamed the column to `name`)
* issue: Read the device action form values through Cacti's request helpers and act only on POST requests; a non-numeric schedule type, interval or schedule id now stops with Cacti's validation error
* issue: Strip HTML angle brackets from the schedule name entered in the Devices page quick maintenance action, as the schedule edit form already does
* issue: URL-encode the filter text on the Devices, WebSeer and Servcheck tabs of a schedule
* issue: Fix an uncaught `TypeError` from `html_nav_bar()` (the schedules, devices, webseer and servcheck lists passed the `page`/`rows`/`total_rows` request values as strings, which the typed core signature rejects under `declare(strict_types=1)`); the paging arguments are now cast to `int`
* issue: PHPStan level 8 typing pass - hardened parse_ini_file()/db_fetch_row_prepared() result narrowing, widened 2 over-narrow scratch stub types, fixed several !empty()-vs-is_array() narrowing gaps
* feature: Add a standard Cacti search filter to the Maintenance Schedules list that also matches the hostname/description/location/site name of associated Thold devices and the hostname/description of associated Servcheck tests
* feature: Add Ukrainian, Bosnian, Croatian and Serbian catalogs, and 15 African locales (af-ZA, am-ET, ar-EG, ar-MA, fr-MA, fr-SN, ha-NG, ig-NG, mg-MG, rw-RW, so-SO, sw-KE, xh-ZA, yo-NG, zu-ZA) matching Cacti core
* feature: Remove files listed as tombstones in `manifest.json`, and the `tests/` tree, from the plugin directory on upgrade
* dev: Move schema management into includes/database.php (the thold model) and relocate functions.php into includes/; setup.php delegates via require_once, and plugin_maint_check_upgrade() now refreshes the schema via db_update_table(), re-registers the is_device_in_maintenance hook against includes/functions.php, and updates the full plugin_config row on a version change. Switches every file inclusion from include/include_once to require/require_once
* dev: Require PHP 8.0 or later; CI tests PHP 8.2 through 8.6, and the code uses PHP 8 idioms such as `str_starts_with()` and `??`
* dev: Replace constructs deprecated in PHP 8.5 in the integration test client (`$http_response_header`); the replacements also run on PHP 8.2
* dev: Add Pest unit, security and end-to-end tests, and enforce patch coverage of changed lines in CI
* dev: Validate translation catalogs and the POT template in CI
* dev: Pin the CI database image, shared test dependencies and third-party actions by commit, disable persisted checkout credentials, and limit workflow permissions and runtime
* dev: Run the CI poller with the shared runner group so RRD files and structured directories pass permission verification
* dev: Refresh the README release/source compatibility, installation guidance and source-checked behavior, note that plugin_servcheck replaces the deprecated WebSeer plugin, and move the coding agent instructions to AGENTS.md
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

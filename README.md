# maint

The Cacti maint plugin is for the scheduling of maintenance so that Thold /
Webseer / Servcheck / Other plugins will not alert during that time period.

## Versions and compatibility

This README describes the `develop` source branch.

| Code | Plugin version | Minimum Cacti declared in `INFO` |
| --- | --- | --- |
| [Published v2.0.1](https://github.com/Cacti/plugin_maint/releases/tag/v2.0.1) | 2.0.1 | 1.2.29 |
| [Source branch](https://github.com/Cacti/plugin_maint/blob/develop/INFO) | 2.0.1 | 1.2.29 |
| [Published v1.3](https://github.com/Cacti/plugin_maint/releases/tag/v1.3) | 1.3 | 1.2.0 |

2.0.1 is the current release; 2.0 was the previous release.

Use the published release’s assets and tagged documentation when installing that
package. Branch code can include later changes, even when its version number
matches the release. This branch requires PHP 8.0 or later; Cacti’s own PHP and
database requirements also apply.

Install this plugin in **`<cacti-root>/plugins/maint`**, using the directory
name `maint` rather than `plugin_maint`.

See [CHANGELOG.md](https://github.com/Cacti/plugin_maint/blob/develop/CHANGELOG.md) for the version history.

## Cacti compatibility

If you are running a version of Cacti below 1.2.31, please add the function
below to the `applySkin()` function in `include/layout.js` to enable the Cancel
buttons on forms to work:

```js
$(document).off('click.cactiReturnTo', '.cactiReturnTo')
    .on('click.cactiReturnTo', '.cactiReturnTo', function(event) {
        event.preventDefault();
        cactiReturnTo($(this).attr('data-url'));
    });
```

## Installation

To install the plugin, please refer to the Plugin Installation Documentation

## Usage

Schedules are managed under **Management -> Maintenance Schedules**.  Access
requires the **Maintenance Schedules** realm, which is part of the System
Administration role.

Each schedule is either **One Time** or **Recurring**.  A schedule applies to
Devices, and to WebSeer and Servcheck entries when those plugins are enabled.

WebSeer is deprecated: [plugin_servcheck](https://github.com/Cacti/plugin_servcheck)
replaces it. Plan your migration: recreate WebSeer URLs as Servcheck tests and
associate those tests with your maintenance schedules.

From the Device list, use the actions **Enable maintenance for this device
(now+1h)** and **Add device(s) to existing maintenance schedule** to place
Devices in maintenance without editing a schedule.

Other plugins can ask whether a Device is in maintenance through the
`is_device_in_maintenance` hook, which this plugin implements.

### Recurring schedules and clock changes

A recurring schedule keeps its local start and end time when daylight saving
time starts or ends. In spring, one hour does not exist on the day of the
change. On that day only:

- A start in that hour moves to the end of the hour. A daily window from 02:30 to
  03:45 runs from 03:00 to 03:45.
- An end in that hour moves one hour later. 01:00 to 02:30 runs from 01:00 to
  03:30.
- A window that lies in that hour keeps its length. 02:00 to 03:00 runs from
  03:00 to 04:00.

In autumn, one hour comes twice. A window that starts or ends in that hour uses
the first of the two. A window that starts before the repeated hour is over and
ends after it is one hour longer on that day, because it keeps its local times.

Some places change by half an hour. The same rules apply to that half hour.

The first window of a schedule cannot start or end at a time that does not
exist, because the plugin then cannot store the time that you entered. The page
refuses it and names the time. Select another date for the first window. The
same applies to a date that a time zone skipped, such as 30 December 2011 in
Samoa.

Version 2.0.1 and earlier stored the moved time, so all later windows stayed
moved. The original times are not stored, so an upgrade cannot restore them.
Check your recurring schedules once after the upgrade:

1. Open **Management -> Maintenance Schedules**.
2. Compare **Start** and **End** of each recurring schedule with the times that
   you planned. Look for a start or end that is one hour late, and for a start
   that is the same as the end.
3. Edit each wrong schedule, set the start and end again, and save it.

This query lists the recurring schedules with the shortest first. A length of 0
minutes or less means that the schedule was never active after the change. The
times are in the time zone of the database session:

```sql
SELECT id, name, FROM_UNIXTIME(stime) AS start, FROM_UNIXTIME(etime) AS end,
    (etime - stime) / 60 AS minutes
FROM plugin_maint_schedules
WHERE mtype = 2
ORDER BY minutes, name;
```

The plugin also writes a warning to the Cacti log when it advances a recurring
schedule that does not end after its start.

## Possible Bugs

If you find a problem, let us know! [Report a bug!](http://cacti.net/bugs.php)

## Future Changes

Got any ideas or complaints, please see the forums.  If you find a bug, they can
be logged on GitHub.

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.

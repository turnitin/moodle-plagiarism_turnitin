Announcement - Issues page merged with Turnitin's support page
================

In order to be able to better monitor incoming issues, we are consolidating the 3 issues pages for the 2 plagiarism plugins and Direct v2 with our existing support area.

The support area is how our team currently monitors issues for every other area of Turnitin. Therefore, we will be closing the Issues pages. If you have issues with the Turnitin plagiarism plugin, please raise them here: https://helpcenter.turnitin.com/hc/en-us/requests/new

The team appreciates your ongoing support and contributions. Thank you!

Turnitin Plagiarism plugin for Moodle
=====================================

Please be aware that the **Develop** branch should not be considered production ready, although it contains the latest fixes and features it may contain bugs. It should be avoided in favour of the **Master** branch which is the latest available branch that has been through the QA process. Please make any pull requests you would like to make to the develop branch.

For running behat tests in Moodle 3.9 and above, please use the behat_39+ branch. There are some deprecated form settings methods in Moodle that throw warnings during behat test runs causing failures, unfortunately this is the only way around this issue as we don't want have different plugin branches per Moodle version. 

To see what has changed in recent versions of the plagiarism plugin, see the [CHANGELOG](https://github.com/turnitin/moodle-plagiarism_turnitin/blob/master/CHANGELOG.md).

If you would like to contribute to the plugin please see our [CONTRIBUTIONS](https://github.com/turnitin/moodle-plagiarism_turnitin/blob/master/CONTRIBUTIONS.md) page.

If you are having issues, please consult our [TROUBLE SHOOTING](https://github.com/turnitin/moodle-plagiarism_turnitin/blob/master/TROUBLESHOOTING.md) page.

Installation
------------

Before installing this plugin firstly make sure you are logged in as an Administrator and that you are using Moodle 4.1 or higher.

The Plagiarism Plugin can be used within the following Moodle modules:

- Assignments
- Forums
- Quiz
- Workshops

To install, you need to copy all the files into the plagiarism/turnitin directory in your Moodle installation. You should then go to `"Site Administration" > "Notifications"` where you should follow the on screen instructions.

Plagiarism plugins also need to be enabled before this plugin can be used. You can do this by going to `"Site Administration" > "Advanced Features"` and ticking the "Enable plagiarism plugins" box before saving.

You can set default values and whether the plugin is enabled within Moodle modules by going to `"Site Administration" > "Plugins" > "Plagiarism prevention" > "Turnitin plagiarism plugin"`.

To create/update assignments, process submissions and update grades your moodle environment will need to have cron job running regularly. For information on how to do this please consult https://docs.moodle.org/en/Cron.

Audit logging
=====================================

Administrative actions are recorded as Moodle events: default settings changes, errored submission deletes, user unlink/relink, API credential and configuration changes, and single and bulk resubmits. The events are written to every enabled log store (by default the standard log, viewable in `"Site Administration" > "Reports" > "Logs"`) whether or not Diagnostic Mode is on. Each entry records the acting user (`userid`), the IP address, the time, the context and the fields listed below. Retention follows the log store settings, e.g. "Keep logs for" (`logstore_standard | loglifetime`) for the standard log.
To view the API Logs and Activity Logs, please enable Diagnostic Mode in the plugin's settings page. The logs can be downloaded from the plugin's Logs tab.

API credential and configuration changes made on the plugin's configuration page are written to `"Site Administration" > "Reports" > "Config changes"` with the old and new values. Each change also triggers Moodle's core `\core\event\config_log_created` event. The Turnitin secret key and pseudonymisation salt are always masked.

| Event | Triggered when | Context | Object (`objectid`) | Related user | Other fields |
|---|---|---|---|---|---|
| `\plagiarism_turnitin\event\default_setting_updated` | An admin changes a plugin default setting | System | `plagiarism_turnitin_config` row | – | `name`, `oldvalue`, `value` |
| `\plagiarism_turnitin\event\error_submission_deleted` | An admin deletes an errored submission | Module | `plagiarism_turnitin_files` row | Submission owner | `cm`, `oldstatuscode` |
| `\plagiarism_turnitin\event\submission_requeued` | An errored submission is resubmitted, individually or in bulk | Module | `plagiarism_turnitin_files` row | Submission owner | `cm`, `bulk` |
| `\plagiarism_turnitin\event\user_unlinked` | An admin unlinks a Moodle user from their Turnitin account | System | `plagiarism_turnitin_users` row | Unlinked user | `oldturnitinuid`, `mappingdeleted` |
| `\plagiarism_turnitin\event\user_relinked` | An admin relinks a Moodle user to Turnitin | System | `plagiarism_turnitin_users` row | Relinked user | `turnitinuid` |
| `\core\event\config_log_created` | An admin changes the plugin's API credentials or configuration | System | `config_log` row | – | `name`, `oldvalue`, `value`, `plugin` (secrets masked) |

When Diagnostic Mode is enabled, the plugin also writes a troubleshooting activity log, which can be downloaded from the plugin's Logs tab. Each line has the format `<timestamp> (<ACTIVITY>) [User ID: <id>, IP: <address>] - <message>`. For cron and other CLI runs the IP is shown as `n/a (CLI)`. This log is not an audit trail: it is off by default and keeps only the 10 most recent daily files.

On Behat tests
=====================================

Recently we fixed our existing Behat tests to work with Moodle 4.5 and 5.0. As is sometimes the case with Gherkin tests, there could be occasional timeouts or slight variations between browsers.

If you would like them yourself along with the other Moodle tests, please include these Environment variables (you can find them in your Site administration -> Plugin configuration):

TII_ACCOUNT: [your Turnitin account ID]
TII_SECRET: [your 8-character secret]
TII_APIBASEURL: "https://api.turnitin.com"
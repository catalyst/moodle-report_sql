# Changelog

## [2026121709] - 2026-12-23

### Added

- Show the reports linked to a course on that course's Reports page, so teachers can open them in one click.

## [2026121708] - 2026-12-22

### Added

- Let people download a report's results through web services and file links, in any enabled download format.
- Add an "Export API" page for each report, in the actions menu on the reports list, showing the exact download links and settings to use with your API key.
- Add a ready-made "SQL report export" web service, so an API token for downloads can be created without setting up a service by hand.

## [2026121707] - 2026-12-22

### Changed

- Always show table names with their braces in the SQL editor, and remove the setting that hid them.
- Accept table names written as `prefix_user`, as in the Moodle documentation examples, and save them as `{user}`.

## [2026121706] - 2026-12-22

### Changed

- Point the documentation links at the Catalyst repositories.
- Float the documentation contents list in the margin only when there is room, otherwise keep it inline above the content.

## [2026121705] - 2026-12-22

### Changed

- Sort the list of report sources by name by default.
- Move the Bulk actions and Report usage buttons to the top of the report sources list.

## [2026121704] - 2026-12-22

### Added

- Record an entry in the site log with the old and new SQL whenever a SQL data source is edited.

### Fixed

- Stop a data source being logged as published again each time its SQL is edited.
- Show names and SQL in the site log as typed, without characters like `&` and `<` turning into codes, and keep the line breaks of the SQL.

## [2026121703] - 2026-12-22

### Removed

- Remove the separate approver permission. Anyone who can author a report can now publish it, and changing the SQL of a published report no longer sends it back to draft.

## [2026121702] - 2026-12-22

### Fixed

- Fix an SQL error when a report's query ends with a comment.

## [2026121701] - 2026-12-21

### Added

- Let system administrators block extra tables from `config.php`, so no admin can unblock them in the settings page.

### Changed

- Block more tables that hold credentials and secrets by default, such as LTI secrets, plugin credentials, AI provider keys and mobile push tokens.
- Block more sensitive columns by default, such as enrolment keys and quiz passwords.

## [2026121602] - 2026-12-16

### Fixed

- Fix charts so they use the report you picked when linked from a block.

## [2026121601] - 2026-12-16

### Fixed

- Stop block-linked reports from showing data for courses the viewer cannot access.
- Scope charts to the course of the page they are shown on.

## [2026121600] - 2026-12-16

### Fixed

- Show only the current course's data in reports linked from a course block.

## [2026121500] - 2026-12-15

### Fixed

- Show no course for global reports run on the site home page.

## [2026120701] - 2026-12-08

### Changed

- Ask for confirmation before editing a published report.
- Only approvers can change the SQL of a published report.

### Fixed

- Stop report ids from jumping up each time a report is edited.

## [2026120700] - 2026-12-07

### Added

- Add an option to hide the download buttons on a report.

## [2026120400] - 2026-12-03

### Added

- Add the download button option to the custom report import.

## [2026112002] - 2026-12-03

### Added

- Add select none, skip existing and auto-publish options to the report import page.

## [2026112001] - 2026-12-02

### Fixed

- Fix a redirect error on the import page.

## [2026112000] - 2026-11-20

### Added

- Support Microsoft SQL Server.

## [2026091012] - 2026-11-13

### Changed

- Move the admin pages under their own category.

## [2026091009] - 2026-11-13

### Changed

- Clarify the wording that separates a data source from a report.

## [2026091005] - 2026-11-12

### Fixed

- Make report previews wait for the report to become available.

## [2026091004] - 2026-11-12

### Added

- Add a principles document and a floating table of contents to the help pages.
- Add icons to buttons, and a link to view the report from the usage summary.
- Link from the report name to its edit page.

### Changed

- Simplify the usage report summary and move form buttons to the bottom of the form.

### Fixed

- Fix the breadcrumbs on the edit, user docs, samples and usage pages.
- Fix an error on pages that read the page URL before it was set.

## [2026091003] - 2026-11-11

### Added

- Support PHP 8.4.

## [2026091002] - 2026-11-10

### Added

- Check queries with a PostgreSQL and MySQL SQL parser before they run.

## [2026091000] - 2026-10-27

### Changed

- Block denied tables and columns more accurately.

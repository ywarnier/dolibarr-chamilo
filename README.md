# Chamilo for Dolibarr

Manage a school in [Dolibarr](https://www.dolibarr.org) and keep [Chamilo](https://chamilo.org) in sync.

Courses and sessions are Dolibarr service products (with their language, dates and price), students belong to parents who are Dolibarr customers, teachers are Dolibarr employees, and the actions taken in Dolibarr are sent to Chamilo through its REST API.

- Module number: `104802`, technical name `chamilo` (directory `htdocs/custom/chamilo`), version `0.1.0`
- Requires Dolibarr 24.0 or later, PHP 8.1 or later, MySQL or MariaDB
- License: GPL v3 (see `LICENSE`)

## Status

This is an early version. The plumbing and the catalogue work, the people-related features are still to come.

| Area | State |
|---|---|
| Connection to Chamilo (API key, connection test) | Done |
| Synchronization queue (retries, backoff, cron) | Done |
| Courses and sessions imported from Chamilo as service products | Done |
| `dolibarr_id` and `price` extra fields in Chamilo | Done |
| Creating a session in Dolibarr and in Chamilo | Done |
| Creating and editing a course (label, price, visibility) from Dolibarr | Done |
| Teachers: Dolibarr employees with a Chamilo account, assigned to courses and sessions | Done |
| Students and their parents, parents who follow their children in Chamilo, enrolment in courses and sessions | Done |
| Classes of students, mirrored in Chamilo, and announcements to all the parents of a class | Done |
| Billing: draft invoices, or draft orders, to the paying parents for enrolments and for the extra activities of a class | Done |
| Rooms (Dolibarr Resources module) and attendance dates, mirrored in Chamilo as rooms and attendance calendars | Done |
| Attendance read back from Chamilo (who was present at each date) | Done |
| Synchronization log screen (retry, filter, purge) | Done |
| Reconciliation report (differences between Dolibarr and Chamilo, with the jobs that fix them) | Done |
| Other synchronization from Chamilo to Dolibarr (changes made to courses and sessions in Chamilo) | Planned |
| MCP tools, so that every feature of the module can be driven through Dolibarr's MCP server (see doc/MCP.md) | Done |

See [ChangeLog.md](ChangeLog.md) for what changed in each version.

## How it works

Dolibarr is the place where things are created and edited. Each change that has to reach Chamilo becomes a job in a queue (`llx_chamilo_syncqueue`). A scheduled job, or the **Synchronize now** button, sends the pending jobs. A job that fails because Chamilo is unreachable is retried with a growing delay; a job that fails for a reason that will not go away (a validation error, a refused permission) stops and shows its error.

Chamilo is reached with an **external API key** issued for an administrator service account (`chamilo:security:generate-external-api-key`). No password is stored and no OAuth flow is involved.

Every object that exists on both sides is linked by an id on each side: the Chamilo id in the School tables, and the Dolibarr product id in the `dolibarr_id` extra field in Chamilo. Looking an object up by that id before creating it is what keeps a retry from creating a duplicate.

## Documentation

- [INSTALL.md](INSTALL.md): requirements and installation.
- [doc/ADMIN_GUIDE.md](doc/ADMIN_GUIDE.md): configuration, rights by screen, the sync queue, MCP set-up, troubleshooting.
- [doc/USER_GUIDE.md](doc/USER_GUIDE.md): day-to-day use for school staff, every option with its effect in Dolibarr and in Chamilo, and how to use the module through an AI assistant.
- Languages: `langs/en_US` (the source) and `langs/fr_FR` are written by hand. The other locales are machine translations of en_US that no native speaker has reviewed (`langs/<locale>/chamilo.lang`); a locale without a directory falls back to its main language (`de_AT` to `de_DE`). `php test/cli/lang_check.php` checks every file against en_US.
- [doc/MCP.md](doc/MCP.md): the reference of the 46 MCP tools. Setting the server up is in the administrator guide, using it in the user guide.

## Chamilo side

The module relies on Chamilo API features that are in Chamilo's `master` branch:

- the external API key authentication;
- `PATCH` and `DELETE` on courses (administrators only);
- the class routes `GET /api/usergroups/{id}/subscriptions` and `PUT /api/usergroups/{id}/users|sessions|courses` (administrators only);
- the correct `nbrCourses` counter when a course is linked to a session through the API;
- `GET /api/sessions/{id}/students` and `POST /api/sessions/{id}/students/subscribe` and `unsubscribe` (administrators only), to enrol and remove students of a session;
- the creation of a user on a portal (`POST /api/access_urls/{id}/user`) and the course user actions (`POST /api/course-users/actions/subscribe` and `unsubscribe`), which already exist.

## Layout

```text
core/modules/modChamilo.class.php   Module descriptor: rights, menus, cron job, init and remove
sql/llx_chamilo.sql                 Schema, created on enable and kept on disable
class/                             ActionsChamilo (hook), mcp/ (the MCP tools), SchoolReconcile, SchoolSyncLog, SchoolAttendancePull, SchoolRoom, SchoolRoomSync, SchoolSchedule, SchoolScheduleSync, SchoolBilling, SchoolClass, SchoolClassSync, ChamiloClient, SyncQueue, SchoolCron, SchoolCatalog, ChamiloSetup, SchoolAccount, SchoolSessionSync, SchoolTeacherSync, SchoolStudent, SchoolStudentSync
lib/                               school_bootstrap.inc.php (loads Dolibarr), school.lib.php, schoollogic.lib.php (pure rules)
admin/setup.php                    Connection settings and the "Prepare Chamilo" steps
index.php course_list.php          Pages
session_list.php session_card.php
teacher_list.php assign_teachers.php
student_list.php student_card.php parent_children.php
class_list.php class_card.php billing.php
room_list.php schedule.php sync_log.php reconcile.php
core/modules/mailings/             Recipient selector of the Emailing module: the parents of a class
core/triggers/                     Queues the update of a teacher's Chamilo account when the Dolibarr user changes
langs/{en_US,fr_FR}/chamilo.lang    Translations
test/phpunit/                      Tests of the pure rules
```

No core file of Dolibarr is changed.

## Tests

The tests of the pure rules (URL handling, backoff, mapping of Chamilo data, prices, usernames) do not load Dolibarr:

```bash
phpunit --no-configuration --do-not-cache-result test/phpunit/SchoolLogicTest.php
```

PHPUnit 13 needs PHP 8.4 or later.

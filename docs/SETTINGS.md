# CRM Hub — Settings Reference

Every admin setting is stored via `IAppConfig` under the app id `crmhub_nc_app`.
They are read through `getValueString(Application::APP_ID, '<key>', '<default>')`
and written by `ConfigController::setConfig()` (`PUT /apps/crmhub_nc_app/config`).

The admin page (`src/adminSettings.js`) renders each field with an info button.
When you add, rename or remove a setting, update **all** of:

1. `src/adminSettings.js` — field + info popover text,
2. `lib/Settings/Admin.php` — initial state for the page,
3. `lib/Controller/ConfigController.php` — `getConfig()` and `setConfig()`,
4. this document.

## Settings shown on the admin page

| Key | Default | Read by | Purpose |
|---|---|---|---|
| `windmill_token` | *(empty)* | `Middleware/WindmillAuthMiddleware` | Encrypted bearer token required on `/api/integrations/*` (`email/match`, `email/archive`, `funnel/event`). Empty or expired → every integration call gets 401. Written/rotated via `setConfig()` or `POST /config/rotate-token`. |
| `email_archive_subfolder` | `Correspondence` | `Controller/IntegrationsController::emailArchive` | Subfolder under the project folder where Windmill's `.eml` archive call writes files, grouped as `YYYY-MM/`. |
| `case_files_path` | `Law_Firm/Case_Files` | `Listener/TagAssignedListener`, `Service/CaseAdoptionService` | Root (relative to each user's files root) holding case folders. Each case is a direct child containing `.case_meta.json`. |
| `deck_project_board_ids` | `22,12,13,23` | `Service/CaseAdoptionService` | Deck board IDs searched for the card whose title equals the case folder name. |
| `case_adoption_tags` | `Business Sale,Compliance Memo,FDD Review,Franchise Exit` | `Listener/TagAssignedListener`, `Service/CaseAdoptionService` | Systemtag **names** that trigger case adoption. Names, not IDs — rename a tag and you must update this list. |
| `calendar_include_ids` | *(empty = all)* | `Service/CalendarIngestionService` | CalDAV calendar IDs the read-only Calendar & Tasks ingestion follows. |
| `contact_import_addressbook` | *(empty = all own books)* | `Service/ContactImportService` | Address-book URI the dashboard **Import contacts** action reads (usually `contacts`). Blank = every address book the user owns; shared books are never imported. |
| `case_adoption_enabled` | `no` | `BackgroundJob/CaseAdoptionJob` | Toggles the daily fallback sweep of `case_files_path`. **The tag listener is the primary trigger and is not gated by this.** |

### Retired settings

- `default_project_folder` — removed in 0.4.2. It only fed
  `ProjectService::autoProvisionFolder()`, whose only caller was an
  `autoCreateFolder` flag that nothing ever sent. Folder creation is owned by
  the Windmill intake flow. `Version0017…` deletes any stored value.
- `gh_base_url`, `gh_api_key` — Groundhogg integration, removed in 0.4.0 (V0009).
- `onboarding_*` — removed in 0.4.0 (V0011).
- `cal_error_count`, `cal_last_error`, `cal_last_error_at` — removed in 0.4.0 (V0016).

## Settings not on the admin page

Settable through `PUT /apps/crmhub_nc_app/config` or
`occ config:app:set crmhub_nc_app <key> --value=<v>`:

| Key | Default | Read by | Purpose |
|---|---|---|---|
| `activity_log_retention_days` | `180` | `BackgroundJob/ActivityLogPruningJob` | Days of activity history kept (daily prune, clamped 7–3650). |
| `overdue_threshold_days` | `0` | `BackgroundJob/OverdueProjectJob` | Days past `due_date` before a project is flagged overdue. |
| `deck_reverse_provisioning` | `no` | `Listener/DeckCardCreatedListener` | Opt-in: creating a Deck card auto-creates a CRM project. |
| `deck_reverse_board_id` | `0` | `Listener/DeckCardCreatedListener` | Board the reverse sync watches (0 = off). |
| `windmill_token_expires_at` | `0` | `Middleware/WindmillAuthMiddleware` | Unix timestamp; 0 = never. Set by `POST /config/rotate-token?ttlDays=`. |
| `contact_import_status` | `inactive` | `Service/ContactImportService` | Default status for newly imported contacts when the import dialog does not send one. |

## Background jobs (appinfo/info.xml)

| Job | Interval | Purpose |
|---|---|---|
| `ActivityLogPruningJob` | daily | Delete activity older than `activity_log_retention_days` |
| `OverdueProjectJob` | daily | Flag overdue projects (notify owner) |
| `CaseAdoptionJob` | daily (disabled unless `case_adoption_enabled=yes`) | Sweep `case_files_path` for unlinked case folders |
| `AdoptCaseJob` | one-shot | Delayed adoption for a single folder, queued by `TagAssignedListener`, retries at +30/+60 min |

## occ commands

- `occ crmhub_nc_app:adopt-cases` — run the case adoption sweep manually and print counts.
- `occ crmhub_nc_app:ingest-calendar` — backfill Calendar & Tasks links from existing CalDAV objects.

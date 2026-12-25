# CRM Hub — Developer Guide

How the app is wired together. Read this before adding a listener, route, job,
command or setting.

## What the app is

CRM Hub is a **linker**, not a replacement for Nextcloud apps:

| Data | System of record |
|---|---|
| Contacts | Nextcloud Contacts (CardDAV vCards) — CRM keeps a `reidel_contacts_cache` row pointing at the vCard UID |
| Case files | Nextcloud Files, created by the Windmill intake flow at `Case_Files/<case>` with a `.case_meta.json` |
| Project cards | Nextcloud Deck, card title = case folder name, on the client-project boards |
| Projects / notes / activity | CRM's own tables |
| Mail | Nextcloud Mail — CRM only **observes** (`NewMessagesSynchronized`, `MessageSentEvent`) and logs activity; it never sends and never stores `.eml` (Windmill's `/api/integrations/email/archive` does that) |
| Calendar & Tasks | Nextcloud Calendar (VEVENT) and Calendar VTODOs = Tasks — CRM **only reads** (CalDAV events) and stores `reidel_calendar_links` |

Golden rule: **the CRM never writes into another app** except the managed block
it owns in the contact vCard NOTE, and creating/updating its own Deck/project
links when the admin opts in. Everything inbound is event-driven and read-only.

## Registration — `lib/AppInfo/Application.php`

`register()` (not `boot()`) registers search provider, dashboard widget,
notifier, middleware and **all event listeners**.

> **Never call `class_exists()` on another app's event class inside `register()`.**
> Nextcloud builds its Composer autoloader per request and Composer caches a
> failed lookup in `missingClasses` for the rest of the request. A registration
> time `class_exists()` before that app has registered its PSR-4 prefix leaves
> the class permanently unloadable in that request (this caused HTTP 500s in
> Deck — issue #1, fixed in 0.4.1). Register the listener unconditionally; guard
> the *body* of `handle()` instead.

## Event listeners — `lib/Listener/`

| Listener | Event | Purpose |
|---|---|---|
| `TagAssignedListener` | `OCP\SystemTag\TagAssignedEvent` | **Primary case-adoption trigger.** A configured client-project tag on a `Case_Files` folder queues `AdoptCaseJob` (+15 min, deduped) and can re-type an already adopted project (`TYPE_TAG_CHANGED`). |
| `CalendarObjectListener` | `OCP\Calendar\Events\CalendarObjectCreated/Updated/DeletedEvent` | Read-only Calendar & Tasks ingestion → `reidel_calendar_links`. VEVENT = event, VTODO = task. |
| `MailMessagesSynchronizedListener` | `OCA\Mail\Events\NewMessagesSynchronized` | Inbound activity (matches sender), dedupe on RFC Message-ID. |
| `MailMessageSentListener` | `OCA\Mail\Events\MessageSentEvent` | Outbound activity (matches `LocalMessage::getRecipients()`). |
| `CardCreated/Updated/DeletedListener` | `OCA\DAV\Events\Card*Event` | Mirror vCard changes into `reidel_contacts_cache` (parses NOTE, CATEGORIES, `X-TALLY-SUBMISSION-ID`). |
| `DeckCardCreated/Updated/DeletedListener`, `DeckBoardUpdatedListener` | `OCA\Deck\Event\*` | Keep project ↔ Deck card in sync; optional reverse provisioning (off by default). |
| `NodeRenamed/Deleted/Written/CopiedListener`, `NodeSharedListener` | `OCP\Files\Events\*`, `OCP\Share\Events\ShareCreatedEvent` | Keep `folder_path` in sync, log file uploads/shares, null the FK on folder delete. **Listeners must ignore dot-files** (e.g. `.case_meta.json`) — a write to the meta file must not log a phantom upload. |
| `BeforeTemplateRenderedListener`, `LoadContactsOcaApiListener` | — | Inject the Contacts-app panel script. |

Listener bodies are guarded with `class_exists()` / `instanceof` — that is
where the soft-dependency check belongs.

## Services — `lib/Service/`

| Service | Responsibility |
|---|---|
| `CaseAdoptionService` | Reads `.case_meta.json`, finds the contact (by `submission_id`, then email), finds the Deck card by exact folder-name title on the configured boards, creates the project, backfills contact fields, logs a `case_adopted` activity and **merges** `crm_*` ids back into `.case_meta.json`. Idempotent on folder node id / `submission_id`. Never creates contacts. |
| `ContactCacheService` | vCard ↔ CRM row. `parseVCard()` reads EMAIL/TEL/ORG/N/FN, NOTE (referral / origination URL / lead source), CATEGORIES (tags) and `X-TALLY-SUBMISSION-ID`, and strips the CRM block. `updateCardDav()` **merges** into the existing vCard (never wipes Windmill's NOTE/CATEGORIES) and writes the managed `[Reidel CRM Hub] … [/Reidel CRM Hub]` NOTE block so CRM fields are visible/searchable in Contacts. |
| `ProjectService` | Project CRUD; the CRM does **not** create project folders any more (Windmill owns folder creation). |
| `ActivityService` | Logs `reidel_activity_log` rows, bumps `contact.last_activity_at`, supports a `dedupeKey`. Activity types are constants here and must also have a label in `lib/Activity/Provider.php` and a timeline entry in `src/components/ActivityTimeline.vue`. |
| `CalendarIngestionService` | ICS parse + matching: case number in SUMMARY/DESCRIPTION → project; ATTENDEE/ORGANIZER email → contact (owner-isolated), plus sole active project. |
| `ContactImportService` | Bulk-imports the user's own CardDAV address books (`CardDavBackend::getUsersOwnAddressBooks` → `getCards`) through the normal `upsertFromVCard()` path in **quiet** mode. Skips vCards whose e-mail already belongs to another CRM record (global UNIQUE(email)). Idempotent by vCard UID. Used by `POST /api/contacts/import-from-contacts` (dashboard **Import contacts** button). |
| `NotificationService`, `NoteService`, `RelationService` | Notifications, notes, project↔contact relations. |

## Contact status values

The UI recognises four contact statuses (`statusKey()` in `Sidebar.vue`, `HeaderCard.vue`, `Home.vue`, `ProjectsCard.vue`):

| Value | Meaning | Colour |
|---|---|---|
| `active` | Current client / live relationship (default for new records) | green |
| `prospect` | Lead or prospective client — no engagement yet | amber |
| `inactive` | **Former client or industry colleague** — imported bulk contacts default here | red / grey |
| `archived` | Closed / no longer tracked | grey |

Used by the contact list filter, the sidebar dot and the header badge. Only these four values are styled; anything else falls back to `active`.

## Controllers & routes — `lib/Controller/`, `appinfo/routes.php`

| Group | Controller | Auth |
|---|---|---|
| SPA API | `ContactsApiController`, `ProjectsApiController`, `NotesApiController`, `RelationsApiController`, `DashboardApiController`, `AnalyticsApiController`, `ExportApiController`, `RecordOpsController` | logged-in user (`NoAdminRequired`) |
| Admin config | `ConfigController` (`GET/PUT /config`, `POST /config/rotate-token`) | admin |
| Contact import | `ContactsApiController::importFromContacts` (`POST /api/contacts/import-from-contacts`) | logged-in user, own address books only; sends one `contacts_imported` notification |
| Machine API | `IntegrationsController` (`POST /api/integrations/email/match`, `email/archive`, `funnel/event`) | bearer token via `Middleware/WindmillAuthMiddleware` (encrypted `windmill_token` in app config) |
| Misc | `PageController` (app page), `DiagnosticController` | logged-in user |

Adding a machine endpoint: put it on `IntegrationsController` so the middleware
covers it; do not add a new bearer check elsewhere.

## Background jobs — `lib/BackgroundJob/` (declared in `appinfo/info.xml`)

| Job | Interval | Notes |
|---|---|---|
| `ActivityLogPruningJob` | daily | honours `activity_log_retention_days` |
| `OverdueProjectJob` | daily | honours `overdue_threshold_days` |
| `CaseAdoptionJob` | daily | sweep; **disabled unless `case_adoption_enabled=yes`** (safety net, the tag listener is primary) |
| `AdoptCaseJob` | one-shot | queued by `TagAssignedListener` via `IJobList::scheduleAfter()`; retries +30/+60 min if the contact isn't there yet |

When adding a job: register it in `appinfo/info.xml` **and** document it in
`docs/SETTINGS.md`. `AdoptCaseJob` is scheduled, not declared in `info.xml`.

## occ commands — `lib/Command/` (declared in `appinfo/info.xml`)

- `occ crmhub_nc_app:adopt-cases` — run the adoption sweep manually, prints counts.
- `occ crmhub_nc_app:ingest-calendar` — backfill `reidel_calendar_links` from existing CalDAV objects.

## Database — `lib/Db/`, `lib/Migration/`

- Use `QBMapper` (or `IQueryBuilder` for joins) — no raw SQL.
- Tables are prefixed `reidel_`; every schema change is a new
  `VersionNNNNDateYYYYMMDDHHMMSS.php` migration with guarded `hasTable`/
  `hasColumn` calls (idempotent on both fresh installs and upgrades).
- The latest migration number is the next one to bump — check `lib/Migration/`
  before adding.
- `Version0017…` is the current head (dropped the retired
  `default_project_folder` setting).

## Frontend — `src/`

- `src/main.js` boots the SPA (`App.vue` → `NcContent` + `NcAppNavigation` + `NcAppContent`).
  The nav toggle is absolutely positioned by Nextcloud — `.rd-main` reserves its
  height (`padding-block-start: var(--default-clickable-area)`) so titles don't
  collide with it.
- `src/adminSettings.js` is a render-function Vue app mounted at
  `#reidel-crm-admin-settings`; each field has an info button and its text lives
  in the `infoButton(...)` lines — keep in sync with `docs/SETTINGS.md`.
- CSS: `css/main.css` (app chrome), `css/admin-settings.css` (admin page layout,
  mirrors Nextcloud's `.settings-section` margin).
- `js/` is **generated** by `npm run build` (webpack via `@nextcloud/webpack-vue-config`).
  Never edit it; commit the rebuilt bundle.

## Nextcloud compatibility notes

- Target NC 34–35 (`info.xml` `<nextcloud min-version="34" max-version="35">`).
- App id / directory: `crmhub_nc_app` (underscores — App Store rule). GitHub repo:
  `crmhub-nc-app`.
- Private APIs (`OCA\Mail\*`, `OCA\Deck\*`, `OCA\DAV\*`) are version-coupled — always
  guard with `class_exists`/`method_exists` inside the handler, never at registration.

## Release checklist

1. Bump `<version>` in `appinfo/info.xml`, add a CHANGELOG entry, update the README
   version line.
2. `php -l` all PHP; validate `info.xml` against the App Store schema.
3. `npm run build`; commit the rebuilt `js/` bundle.
4. Commit + push `main`, tag `vX.Y.Z`, build the signed archive from `git archive`,
   create the GitHub Release, upload the asset, submit to the App Store
   (`tools/nextcloud_appstore.py release --app crmhub_nc_app --execute`).

# Changelog

## 0.5.7
- **Activity rows are now clickable.** In the Overview *Recent activity* list and the Activity timeline (Overview, activity page, contact/project detail, Contacts panel) the whole row navigates to the CRM record — the **project** when the event belongs to one, otherwise the **contact**.
- **Type-specific deep links on each row**:
  - email rows → *Email ↗* opens the message in Nextcloud Mail (`/apps/mail/open/<base64url(message-id)>`, Mail's own direct-link format);
  - file rows → *File ↗* opens `/f/<fileid>`;
  - Deck rows → *Card ↗* opens the card on its board.
- Shared helper `src/activityLinks.js` used by both views so behaviour is identical everywhere.
- File-upload activity now records the **file id** (`metadata.file_id`) — needed for the `/f/<fileid>` deep link (new uploads only; existing rows keep the file name).
- Outbound mail rows logged from Mail's send event now get their **RFC message id backfilled** by the Sent-mailbox sync (the send event carries none), so sent mail also links into Mail.
- Screenshot URLs in `info.xml` retargeted to the `v0.5.7` tag. No database migrations.

## 0.5.6
- **Fixed the “Recent client activity” Dashboard widget spinning forever.** Nextcloud 34/35 only renders API widgets that implement `OCP\Dashboard\IAPIWidgetV2` (its front-end checks `item_api_versions.includes(2)` and calls `/api/v2/widget-items`). The widget implemented only the legacy v1 `IAPIWidget`, so the dashboard fell back to the script-widget path — and the app's `src/dashboard.js` is an empty stub, so the panel stayed loading indefinitely.
- `CrmActivityWidget` now implements `IAPIWidgetV2` as well as `IAPIWidget`; `getItemsV2()` returns the same activity items wrapped in `WidgetItems` (with “No recent client activity” as the empty-content message).
- Screenshot URLs in `info.xml` retargeted to the `v0.5.6` tag.

## 0.5.5
- **App Store screenshots added** — CRM Overview (dashboard) and Activity timeline, in dark mode.
- `appinfo/info.xml` now declares the two `<screenshot>` entries (with 480px small-thumbnails) pointing at `screenshots/` in this repo, so the Nextcloud App Store listing shows previews.

## 0.5.4
- **Fixed `preg_match(): Unknown modifier '/'` warnings on every vCard update.** `ContactCacheService::extractOriginationLink()` used `/` as the regex delimiter for two patterns that themselves contain `https?://` — PHP ended the pattern at the first `/` after `https:` and emitted a warning on every contact save (CardUpdatedListener → upsertFromVCard → the regex). Both patterns now use the `#` delimiter.
  - Consequence of the bug: the origination-link detection on that path silently failed, so `origination_link` was only ever filled by the fallback bare-URL regex.
  - Swept every regex string literal in `lib/` (57 checked) with a PHP tokenizer — no other broken delimiters remain.

## 0.5.3
- **Sidebar contact count showed the page size instead of the total.** The badge rendered `contacts.length` (page 1, capped at 50) while the dashboard showed the real count (e.g. 374). The sidebar now shows the `total` returned by `GET /api/contacts`, and keeps it updated when paging.
- **Stable contact paging order.** `ContactMapper::search()` ordered only by `last_name`; equal-surname contacts could shuffle between pages so the sidebar's **Load more** could duplicate or skip rows. Added an `id ASC` tiebreaker.
- **Status filter in the sidebar.** A Status select (All contacts / Active / Prospect / Inactive / Archived) sits under the sidebar search box. Changing it re-queries `GET /api/contacts?status=…` from page 1, and the header count shows the filtered total. Combines with the search box.
- **Readable CRM panel inside the Nextcloud Contacts app on narrow panes.** When Contacts' navigation + contact list + detail panes are all open, the detail pane is only ~250–400 px wide while the viewport stays >960 px — so the panel's viewport breakpoints never fired and the two-column grid + fixed 120/160 px label columns squeezed the data.
  - `.crm-panel` is now a CSS **size container** (`container-type: inline-size`) and the panel uses `@container crm-panel` rules: at ≤620 px the grid collapses to one column and card/header paddings are trimmed; at ≤380 px the header wraps and the logo shrinks.
  - `CrmInfoPanel` and `ContactSummaryCard` stack their label-over-value rows at ≤460 px (labels wrap instead of clipping); the aligned label column is kept on wide panes so the desktop look is unchanged.
  - Native Contacts details and the injected section paddings are trimmed at ≤1024 px viewports.
  - Child card bodies/headers are reached with `:deep()` inside the container rules.

## 0.5.2
- **Nextcloud 35 deprecation fixes.** `INotifier::prepare()` and `IProvider::parse()` must throw the dedicated unknown-event exceptions on NC 30+; throwing `\InvalidArgumentException` logs a deprecation and is removed in a future release.
  - `CrmNotifier::prepare()` now throws `OCP\Notification\UnknownNotificationException` (both the wrong-app guard and the unknown-subject default).
  - `Activity\Provider::parse()` now throws `OCP\Activity\Exceptions\UnknownActivityException` for events that are not CRM events.
  - Both exception classes exist since Nextcloud 30 and extend `\InvalidArgumentException`, so nothing else changes.

## 0.5.1
- **Hotfix: app could not be enabled on Nextcloud 35** — `Class "OCP\Migration\Migration" not found`.
  - `Version0017Date20261225070000` extended a non-existent base class. Every other migration extends `OCP\Migration\SimpleMigrationStep`; V0017 now does too. This was the only migration added in 0.5.0 and it blocked enabling/installing 0.5.0 (the app store enable call failed while running migrations).
  - No schema change in this release — V0017 only deletes the retired `default_project_folder` config key.
  - Verified all 74 `OCP\*` imports in `lib/` resolve to real classes in Nextcloud 35 `lib/public`.

## 0.5.0
- **Contact import.** New **Import contacts** button on the CRM dashboard bulk-imports existing Nextcloud Contacts (CardDAV) into the CRM, running the same upsert path as the CardCreated listener. Idempotent (matched by vCard UID); contacts whose e-mail already belongs to another CRM record are skipped and reported.
- Contacts created before the app was installed never fired a CardDAV create event — this backfills them so their future e-mail traffic is tracked in the timeline (last contacted, activity feed) by the existing Mail listeners.
- The import runs **quiet**: no per-contact activity rows; one summary Nextcloud notification is sent when it finishes.
- New admin setting **Contact Import address book** (`contact_import_addressbook`) — restrict the import to one address-book URI (blank = all of the user's own books; shared books are never imported).
- New API endpoint `POST /api/contacts/import-from-contacts` (logged-in user, own address books only).
- Imported contacts default to status **inactive** (former client / colleague) — selectable in the import dialog (inactive / archived / prospect / active).
- Contact status meanings documented in `docs/DEVELOPING.md`.

## 0.4.2
- **UI: app-navigation toggle no longer overlaps the page title.** `App.vue` `.rd-main` now reserves the toggle's height (`padding-block-start: var(--default-clickable-area)`), matching how Nextcloud core apps clear the floating button.
- **UI: admin settings spacing.** New `css/admin-settings.css` gives `.reidel-admin` the same 7-grid-unit margin Nextcloud's own `.settings-section` uses, so the form clears the settings sidebar and the toggle. Registered in `templates/adminSettings.php`.
- **Docs: removed the Hugo Preview separation section from the README** (it described the 0.3.0 split; no longer relevant).
- **Settings: info buttons.** Every admin setting now has an info button that opens a popover explaining what it does, where it is used and its default.
- **Settings: removed the inert `default_project_folder` field.** It only fed `ProjectService::autoProvisionFolder()`, whose sole caller was an `autoCreateFolder` flag that nothing ever sent (case folders are created by the Windmill intake flow). The auto-provision code path and the setting are gone; `Version0017…` deletes any stored value.
- **Docs: new `docs/SETTINGS.md`** — full settings reference (including the settings not shown on the admin page), background jobs and occ commands.

## 0.4.1
- **Fix: registration-time class_exists() poisoned Deck autoloading (issue #1).**
  - `Application::register()` called `class_exists(\OCA\Deck\Event\*::class)` before Deck had registered its PSR-4 prefix. Composer caches a failed lookup in its `missingClasses` map for the life of the PHP process, so Deck later failed to autoload `CardCreatedEvent` and threw HTTP 500 on card create/update/delete (the card was still written).
  - All `class_exists()` guards around `registerEventListener()` are removed — Deck (4), DAV (3), Mail (2), Contacts (1) and the OCP ones. Registering a listener never loads the event class (the listener service is resolved only when the event fires), so the guards served no purpose; each listener still guards its own body with an instance check.

## 0.4.0
- Removed the retired Groundhogg integration: client, sync service, background job, occ command, sync controller/routes, sync_log audit table and DTOs.
- New migration Version0009 drops the six `gh_*` columns, the `reidel_cc_gh` unique index, the `reidel_sync_log` table, and purges the `gh_base_url` / `gh_api_key` app config keys.
- Removed the Groundhogg admin settings fields and the Groundhogg labels/styles from the contact summary, CRM info panel and activity timeline.
- Removed `TYPE_SYNC` activity constant (it was only emitted by the Groundhogg sync).
- Contact entity / JSON payload no longer carries `ghContactId`, `ghTags`, `ghDateCreated`, `ghLastSynced`.
- CardDAV vCard push/delete no longer special-cases `gh-` UIDs; the delete-confirmation now checks for a linked address book.
- README updated to drop Groundhogg from the feature list and requirements.
- **New migration Version0010** (defect fixes): `reidel_contacts_cache.email` is now nullable, `reidel_tasks.contact_cache_id` widened to BIGINT to match `reidel_contacts_cache.id`, stored project `folder_path` values have the internal `/{userId}/files` prefix stripped (V0006 targeted a non-existent table and never ran), and leftover blank emails are converted to NULL.
- **Fixed contact merge**: reassigns `reidel_tasks` too and removes the losing record's Nextcloud Contacts vCard after the row is deleted, so CardDAV cannot resurrect the merged contact.
- **Fixed contact delete**: cascades to `reidel_tasks` (previously orphaned) and deletes the linked vCard after the row is gone instead of before.
- **Fixed contact duplicate**: the clone no longer copies the source email (violated the UNIQUE(email) index and threw); it starts with a NULL email until the user supplies one.
- Contact email is optional on edit (required on create) so duplicated/emailless contacts can be saved; search suggestions and the edit form handle a missing address.
- **New: Windmill case adoption.** A 15-minute sweep (`CaseAdoptionJob`, `occ crmhub_nc_app:adopt-cases`) reads each `Law_Firm/Case_Files/<case>/.case_meta.json`, matches the CRM contact created by the intake vCard import (by `submission_id`, then email), creates the linked project with the case folder, and attaches the Deck card whose title equals the folder name — searched on the configured client-project boards (default 22,12,13,23). Idempotent on folder node id and `submission_id`; folders whose contact has not arrived yet are retried.
- **New migration Version0011**: `submission_id` on `reidel_contacts_cache` and `reidel_projects`, `folder_name` on `reidel_projects`, plus indexes; purges the retired `onboarding_*` app config keys.
- **vCard parsing** now reads `X-TALLY-SUBMISSION-ID` into `submission_id` (both VObject and regex paths).
- **Removed the generic-matter onboarding workflow**: `OnboardingService`, its `onboarding_*` admin settings and `TYPE_ONBOARDING` activity were removed, along with the implicit `onboarding_auto_folder` fallback in `ProjectService::create()`. Explicit `autoCreateFolder` requests on a project still work.
- **New admin settings**: `case_files_path` (default `Law_Firm/Case_Files`) and `deck_project_board_ids` (default `22,12,13,23`).
- **Case adoption is now systemtag-triggered.** New `TagAssignedListener` reacts to `OCP\SystemTag\TagAssignedEvent` when one of the client-project tags (Business Sale, Compliance Memo, FDD Review, Franchise Exit — configurable via `case_adoption_tags`) is applied to a direct child of `Case_Files` that contains `.case_meta.json`, and schedules a one-shot `AdoptCaseJob` 15 minutes later. The job retries with backoff (+30 min, +60 min) if the intake contact has not arrived yet.
- The periodic sweep (`CaseAdoptionJob`) is now a **daily, disabled-by-default** safety net (`case_adoption_enabled`, default `no`), with an admin toggle; `occ crmhub_nc_app:adopt-cases` still runs it on demand.
- **`.case_meta.json` write-back**: after adoption the CRM merges `crm_contact_id`, `crm_project_id`, `crm_deck_card_id` and `crm_adopted_at` into the meta file (merge, never replace) so the intake file becomes the single map of the whole case.
- **New migration Version0012** (tag-driven columns on `reidel_projects`): `system_tag` (the client-project systemtag that triggered adoption, indexed), `form_id`, `intake_date`, `client_docs_link` — the intake metadata that previously only lived in the adoption activity payload.
- Adoption now resolves the folder's trigger systemtag (`ISystemTagObjectMapper::getTagIdsForObjects` + `ISystemTagManager::getTagsByIds`) and uses its name as the authoritative `projectType` (meta `project` value is the fallback).
- **Re-tagging an adopted case** updates the project's `system_tag`/`project_type` in place and logs a `tag_changed` activity (previously `TYPE_TAG_CHANGED` was defined but never emitted).
- Project detail view now shows submission id, case number, intake date and the client docs share link.
- **Merge and Duplicate now have UI (`ContactDetail`).**
  - **Duplicate** button in the contact header calls `POST /api/records/{id}/duplicate` and navigates to the clone (the clone starts without an email, as the column is unique).
  - **Merge** button opens a dialog with a searchable `NcSelect` of the other contacts; confirming calls `POST /api/records/merge`, moves projects/notes/activity/calendar links to the kept contact, deletes this record and its vCard, then navigates to the kept contact.
  - Both buttons follow the existing header-action style; success/error toasts via `@nextcloud/dialogs`; `EVT_CONTACTS_CHANGED` / `EVT_ACTIVITY_CHANGED` are emitted so the sidebar and activity feed refresh.
- **CRM fields now surface in the Nextcloud Contacts app (G9).**
  - The CRM writes a managed block into the vCard `NOTE` (`[Reidel CRM Hub]` … `[/Reidel CRM Hub]`) carrying Status, Pipeline stage, Lead source, Intake form, Submission id, Origination link and the contact's projects (name — type — status). `NOTE` is a displayed + searchable property in Contacts, so the data is visible on the contact card and in contact search.
  - `updateCardDav()` now **merges** into the existing vCard instead of overwriting it: names, email and phone update their primary value in place (extras added by Contacts/Windmill are preserved), and only the CRM-owned NOTE block is replaced — the intake note text, `CATEGORIES` and `X-TALLY-SUBMISSION-ID` written by the intake workflow survive.
  - `parseVCard()` strips the managed block, so a CRM vCard round-trip never feeds the block back as an intake note (or as a lead source/origination value).
  - New `ContactCacheService::refreshVCard()`; `ProjectService::create()` / `update()` call it so the Contacts app reflects new projects, renames and status changes immediately.
  - New `buildVCard()` output is now folded at 75 octets (UTF-8 safe) per RFC 6350 — the long NOTE line no longer exceeds the vCard line limit.
- **Calendar & Tasks are now read-only observers (Nextcloud Calendar + Tasks).**
  - Removed the outbound side: `CalendarService` (created/updated a VEVENT for project due dates), `CalendarSyncJob`, `reidel_projects.cal_event_uid`, the `cal_error_*` config keys, and the `CalendarService` wiring in `ProjectService`/`Application`.
  - Removed the CRM-built task feature: `reidel_tasks` table, `Task`/`TaskMapper`, the `GET/POST /api/contacts/{id}/tasks` + `PUT /api/tasks/{id}` endpoints, `TasksPanel.vue`, the QuickActionsBar Task modal, and the task cascade in contact delete/merge. (Migration drops `reidel_tasks`.)
  - New `reidel_calendar_links` table (V0016) + `CalendarLink`/`CalendarLinkMapper`: one row per matched Nextcloud Calendar event (VEVENT) or Nextcloud Tasks task (VTODO), with start/end, LOCATION, STATUS/COMPLETED, attendees.
  - New `CalendarObjectListener` on the public `OCP\Calendar\Events\CalendarObject{Created,Updated,Deleted}Event` (NC 32+). Nextcloud Tasks are CalDAV VTODOs, so one listener covers both. It feeds `CalendarIngestionService` — nothing writes to Calendar.
  - Matching: VEVENT → ATTENDEE/ORGANIZER email against CRM contacts (owner-isolated), plus case-number (folder name) in SUMMARY/DESCRIPTION; VTODO → case number in SUMMARY/DESCRIPTION. If a contact has exactly one active project, the event/task is linked to it too.
  - `occ crmhub_nc_app:ingest-calendar` backfills existing calendars/tasks; new `calendar_include_ids` admin setting restricts which CalDAV calendars are watched (blank = all).
  - New read-only `CalendarTasksPanel.vue` on the project and contact panels, fed by `GET /api/projects/{id}/calendar` and `GET /api/contacts/{id}/calendar`. New `task` activity type + label.
- **Mail tracking rebuilt (Nextcloud Mail 3.x–6.x API).** The CRM never sends mail; it only logs mail against contacts.
  - **Removed `MailPollingJob`** (and its `info.xml` job entry). It called `MailManager::getAccounts()` / `getMessages()`, which do not exist in the Mail app — the `method_exists` guard made it a silent no-op.
  - **`MailMessageSentListener` fixed** to the real `OCA\Mail\Events\MessageSentEvent` shape: `getAccount()` + `getLocalMessage()` (there is no `getMessage()`), recipients via `LocalMessage::getRecipients()`.
  - **New `MailMessagesSynchronizedListener`** on `OCA\Mail\Events\NewMessagesSynchronized`: INBOX → `email_received` (matches the sender), Sent → `email_sent` (matches recipients); other mailboxes ignored.
  - **Dedupe via new `reidel_activity_log.dedupe_key` (V0015)**: inbound mail is keyed by the RFC 5322 Message-ID so one message can never log twice; the Sent-mailbox copy of a message already logged on send is skipped via a 48-hour summary check. `ActivityService::log()` returns the existing row when the key is already present.
  - Each matched mail bumps `contact.last_activity_at` (existing behaviour) and is owner-isolated.
- **New migration Version0014** — contact fields recovered from the intake flow: `form_id` (Tally form), `origination_link` (referral URL), `last_activity_at` (indexed, backfilled from the activity log), `tags_json` (vCard CATEGORIES).
- **vCard parsing now reads `NOTE` and `CATEGORIES`** (both VObject and regex paths). The NOTE's referral marker seeds `lead_source`, a URL in the note seeds `origination_link`, and the full NOTE is stored once as a CRM note (deduplicated). CATEGORIES populate `tags_json`.
- `ActivityService::log()` now bumps `contact.last_activity_at` via `ContactMapper::touchLastActivity()`; the contact summary and detail view read the stored value (falling back to the activity rows for pre-V0014 contacts).
- `Contact::update()` accepts `formId` and `originationLink`; `CaseAdoptionService` backfills `form_id` on the contact from `.case_meta.json`. The CRM info panel and summary card show the intake form, origination link and tags.
- **Removed the retired Phase 4/5 automation surface** (all of it was dormant): `AutomationEngine`, `WebhookService`, `WebhookApiController`, the `Webhook` entity + mapper, 4 `/api/webhooks*` routes, the webhooks block in `api.js`, and the "Webhook Endpoints" section of the Reports view. New migration **Version0013** drops the `reidel_webhooks`, `reidel_automation_rules` and `reidel_audit_log` tables (none ever had a writer) and the never-written `reidel_activity_log.thread_id` column (also removed from the `ActivityEntry` entity and the activities CSV export). Deleted the unused `lib/Middleware/UnauthorizedException.php` (the middleware defines its own).
- **Email archive subfolder default changed from `Emails` to `Correspondence`** — matches the standard case subfolder Windmill creates (and where the intake flow files correspondence). Updated in `IntegrationsController` (the actual archive write), `ConfigController`, `Settings/Admin`, and the admin UI. V0012 `postSchemaChange()` migrates any instance that still has the old `Emails` value stored.

## 0.3.0
- Removed the bundled Hugo Preview module, its routes, listeners, frontend, and compiled assets.
- Fixed the app navigation to open Reidel CRM Hub instead of Hugo Preview.
- Removed Hugo-only validation from the shared CRM project folder picker.
- Retained the standalone CRM integrations and existing CRM data model.
- Hugo Preview is now developed separately as `hugopreview_nc_app`.

## 0.2.2
- Support limited to Nextcloud 34 and 35 (the two most recent stable major versions).
- Declared compatibility narrowed accordingly.

## 0.2.1
- Initial public release.

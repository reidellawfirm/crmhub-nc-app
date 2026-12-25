# CRM Hub — Roadmap / Future Review Items

Items deliberately deferred, kept here so they are not lost.

## 1. Historic e-mail backfill (deferred 2026-12-25)

**What:** scan Nextcloud Mail's already-synced messages for addresses matching CRM contacts and log past `email_received` / `email_sent` activity, so timelines show correspondence from *before* the app (and before the contact import) tracked mail.

**Why deferred:** the live listeners (`NewMessagesSynchronized`, `MessageSentEvent`) only see mail synced after they were installed, so currently only future mail is tracked. Historic timestamps would need to be written with an explicit `occurredAt`.

**Notes for whoever picks this up:**
- NC Mail keeps synced messages in its own tables (`oc_mail_messages`, plus recipients via `oc_mail_recipients`) — the `MessageMapper` (`findByMailboxAndIds`, `findIdsGloballyByQuery`, …) is the supported read path; it is `OCA\Mail\*` internals and therefore version-coupled (NC 34–35 only, guard with `class_exists`).
- Only messages that Mail has already fetched locally can be backfilled; older mail the IMAP sync never downloaded is not available without touching IMAP directly.
- Deduplicate with a stable key per message+direction (e.g. `mail-backfill:<RFC Message-ID>:<received|sent>`) using `ActivityService::log(..., dedupeKey: ...)` — the live listeners use `mail-rfc:<Message-ID>` for inbound, so choose a key scheme that cannot collide (or reuse it for inbound).
- Cap per contact (e.g. newest N) so a long relationship doesn't flood the timeline.
- Do **not** archive `.eml` files during backfill — that stays Windmill's `email/archive` job.

## 2. Contact import follow-ups

- Import is manual (dashboard button). A scheduled sweep is unnecessary unless addresses keep arriving outside CardDAV create events.
- Multiple e-mails per vCard: `parseVCard()` reads only the first `EMAIL`; contacts reachable via alias addresses won't match incoming mail until secondary emails are stored.
- No in-app undo for an import run (it is idempotent and skips duplicates, so a re-run is safe; deleting is per-contact).

/**
 * Admin settings page for Reidel CRM Hub.
 *
 * Every field is rendered with a small info button next to its label that
 * opens a popover explaining what the setting does, where it is read in the
 * code and what its default is. Keep those descriptions in sync with the
 * `getValueString()` / `setValueString()` call sites — see
 * docs/SETTINGS.md for the full reference.
 */
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { loadState } from '@nextcloud/initial-state'
import { translate as t } from '@nextcloud/l10n'
import { createApp, h, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import InformationOutlineIcon from 'vue-material-design-icons/InformationOutline.vue'

const cfg = loadState('crmhub_nc_app', 'crmhub_nc_app-config', {})

/**
 * Render an info button + popover for one setting.
 *
 * @param {string} label   aria-label / tooltip of the button
 * @param {string[]} lines explanatory paragraphs shown in the popover
 */
const infoButton = (label, lines) => h(NcPopover, {
	placement: 'top',
	container: 'body',
}, {
	trigger: ({ attrs }) => h(NcButton, {
		...attrs,
		variant: 'tertiary-no-background',
		size: 'small',
		ariaLabel: label,
		title: label,
	}, {
		icon: () => h(InformationOutlineIcon, { size: 16 }),
	}),
	default: () => h('div', { class: 'reidel-admin__info' },
		lines.map((line) => h('p', line))),
})

const App = {
	setup() {
		// ── Integrations ────────────────────────────────────────────────
		const windmillToken = ref('')
		const archiveSubfolder = ref(cfg.email_archive_subfolder || 'Correspondence')

		// ── Case adoption (Windmill intake) ─────────────────────────────
		const caseFilesPath = ref(cfg.case_files_path || 'Law_Firm/Case_Files')
		const deckProjectBoards = ref(cfg.deck_project_board_ids || '22,12,13,23')
		const caseAdoptionEnabled = ref(cfg.case_adoption_enabled === 'yes')
		const caseAdoptionTags = ref(cfg.case_adoption_tags || 'Business Sale,Compliance Memo,FDD Review,Franchise Exit')
		const calendarIncludeIds = ref(cfg.calendar_include_ids || '')

		// ── Contact import ──────────────────────────────────────────────
		const contactImportBook = ref(cfg.contact_import_addressbook || '')

		const status = ref('')

		async function save() {
			const payload = {
				email_archive_subfolder: archiveSubfolder.value,
				case_files_path: caseFilesPath.value,
				deck_project_board_ids: deckProjectBoards.value,
				case_adoption_enabled: caseAdoptionEnabled.value ? 'yes' : 'no',
				case_adoption_tags: caseAdoptionTags.value,
				calendar_include_ids: calendarIncludeIds.value,
				contact_import_addressbook: contactImportBook.value,
			}
			if (windmillToken.value) payload.windmill_token = windmillToken.value
			await axios.put(generateUrl('/apps/crmhub_nc_app/config'), payload)
			status.value = t('crmhub_nc_app', 'Saved')
			windmillToken.value = ''
		}

		const field = (val, setter, label, helpLabel, helpLines, opts = {}) =>
			h('div', { class: 'reidel-admin__field' }, [
				h(NcTextField, {
					value: val.value,
					'onUpdate:value': v => setter(v),
					label: t('crmhub_nc_app', label),
					...opts,
				}),
				infoButton(t('crmhub_nc_app', helpLabel), helpLines.map((l) => t('crmhub_nc_app', l))),
			])

		return () => h('div', { class: 'reidel-admin' }, [
			h('h2', t('crmhub_nc_app', 'Reidel CRM Hub')),

			// ── Integrations ────────────────────────────────────────────
			h('h3', t('crmhub_nc_app', 'Integrations')),
			field(windmillToken, v => (windmillToken.value = v),
				cfg.windmill_token_set ? 'Replace Windmill token' : 'Windmill token',
				'About the Windmill token',
				[
					'Bearer token that Windmill must send in the Authorization header on /api/integrations/* (email match, email archive, funnel events).',
					'Stored encrypted; the current value is never shown — enter a new value to replace it.',
					'Only needed if Windmill calls the integrations endpoints. In-app mail tracking (Mail events) does not use this token.',
				],
				{ type: 'password' }),
			field(archiveSubfolder, v => (archiveSubfolder.value = v),
				'Email archive subfolder name',
				'About the email archive subfolder',
				[
					'Subfolder (under the linked project folder) where POST /api/integrations/email/archive writes .eml files, grouped by YYYY-MM.',
					'Default: Correspondence — the same folder Windmill\'s intake flow uses for correspondence.',
					'Does not affect the in-app mail activity tracking (that logs activity only and saves no files).',
				]),

			// ── Case Adoption ───────────────────────────────────────────
			h('h3', t('crmhub_nc_app', 'Case Adoption')),
			field(caseFilesPath, v => (caseFilesPath.value = v),
				'Case_Files path (relative to each user files root)',
				'About the Case_Files path',
				[
					'Root folder (relative to each user\'s files root) that the tag listener and the adoption sweep scan for case folders.',
					'Each case folder must be a direct child of this path and contain a .case_meta.json file.',
					'Default: Law_Firm/Case_Files',
				]),
			field(deckProjectBoards, v => (deckProjectBoards.value = v),
				'Deck board IDs for client projects (comma-separated)',
				'About the Deck board IDs',
				[
					'Deck boards searched for the card whose title equals the case folder name — that card is linked to the adopted CRM project.',
					'Comma-separated board IDs. Leave a board out and its cards are never matched.',
					'Default: 22,12,13,23 (Business Sales, FDD Reviews, Franchise Exits, Trade compliance Memo)',
				]),
			field(caseAdoptionTags, v => (caseAdoptionTags.value = v),
				'Systemtag names that trigger case adoption (comma-separated)',
				'About the trigger systemtags',
				[
					'Systemtag names applied to a Case_Files folder that schedule case adoption (15 min delay, with retries).',
					'Matched by name, not by ID. If a tag is renamed in Nextcloud, update this list or the trigger silently stops matching.',
					'Default: Business Sale, Compliance Memo, FDD Review, Franchise Exit',
				]),
			field(calendarIncludeIds, v => (calendarIncludeIds.value = v),
				'CalDAV calendar IDs to watch (comma-separated; blank = all)',
				'About the calendar filter',
				[
					'Limits which calendars the read-only Calendar & Tasks ingestion follows (Nextcloud Calendar events and Tasks).',
					'Blank means every calendar of the user who owns it (including shared ones).',
					'Useful to skip personal calendars when matching by attendee email or case number.',
				]),

			// ── Contact Import ──────────────────────────────────────────
			h('h3', t('crmhub_nc_app', 'Contact Import')),
			field(contactImportBook, v => (contactImportBook.value = v),
				'Address book URI for contact import (blank = all own address books)',
				'About the contact import address book',
				[
					'Which Nextcloud Contacts address book the "Import contacts" action reads. Usually the URI is "contacts" (the default personal address book).',
					'Leave blank to import from every address book the user owns. Shared address books are never imported.',
					'The import is idempotent — running it again only updates existing CRM records.',
				]),
			h('div', { class: 'reidel-admin__field' }, [
				h(NcCheckboxRadioSwitch, {
					checked: caseAdoptionEnabled.value,
					'onUpdate:checked': v => (caseAdoptionEnabled.value = v),
				}, () => t('crmhub_nc_app', 'Enable daily case-adoption sweep (safety net; tag trigger is primary)')),
				infoButton(t('crmhub_nc_app', 'About the daily sweep'), [
					t('crmhub_nc_app', 'Runs once a day and adopts every Case_Files folder that has a .case_meta.json but no CRM project yet.'),
					t('crmhub_nc_app', 'Safety net only: the systemtag trigger is the primary path. Turning this off does not disable the tag listener.'),
					t('crmhub_nc_app', 'Default: off. The same run can be started manually with: occ crmhub_nc_app:adopt-cases'),
				]),
			]),

			// ── Save ──────────────────────────────────────────────────────
			h(NcButton, { type: 'primary', onClick: save }, () => t('crmhub_nc_app', 'Save')),
			status.value && h('p', { class: 'status' }, status.value),
		])
	},
}

createApp(App).mount('#reidel-crm-admin-settings')

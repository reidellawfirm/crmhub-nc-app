import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { loadState } from '@nextcloud/initial-state'
import { translate as t } from '@nextcloud/l10n'
import { createApp, h, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'

const cfg = loadState('crmhub_nc_app', 'crmhub_nc_app-config', {})

const App = {
	setup() {
		// Integrations
		const windmillToken = ref('')
		const archiveSubfolder = ref(cfg.email_archive_subfolder || 'Correspondence')

		// Files / project folder
		const defaultProjectFolder = ref(cfg.default_project_folder || 'CRM Projects')

		// Case adoption (Windmill intake)
		const caseFilesPath = ref(cfg.case_files_path || 'Law_Firm/Case_Files')
		const deckProjectBoards = ref(cfg.deck_project_board_ids || '22,12,13,23')
		const caseAdoptionEnabled = ref(cfg.case_adoption_enabled === 'yes')
		const caseAdoptionTags = ref(cfg.case_adoption_tags || 'Business Sale,Compliance Memo,FDD Review,Franchise Exit')
		const calendarIncludeIds = ref(cfg.calendar_include_ids || '')

		const status = ref('')

		async function save() {
			const payload = {
				email_archive_subfolder: archiveSubfolder.value,
				default_project_folder: defaultProjectFolder.value,
				case_files_path: caseFilesPath.value,
				deck_project_board_ids: deckProjectBoards.value,
				case_adoption_enabled: caseAdoptionEnabled.value ? 'yes' : 'no',
				case_adoption_tags: caseAdoptionTags.value,
				calendar_include_ids: calendarIncludeIds.value,
			}
			if (windmillToken.value) payload.windmill_token = windmillToken.value
			await axios.put(generateUrl('/apps/crmhub_nc_app/config'), payload)
			status.value = t('crmhub_nc_app', 'Saved')
			windmillToken.value = ''
		}

		const field = (val, setter, label, opts = {}) =>
			h(NcTextField, {
				value: val.value,
				'onUpdate:value': v => setter(v),
				label: t('crmhub_nc_app', label),
				...opts,
			})

		return () => h('div', { class: 'reidel-admin' }, [
			// ── Integrations ──────────────────────────────────────────────
			h('h2', t('crmhub_nc_app', 'Reidel CRM Hub')),
			h('h3', t('crmhub_nc_app', 'Integrations')),
			field(windmillToken, v => (windmillToken.value = v),
				cfg.windmill_token_set ? 'Replace Windmill token' : 'Windmill token', { type: 'password' }),
			field(archiveSubfolder, v => (archiveSubfolder.value = v), 'Email archive subfolder name'),

			// ── Files / Project Folders ───────────────────────────────────
			h('h3', t('crmhub_nc_app', 'Project Folders')),
			field(defaultProjectFolder, v => (defaultProjectFolder.value = v),
				'Default parent folder for auto-provisioned project folders'),

			// ── Case Adoption ─────────────────────────────────────────────
			h('h3', t('crmhub_nc_app', 'Case Adoption')),
			field(caseFilesPath, v => (caseFilesPath.value = v),
				'Case_Files path (relative to each user files root)'),
			field(deckProjectBoards, v => (deckProjectBoards.value = v),
				'Deck board IDs for client projects (comma-separated)'),
			field(caseAdoptionTags, v => (caseAdoptionTags.value = v),
				'Systemtag names that trigger case adoption (comma-separated)'),
			field(calendarIncludeIds, v => (calendarIncludeIds.value = v),
				'CalDAV calendar IDs to watch (comma-separated; blank = all)'),
			h(NcCheckboxRadioSwitch, {
				checked: caseAdoptionEnabled.value,
				'onUpdate:checked': v => (caseAdoptionEnabled.value = v),
			}, () => t('crmhub_nc_app', 'Enable daily case-adoption sweep (safety net; tag trigger is primary)')),

			// ── Save ──────────────────────────────────────────────────────
			h(NcButton, { type: 'primary', onClick: save }, () => t('crmhub_nc_app', 'Save')),
			status.value && h('p', { class: 'status' }, status.value),
		])
	},
}

createApp(App).mount('#reidel-crm-admin-settings')

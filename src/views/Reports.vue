<template>
	<div class="rd-reports">
		<header class="rd-reports__header">
			<div class="rd-reports__header-left">
				<h1 class="rd-reports__title">{{ t('crmhub_nc_app', 'Reports & Exports') }}</h1>
				<span class="rd-reports__sub">{{ t('crmhub_nc_app', 'Download your CRM data as CSV files') }}</span>
			</div>
			<button class="rd-back-btn" @click="$router.push({ name: 'home' })">
				← {{ t('crmhub_nc_app', 'Dashboard') }}
			</button>
		</header>

		<!-- Export cards -->
		<section class="rd-reports__section">
			<h2 class="rd-reports__section-title">{{ t('crmhub_nc_app', 'Data Exports') }}</h2>
			<div class="rd-export-grid">
				<div class="rd-export-card">
					<div class="rd-export-card__icon rd-export-card__icon--blue">
						<AccountGroupOutlineIcon :size="28" />
					</div>
					<div class="rd-export-card__body">
						<h3 class="rd-export-card__title">{{ t('crmhub_nc_app', 'Contacts') }}</h3>
						<p class="rd-export-card__desc">
							{{ t('crmhub_nc_app', 'Export all contacts with email, phone, organization, and status.') }}
						</p>
					</div>
					<button class="rd-export-btn rd-export-btn--blue" @click="downloadContacts">
						<DownloadOutlineIcon :size="16" />
						{{ t('crmhub_nc_app', 'Download CSV') }}
					</button>
				</div>

				<div class="rd-export-card">
					<div class="rd-export-card__icon rd-export-card__icon--green">
						<FolderMultipleOutlineIcon :size="28" />
					</div>
					<div class="rd-export-card__body">
						<h3 class="rd-export-card__title">{{ t('crmhub_nc_app', 'Projects') }}</h3>
						<p class="rd-export-card__desc">
							{{ t('crmhub_nc_app', 'Export all projects with status, assigned user, due dates, and pipeline stage.') }}
						</p>
					</div>
					<button class="rd-export-btn rd-export-btn--green" @click="downloadProjects">
						<DownloadOutlineIcon :size="16" />
						{{ t('crmhub_nc_app', 'Download CSV') }}
					</button>
				</div>

				<div class="rd-export-card">
					<div class="rd-export-card__icon rd-export-card__icon--purple">
						<ClockOutlineIcon :size="28" />
					</div>
					<div class="rd-export-card__body">
						<h3 class="rd-export-card__title">{{ t('crmhub_nc_app', 'Activities') }}</h3>
						<p class="rd-export-card__desc">
							{{ t('crmhub_nc_app', 'Export the full activity log with type, summary, and timestamps.') }}
						</p>
					</div>
					<button class="rd-export-btn rd-export-btn--purple" @click="downloadActivities">
						<DownloadOutlineIcon :size="16" />
						{{ t('crmhub_nc_app', 'Download CSV') }}
					</button>
				</div>
			</div>
		</section>

	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import AccountGroupOutlineIcon from 'vue-material-design-icons/AccountGroupOutline.vue'
import ClockOutlineIcon from 'vue-material-design-icons/ClockOutline.vue'
import DownloadOutlineIcon from 'vue-material-design-icons/DownloadOutline.vue'
import FolderMultipleOutlineIcon from 'vue-material-design-icons/FolderMultipleOutline.vue'
import api from '../api.js'

export default {
	name: 'Reports',
	components: {
		AccountGroupOutlineIcon,
		ClockOutlineIcon,
		DownloadOutlineIcon,
		FolderMultipleOutlineIcon,
	},
	methods: {
		t,
		downloadContacts() {
			window.location.href = api.export.contactsUrl()
		},
		downloadProjects() {
			window.location.href = api.export.projectsUrl()
		},
		downloadActivities() {
			window.location.href = api.export.activitiesUrl()
		},
	},
}
</script>

<style lang="scss" scoped>
@use '../components/_tokens.scss' as *;

.rd-reports {
	display: flex;
	flex-direction: column;
	gap: $rd-space-6;
	padding: $rd-space-5 $rd-space-6;
	max-width: 960px;
	margin: 0 auto;
	background: $rd-bg-page;
	min-height: 100%;
}

.rd-reports__header {
	display: flex;
	align-items: flex-start;
	gap: $rd-space-4;
	justify-content: space-between;
}

.rd-reports__header-left {
	display: flex;
	flex-direction: column;
	gap: $rd-space-1;
}

.rd-reports__title {
	margin: 0;
	font-size: $rd-font-xl;
	font-weight: 700;
	color: $rd-text;
}

.rd-reports__sub {
	font-size: $rd-font-sm;
	color: $rd-text-muted;
}

.rd-back-btn {
	all: unset;
	cursor: pointer;
	font-size: $rd-font-sm;
	color: $rd-primary;
	padding: $rd-space-2 $rd-space-3;
	border-radius: $rd-radius-sm;
	transition: background 100ms ease;
	&:hover { background: $rd-primary-soft; }
}

.rd-reports__section {
	display: flex;
	flex-direction: column;
	gap: $rd-space-4;
}

.rd-reports__section-title {
	margin: 0;
	font-size: $rd-font-lg;
	font-weight: 600;
	color: $rd-text;
}

.rd-reports__section-desc {
	margin: 0;
	font-size: $rd-font-sm;
	color: $rd-text-muted;
	max-width: 600px;
}

.rd-export-grid {
	display: flex;
	flex-direction: column;
	gap: $rd-space-3;
}

.rd-export-card {
	display: flex;
	align-items: center;
	gap: $rd-space-4;
	padding: $rd-space-4 $rd-space-5;
	background: $rd-bg-card;
	border: 1px solid $rd-border;
	border-radius: $rd-radius-lg;
	box-shadow: $rd-shadow-sm;

	@media (max-width: 600px) {
		flex-direction: column;
		align-items: flex-start;
	}
}

.rd-export-card__icon {
	flex-shrink: 0;
	width: 52px;
	height: 52px;
	border-radius: $rd-radius-md;
	display: flex;
	align-items: center;
	justify-content: center;

	:deep(.material-design-icon) { display: inline-flex; }

	&--blue   { background: #dbeafe; color: #2563eb; :deep(.material-design-icon) { color: #2563eb; } }
	&--green  { background: #d1fae5; color: #059669; :deep(.material-design-icon) { color: #059669; } }
	&--purple { background: #ede9fe; color: #7c3aed; :deep(.material-design-icon) { color: #7c3aed; } }
}

.rd-export-card__body {
	flex: 1;
	min-width: 0;
}

.rd-export-card__title {
	margin: 0 0 4px;
	font-size: $rd-font-md;
	font-weight: 600;
	color: $rd-text;
}

.rd-export-card__desc {
	margin: 0;
	font-size: $rd-font-sm;
	color: $rd-text-muted;
}

.rd-export-btn {
	all: unset;
	display: inline-flex;
	align-items: center;
	gap: $rd-space-2;
	padding: $rd-space-2 $rd-space-4;
	border-radius: $rd-radius-md;
	font-size: $rd-font-sm;
	font-weight: 600;
	cursor: pointer;
	white-space: nowrap;
	flex-shrink: 0;
	transition: opacity 120ms ease;

	:deep(.material-design-icon) { display: inline-flex; }

	&:disabled { opacity: 0.5; pointer-events: none; }

	&--blue   { background: #2563eb; color: #fff; }
	&--green  { background: #059669; color: #fff; }
	&--purple { background: #7c3aed; color: #fff; }

	&:hover { opacity: 0.88; }
}
</style>

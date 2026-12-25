<template>
	<SectionCard :title="t('crmhub_nc_app', 'Calendar & Tasks')">
		<div v-if="loading" class="rd-cal__loading">{{ t('crmhub_nc_app', 'Loading…') }}</div>

		<div v-else-if="!links.length" class="rd-cal__empty">
			<span>{{ t('crmhub_nc_app', 'No calendar events or tasks linked yet.') }}</span>
			<p class="rd-cal__hint">
				{{ t('crmhub_nc_app', 'Meetings with this contact\'s email, or tasks mentioning the case number, link automatically from Nextcloud Calendar and Tasks.') }}
			</p>
		</div>

		<ul v-else class="rd-cal__list">
			<li
				v-for="item in links"
				:key="item.id"
				class="rd-cal__item"
				:class="{ 'rd-cal__item--task': item.isTask, 'rd-cal__item--past': isPast(item) }">
				<div class="rd-cal__icon">
					<CheckboxMarkedOutlineIcon v-if="item.isTask" :size="16" />
					<CalendarCheckOutlineIcon v-else :size="16" />
				</div>
				<div class="rd-cal__body">
					<div class="rd-cal__title">
						{{ item.summary || (item.isTask ? t('crmhub_nc_app', '(no title)') : t('crmhub_nc_app', '(no title)')) }}
						<span class="rd-cal__chip">{{ item.isTask ? t('crmhub_nc_app', 'Task') : t('crmhub_nc_app', 'Event') }}</span>
					</div>
					<div class="rd-cal__meta">
						<span v-if="item.startsAt" class="rd-cal__when">{{ formatWhen(item) }}</span>
						<span v-if="item.location" class="rd-cal__loc">{{ item.location }}</span>
						<span v-if="item.isTask && item.status" class="rd-cal__status">{{ item.status }}</span>
						<span v-if="item.attendees && item.attendees.length" class="rd-cal__att">
							{{ t('crmhub_nc_app', '{n} attendee(s)', { n: item.attendees.length }) }}
						</span>
					</div>
				</div>
			</li>
		</ul>
	</SectionCard>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import SectionCard from './SectionCard.vue'
import CalendarCheckOutlineIcon from 'vue-material-design-icons/CalendarCheckOutline.vue'
import CheckboxMarkedOutlineIcon from 'vue-material-design-icons/CheckboxMarked.vue'

export default {
	name: 'CalendarTasksPanel',
	components: { SectionCard, CalendarCheckOutlineIcon, CheckboxMarkedOutlineIcon },
	props: {
		links: { type: Array, default: () => [] },
		loading: { type: Boolean, default: false },
	},
	methods: {
		t,
		formatWhen(item) {
			const ts = Number(item.startsAt || 0)
			if (!ts) return ''
			const d = new Date(ts * 1000)
			const opts = item.allDay
				? { year: 'numeric', month: 'short', day: 'numeric' }
				: { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }
			return d.toLocaleString(undefined, opts)
		},
		isPast(item) {
			const ts = Number(item.startsAt || 0)
			return ts > 0 && ts * 1000 < Date.now()
		},
	},
}
</script>

<style lang="scss" scoped>
@use './_tokens.scss' as *;

.rd-cal {
	&__loading,
	&__empty {
		font-size: $rd-font-sm;
		color: $rd-text-muted;
	}

	&__hint {
		margin: 4px 0 0;
		font-size: $rd-font-xs;
		color: $rd-text-muted;
	}

	&__list {
		list-style: none;
		margin: 0;
		padding: 0;
		display: flex;
		flex-direction: column;
		gap: $rd-space-2;
	}

	&__item {
		display: flex;
		gap: $rd-space-3;
		align-items: flex-start;
		padding: $rd-space-2 0;
		border-bottom: 1px solid $rd-border-soft;

		&:last-child { border-bottom: none; }
		&--past { opacity: 0.75; }
	}

	&__icon {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		width: 28px;
		height: 28px;
		border-radius: 50%;
		background: rgba(59, 130, 246, 0.12);
		color: #2563eb;
		flex-shrink: 0;

		.rd-cal__item--task & {
			background: rgba(16, 185, 129, 0.12);
			color: #059669;
		}
	}

	&__body { flex: 1; min-width: 0; }

	&__title {
		font-size: $rd-font-md;
		color: $rd-text;
		display: flex;
		align-items: center;
		gap: $rd-space-2;
		flex-wrap: wrap;
	}

	&__chip {
		font-size: $rd-font-xs;
		padding: 1px 8px;
		border-radius: 999px;
		background: $rd-bg-page;
		border: 1px solid $rd-border;
		color: $rd-text-muted;
		text-transform: uppercase;
		letter-spacing: 0.3px;
	}

	&__meta {
		display: flex;
		flex-wrap: wrap;
		gap: $rd-space-3;
		margin-top: 2px;
		font-size: $rd-font-xs;
		color: $rd-text-muted;
	}

	&__when { font-weight: 600; }
	&__loc, &__att, &__status { }
}
</style>

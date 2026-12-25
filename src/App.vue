<template>
	<NcContent app-name="crmhub_nc_app">
		<NcAppNavigation>
			<Sidebar />
		</NcAppNavigation>
		<NcAppContent>
			<main class="rd-main">
				<router-view />
			</main>
		</NcAppContent>
	</NcContent>
</template>

<script>
import NcContent from '@nextcloud/vue/components/NcContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import Sidebar from './components/Sidebar.vue'

export default {
	name: 'App',
	components: { NcContent, NcAppNavigation, NcAppContent, Sidebar }
}
</script>

<style lang="scss">
@use './components/_tokens.scss' as *;

.rd-main {
	background: $rd-bg-page;
	min-height: 100%;
	width: 100%;
	/* Nextcloud renders the app-navigation toggle floating at the top
	   inline-start of the app content (--app-navigation-padding inset,
	   --default-clickable-area square). Reserve that height so the toggle
	   does not sit on top of the page title. */
	padding-block-start: var(--default-clickable-area, 44px);
}
</style>

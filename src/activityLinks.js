/**
 * Deep-link helpers for activity rows.
 *
 * Shared by the Overview recent-activity list (Home.vue) and the Activity
 * timeline (ActivityTimeline.vue) so a row behaves the same everywhere.
 *
 * Destination priority for the whole-row click:
 *   1. project   (#/projects/<id>)      — most specific CRM target
 *   2. contact   (#/contacts/<id>)      — fallback
 *
 * Type-specific "open elsewhere" targets come from the row's metadata:
 *   - email  : /apps/mail/open/<base64url(rfc_message_id)>  (Mail's own
 *              "Copy direct link" format)
 *   - file   : /f/<file_id>             (Nextcloud permanent permalink)
 *   - deck   : /apps/deck/#/board/<boardId>/card/<cardId>
 */
import { generateUrl } from '@nextcloud/router'

/** RFC 4648 §5 base64url without padding (matches Mail's js-base64 encodeURL). */
export function base64Url(input) {
	const bytes = new TextEncoder().encode(input)
	let binary = ''
	for (const b of bytes) binary += String.fromCharCode(b)
	return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

/** Primary CRM destination for a row: project when present, else contact. */
export function primaryTarget(entry) {
	if (entry?.projectId) {
		return { name: 'project', params: { id: entry.projectId } }
	}
	if (entry?.contactCacheId) {
		return { name: 'contact', params: { id: entry.contactCacheId } }
	}
	return null
}

/**
 * Type-specific external targets for a row (absolute URLs).
 *
 * @param {object} entry activity row from the API
 * @returns {Array<{key:string,label:string,href:string}>}
 */
export function externalTargets(entry) {
	const out = []
	const m = entry?.metadata || {}
	const type = entry?.activityType || ''

	const rfcId = typeof m.rfc_message_id === 'string' ? m.rfc_message_id.trim() : ''
	if (rfcId && (type === 'email_received' || type === 'email_sent')) {
		out.push({
			key: 'mail',
			label: 'Open the email in Nextcloud Mail',
			short: 'Email ↗',
			href: generateUrl('/apps/mail/open/' + base64Url(rfcId)),
		})
	}

	const fileId = Number(m.file_id || m.node_id || 0)
	if (fileId > 0 && (type === 'file_uploaded' || type === 'file_added')) {
		out.push({
			key: 'file',
			label: 'Open the file in Nextcloud Files',
			short: 'File ↗',
			href: generateUrl('/f/' + fileId),
		})
	}

	const cardId = Number(m.deck_card_id || 0)
	const boardId = Number(m.deck_board_id || 0)
	if (cardId > 0 && boardId > 0) {
		out.push({
			key: 'deck',
			label: 'Open the card in Nextcloud Deck',
			short: 'Card ↗',
			href: generateUrl('/apps/deck/') + `#/board/${boardId}/card/${cardId}`,
		})
	}

	return out
}

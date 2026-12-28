<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Listener;

use OCA\ReidelCrm\Service\ActivityService;
use OCA\ReidelCrm\Db\ActivityMapper;
use OCA\ReidelCrm\Service\ContactCacheService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Logs CRM email activity when Nextcloud Mail syncs new messages.
 *
 * Event: OCA\Mail\Events\NewMessagesSynchronized
 *   getAccount()  → OCA\Mail\Account      (getUserId(), getId())
 *   getMailbox()  → OCA\Mail\Db\Mailbox   (isInbox(), isSpecialUse('\\sent'))
 *   getMessages() → OCA\Mail\Db\Message[] (getFrom(), getTo(), getSubject(),
 *                     getSentAt(), getMessageId(), getThreadRootId())
 *
 * Direction is decided by the mailbox:
 *   INBOX   → email_received, match the sender against CRM contacts
 *   Sent    → email_sent,     match the recipients
 * Every other mailbox is ignored.
 *
 * Deduplication:
 *   - the RFC 5322 Message-ID goes into reidel_activity_log.dedupe_key, so one
 *     message can never produce two rows;
 *   - a message sent from Nextcloud Mail was already logged by
 *     MailMessageSentListener at send time, so the Sent-mailbox copy is skipped
 *     when the same summary was logged in the last 48 hours.
 *
 * Soft dependency: only registered when the Mail event class exists.
 *
 * @template-implements IEventListener<\OCA\Mail\Events\NewMessagesSynchronized>
 */
class MailMessagesSynchronizedListener implements IEventListener {

	/** Window for the sent-mail cross-path check (2 days). */
	private const SENT_DEDUPE_WINDOW = 172800;

	public function __construct(
		private ContactCacheService $contacts,
		private ActivityService $activity,
		private ActivityMapper $activityMapper,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!class_exists(\OCA\Mail\Events\NewMessagesSynchronized::class)) {
			return;
		}
		if (!$event instanceof \OCA\Mail\Events\NewMessagesSynchronized) {
			return;
		}

		try {
			$account  = $event->getAccount();
			$mailbox  = $event->getMailbox();
			$messages = $event->getMessages();
			if (!is_array($messages) || $messages === []) {
				return;
			}
			$userId = (string)$account->getUserId();

			$isSent = is_callable([$mailbox, 'isSpecialUse']) && $mailbox->isSpecialUse('\\sent');
			$isInbox = is_callable([$mailbox, 'isInbox']) && $mailbox->isInbox();
			if (!$isSent && !$isInbox) {
				return;
			}

			foreach ($messages as $message) {
				try {
					$this->handleMessage($account, $message, $userId, $isSent);
				} catch (\Throwable $e) {
					$this->logger->debug('MailMessagesSynchronizedListener: message skipped: ' . $e->getMessage());
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning(
				'MailMessagesSynchronizedListener: ' . $e->getMessage(),
				['exception' => $e],
			);
		}
	}

	private function handleMessage(mixed $account, mixed $message, string $userId, bool $isSent): void {
		$subject = is_callable([$message, 'getSubject']) ? (string)($message->getSubject() ?? '') : '';
		$sentAt  = is_callable([$message, 'getSentAt']) ? (int)($message->getSentAt() ?? 0) : 0;

		// Counterpart addresses: sender for incoming, recipients for outgoing.
		$addresses = $isSent
			? $this->extractAddresses(is_callable([$message, 'getTo']) ? $message->getTo() : null)
			: $this->extractAddresses(is_callable([$message, 'getFrom']) ? $message->getFrom() : null);

		if ($addresses === []) {
			return;
		}

		$rfcMessageId = is_callable([$message, 'getMessageId']) ? (string)($message->getMessageId() ?? '') : '';
		$rfcMessageId = trim($rfcMessageId, "<> \t\r\n");

		foreach (array_unique($addresses) as $counterpart) {
			$contact = $this->contacts->findByEmail($counterpart);
			if ($contact === null) {
				continue;
			}
			// Owner isolation — only the owner of the contact sees the activity.
			if ($contact->getOwnerId() !== null && $contact->getOwnerId() !== $userId) {
				continue;
			}

			$type = $isSent ? ActivityService::TYPE_EMAIL_SENT : ActivityService::TYPE_EMAIL_RECEIVED;
			$summaryLine = sprintf(
				$isSent ? 'Email sent to %s — %s' : 'Email received from %s — %s',
				$counterpart,
				mb_substr($subject !== '' ? $subject : '(no subject)', 0, 100),
			);

			// A mail sent FROM Nextcloud Mail was already logged by MailMessageSentListener
			// (MessageSentEvent) when it went out; the Sent-mailbox copy reaches us on a
			// later sync with a slightly different timestamp, so an exact key match is
			// unreliable. Skip when the same summary was logged recently — but first
			// backfill the RFC message id onto that row if it is missing: the send
			// event has no message id, and the timeline uses it to deep-link to the
			// message in Nextcloud Mail.
			if ($isSent
				&& $this->activityMapper->hasRecentEntry(null, ActivityService::TYPE_EMAIL_SENT, $summaryLine, self::SENT_DEDUPE_WINDOW)) {
				if ($rfcMessageId !== '') {
					$this->backfillMessageId($summaryLine, $rfcMessageId);
				}
				continue;
			}

			// Inbound (and externally-sent mail reaching the Sent mailbox) is keyed by
			// the RFC 5322 Message-ID: one activity row per message, ever.
			$dedupeKey = $rfcMessageId !== '' ? 'mail-rfc:' . mb_substr($rfcMessageId, 0, 100) : '';

			$this->activity->log(
				contactCacheId: $contact->getId(),
				type: $type,
				summary: $summaryLine,
				metadata: [
					'subject'           => mb_substr($subject, 0, 255),
					'counterpart_email' => $counterpart,
					'direction'         => $isSent ? 'out' : 'in',
					'rfc_message_id'    => $rfcMessageId !== '' ? mb_substr($rfcMessageId, 0, 255) : null,
				],
				source: 'nextcloud',
				occurredAt: $sentAt > 0 ? $sentAt : null,
				actorUserId: $userId,
				dedupeKey: $dedupeKey !== '' ? $dedupeKey : null,
			);
		}
	}

	/**
	 * A message sent from Nextcloud Mail is logged at send time by
	 * MailMessageSentListener (MessageSentEvent), which carries no RFC message
	 * id. When the Sent mailbox sync later sees the same message it has the id —
	 * merge it into the existing row's metadata so the timeline can deep-link to
	 * the message in Mail.
	 */
	private function backfillMessageId(string $summaryLine, string $rfcMessageId): void {
		$row = $this->activityMapper->findRecentEntry(
			null,
			ActivityService::TYPE_EMAIL_SENT,
			$summaryLine,
			self::SENT_DEDUPE_WINDOW,
		);
		if ($row === null) {
			return;
		}
		$metadata = $row->getMetadataJson() !== null
			? (json_decode($row->getMetadataJson(), true) ?: [])
			: [];
		if (!empty($metadata['rfc_message_id'])) {
			return;
		}
		$metadata['rfc_message_id'] = mb_substr($rfcMessageId, 0, 255);
		$row->setMetadataJson(json_encode($metadata));
		$this->activityMapper->update($row);
	}

	/**
	 * Normalise whatever the Mail app hands us (OCA\Mail\AddressList with
	 * iterate()/first(), an array, or a plain string) into lower-cased emails.
	 *
	 * @return string[]
	 */
	private function extractAddresses(mixed $addressList): array {
		$items = [];
		if ($addressList === null) {
			return [];
		}
		if (is_string($addressList)) {
			$items = [$addressList];
		} elseif (is_array($addressList)) {
			$items = $addressList;
		} elseif (is_object($addressList) && is_callable([$addressList, 'iterate'])) {
			foreach ($addressList->iterate() as $address) {
				$items[] = $address;
			}
		} elseif (is_object($addressList) && is_callable([$addressList, 'jsonSerialize'])) {
			$items = (array)$addressList->jsonSerialize();
		}

		$emails = [];
		foreach ($items as $item) {
			$email = '';
			if (is_string($item)) {
				$email = $item;
			} elseif (is_array($item) && isset($item['email'])) {
				$email = (string)$item['email'];
			} elseif (is_object($item) && is_callable([$item, 'getEmail'])) {
				$email = (string)($item->getEmail() ?? '');
			} elseif (is_object($item) && is_callable([$item, 'getCustomEmail'])) {
				$email = (string)($item->getCustomEmail() ?? '');
			}
			$email = trim($email);
			if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
				$emails[] = strtolower($email);
			}
		}
		return $emails;
	}
}

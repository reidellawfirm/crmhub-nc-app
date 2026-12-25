<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Listener;

use OCA\ReidelCrm\Db\ActivityMapper;
use OCA\ReidelCrm\Service\ActivityService;
use OCA\ReidelCrm\Service\ContactCacheService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Logs a CRM `email_sent` activity when a user sends a message from the
 * Nextcloud Mail app.
 *
 * Event shape (OCA\Mail\Events\MessageSentEvent, Mail 3.x–6.x):
 *   getAccount()      → OCA\Mail\Account        (getUserId(), getEmail(), getId())
 *   getLocalMessage() → OCA\Mail\Db\LocalMessage (getSubject(), getRecipients(), getSendAt())
 *   There is NO getMessage() and no RFC Message-ID on a local (unsent→sent) row —
 *   Mail deletes the local row right after sending.
 *
 * Deduplication: the Sent mailbox sync (NewMessagesSynchronized) also sees this
 * message later. A stable dedupe key is built from account + recipients +
 * subject + send time so the two paths cannot double-log.
 *
 * Soft dependency: only registered when OCA\Mail\Events\MessageSentEvent exists.
 *
 * @template-implements IEventListener<\OCA\Mail\Events\MessageSentEvent>
 */
class MailMessageSentListener implements IEventListener {

	public function __construct(
		private ContactCacheService $contacts,
		private ActivityService $activity,
		private ActivityMapper $activityMapper,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!class_exists(\OCA\Mail\Events\MessageSentEvent::class)) {
			return;
		}
		if (!$event instanceof \OCA\Mail\Events\MessageSentEvent) {
			return;
		}

		try {
			$account = $event->getAccount();
			$message = $event->getLocalMessage();
			$userId  = (string)$account->getUserId();

			$subject = is_callable([$message, 'getSubject']) ? (string)$message->getSubject() : '';

			// LocalMessage::getRecipients() → Recipient[] (each has getEmail()).
			$recipients = [];
			if (is_callable([$message, 'getRecipients'])) {
				foreach ((array)($message->getRecipients() ?? []) as $recipient) {
					$email = is_object($recipient) && is_callable([$recipient, 'getEmail'])
						? (string)$recipient->getEmail()
						: (is_string($recipient) ? $recipient : '');
					if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
						$recipients[] = strtolower($email);
					}
				}
			}
			if ($recipients === []) {
				return;
			}

			$sendAt = is_callable([$message, 'getSendAt']) ? (int)($message->getSendAt() ?? 0) : 0;

			foreach (array_unique($recipients) as $recipientEmail) {
				$contact = $this->contacts->findByEmail($recipientEmail);
				if ($contact === null) {
					continue;
				}
				// Owner isolation — only the user who owns the contact gets the activity.
				if ($contact->getOwnerId() !== null && $contact->getOwnerId() !== $userId) {
					continue;
				}

				$summaryLine = sprintf(
					'Email sent to %s — %s',
					$recipientEmail,
					mb_substr($subject !== '' ? $subject : '(no subject)', 0, 100),
				);

				// Stable key shared with the inbound-sync listener: same account,
				// recipient, subject and minute → same key.
				$dedupeKey = sprintf(
					'mail-sent:%s:%s:%s:%d',
					(string)$account->getId(),
					sha1($recipientEmail . '|' . $subject),
					$userId,
					(int)floor($sendAt / 60),
				);

				if ($this->activityMapper->hasRecentEntry(null, ActivityService::TYPE_EMAIL_SENT, $summaryLine, 120)) {
					continue;
				}

				$this->activity->log(
					contactCacheId: $contact->getId(),
					type: ActivityService::TYPE_EMAIL_SENT,
					summary: $summaryLine,
					metadata: [
						'subject'           => mb_substr($subject, 0, 255),
						'counterpart_email' => $recipientEmail,
						'direction'         => 'out',
					],
					source: 'nextcloud',
					occurredAt: $sendAt > 0 ? $sendAt : null,
					actorUserId: $userId,
					dedupeKey: $dedupeKey,
				);
			}
		} catch (\Throwable $e) {
			$this->logger->warning(
				'MailMessageSentListener: failed to log activity: ' . $e->getMessage(),
				['exception' => $e],
			);
		}
	}
}

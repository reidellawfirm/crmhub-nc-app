<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Service;

use OCA\ReidelCrm\AppInfo\Application;
use OCA\ReidelCrm\Db\ContactMapper;
use OCP\IAppConfig;
use OCP\IServerContainer;
use Psr\Log\LoggerInterface;

/**
 * Bulk-imports existing Nextcloud Contacts (CardDAV vCards) into the CRM.
 *
 * Contacts created *after* the app is installed arrive automatically through
 * CardCreatedListener. Contacts that already existed before that never fired a
 * CardDAV create event, so this service backfills them on demand.
 *
 * Behaviour:
 *  - walks the user's own address books (CardDavBackend::getUsersOwnAddressBooks)
 *    or a single address book when `contact_import_addressbook` is configured;
 *  - upserts each vCard through ContactCacheService::upsertFromVCard() in
 *    QUIET mode (no per-contact activity / note copy);
 *  - skips (and counts) contacts whose e-mail already belongs to a *different*
 *    CRM record (the email column is globally unique);
 *  - is idempotent: a second run updates the existing rows.
 */
class ContactImportService {

	public const SETTING_ADDRESSBOOK = 'contact_import_addressbook';
	public const SETTING_STATUS = 'contact_import_status';

	public function __construct(
		private ContactCacheService $contacts,
		private ContactMapper $contactMapper,
		private IAppConfig $appConfig,
		private IServerContainer $serverContainer,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Import the given user's contacts.
	 *
	 * @param string      $userId         NC user whose address books are read.
	 * @param string|null $addressBook    Optional address-book URI override; null → admin setting → all own books.
	 * @param string|null $status         Status for newly created CRM rows (null → admin setting → 'inactive').
	 * @return array{scanned:int, imported:int, updated:int, duplicates:int, errors:int, addressBooks:string[], duplicateEmails:string[]}
	 */
	public function importForUser(string $userId, ?string $addressBook = null, ?string $status = null): array {
		$stats = [
			'scanned' => 0,
			'imported' => 0,
			'updated' => 0,
			'duplicates' => 0,
			'errors' => 0,
			'addressBooks' => [],
			'duplicateEmails' => [],
		];

		if (!class_exists(\OCA\DAV\CardDAV\CardDavBackend::class)) {
			return $stats;
		}

		$bookFilter = $addressBook ?? $this->appConfig->getValueString(Application::APP_ID, self::SETTING_ADDRESSBOOK, '');
		$bookFilter = trim($bookFilter);
		$statusOnCreate = $status ?? $this->appConfig->getValueString(Application::APP_ID, self::SETTING_STATUS, 'inactive');
		$statusOnCreate = trim($statusOnCreate) !== '' ? trim($statusOnCreate) : 'inactive';

		try {
			/** @var \OCA\DAV\CardDAV\CardDavBackend $backend */
			$backend = $this->serverContainer->get(\OCA\DAV\CardDAV\CardDavBackend::class);
		} catch (\Throwable $e) {
			$this->logger->warning('ContactImportService: CardDAV backend unavailable: ' . $e->getMessage());
			return $stats;
		}

		try {
			$books = $backend->getUsersOwnAddressBooks('principals/users/' . $userId);
		} catch (\Throwable $e) {
			$this->logger->warning('ContactImportService: could not list address books: ' . $e->getMessage());
			return $stats;
		}

		$cards = [];
		foreach ($books as $book) {
			$uri = (string)($book['uri'] ?? '');
			if ($bookFilter !== '' && $uri !== $bookFilter) {
				continue;
			}
			$bookId = (int)($book['id'] ?? 0);
			if ($bookId <= 0) {
				continue;
			}
			$stats['addressBooks'][] = $uri;
			try {
				foreach ($backend->getCards($bookId) as $card) {
					$cards[] = ['bookUri' => $uri, 'card' => $card];
				}
			} catch (\Throwable $e) {
				$this->logger->warning('ContactImportService: getCards failed for ' . $uri . ': ' . $e->getMessage());
			}
		}

		foreach ($cards as $item) {
			$stats['scanned']++;
			$card = $item['card'];
			$bookUri = $item['bookUri'];
			$raw = $card['carddata'] ?? '';
			$vcard = is_resource($raw) ? stream_get_contents($raw) : (string)$raw;
			if ($vcard === '') {
				$stats['errors']++;
				continue;
			}

			$uid = trim((string)($card['uid'] ?? ''));
			if ($uid === '') {
				if (preg_match('/^UID[^:]*:(.+)$/mi', $vcard, $m)) {
					$uid = trim($m[1]);
				}
			}
			if ($uid === '') {
				$stats['errors']++;
				continue;
			}

			$existing = $this->contacts->findByVcardUidOrNull($uid);

			if ($existing === null) {
				// New CRM row — check whether its e-mail belongs to another record.
				$parsed = $this->contacts->parseVCard($vcard);
				$email = trim((string)($parsed['email'] ?? ''));
				if ($email !== '' && $this->contactMapper->findByEmailExcluding($email) !== null) {
					$stats['duplicates']++;
					$stats['duplicateEmails'][] = $email;
					continue;
				}
			}

			try {
				$this->contacts->upsertFromVCard(
					$uid,
					$vcard,
					$bookUri,
					$userId,
					$userId,
					true,
					$statusOnCreate,
				);
				if ($existing === null) {
					$stats['imported']++;
				} else {
					$stats['updated']++;
				}
			} catch (\Throwable $e) {
				$stats['errors']++;
				$this->logger->debug('ContactImportService: skipped ' . $uid . ': ' . $e->getMessage());
			}
		}

		return $stats;
	}
}

<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Controller;

use OCA\ReidelCrm\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\Security\ICrypto;

class ConfigController extends Controller {

	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $appConfig,
		private ICrypto $crypto,
	) {
		parent::__construct($appName, $request);
	}

	public function getConfig(): DataResponse {
		$tokenExpiresAt = (int)$this->appConfig->getValueString(Application::APP_ID, 'windmill_token_expires_at', '0');
		return new DataResponse([
			'windmill_token_set'     => $this->appConfig->getValueString(Application::APP_ID, 'windmill_token', '') !== '',
			'windmill_token_expires_at' => $tokenExpiresAt,
			'windmill_token_expired' => $tokenExpiresAt > 0 && time() > $tokenExpiresAt,
			'email_archive_subfolder' => $this->appConfig->getValueString(Application::APP_ID, 'email_archive_subfolder', 'Correspondence'),
			'case_files_path' => $this->appConfig->getValueString(Application::APP_ID, 'case_files_path', 'Law_Firm/Case_Files'),
			'deck_project_board_ids' => $this->appConfig->getValueString(Application::APP_ID, 'deck_project_board_ids', '22,12,13,23'),
			'case_adoption_enabled' => $this->appConfig->getValueString(Application::APP_ID, 'case_adoption_enabled', 'no'),
			'case_adoption_tags' => $this->appConfig->getValueString(Application::APP_ID, 'case_adoption_tags', 'Business Sale,Compliance Memo,FDD Review,Franchise Exit'),
			'calendar_include_ids' => $this->appConfig->getValueString(Application::APP_ID, 'calendar_include_ids', ''),
			'contact_import_addressbook' => $this->appConfig->getValueString(Application::APP_ID, 'contact_import_addressbook', ''),
			// Pruning / automation settings
			'activity_log_retention_days' => (int)$this->appConfig->getValueString(Application::APP_ID, 'activity_log_retention_days', (string)\OCA\ReidelCrm\BackgroundJob\ActivityLogPruningJob::DEFAULT_RETENTION_DAYS),
			'overdue_threshold_days'      => (int)$this->appConfig->getValueString(Application::APP_ID, 'overdue_threshold_days', '0'),
			// Deck reverse-provisioning
			'deck_reverse_provisioning'   => $this->appConfig->getValueString(Application::APP_ID, 'deck_reverse_provisioning', 'no'),
			'deck_reverse_board_id'       => (int)$this->appConfig->getValueString(Application::APP_ID, 'deck_reverse_board_id', '0'),
		]);
	}

	/**
	 * Rotate the Windmill bearer token.  Generates a new secure random token,
	 * encrypts and stores it, sets the expiry timestamp, and returns the
	 * plaintext exactly once.  The plaintext is NOT stored — subsequent calls
	 * to getConfig() only return windmill_token_set = true.
	 *
	 * @param int $ttlDays  How many days before the token expires (0 = never)
	 */
	public function rotateToken(int $ttlDays = 0): DataResponse {
		$plaintext = bin2hex(random_bytes(32));
		$this->appConfig->setValueString(Application::APP_ID, 'windmill_token', $this->crypto->encrypt($plaintext));

		$ttlDays   = max(0, min(3650, $ttlDays));
		$expiresAt = $ttlDays > 0 ? time() + ($ttlDays * 86400) : 0;
		$this->appConfig->setValueString(Application::APP_ID, 'windmill_token_expires_at', (string)$expiresAt);

		return new DataResponse([
			'token'      => $plaintext,    // Return once — caller must store it securely.
			'expires_at' => $expiresAt,
		]);
	}

	public function setConfig(): DataResponse {
		$windmillToken = $this->request->getParam('windmill_token');
		$archiveSub = $this->request->getParam('email_archive_subfolder');

		if ($windmillToken !== null && $windmillToken !== '') {
			$this->appConfig->setValueString(Application::APP_ID, 'windmill_token', $this->crypto->encrypt($windmillToken));
		}
		if ($archiveSub !== null) {
			$this->appConfig->setValueString(Application::APP_ID, 'email_archive_subfolder', trim($archiveSub, '/') ?: 'Correspondence');
		}

		// Case adoption folders
		$caseFilesPath = $this->request->getParam('case_files_path');
		if ($caseFilesPath !== null) {
			$this->appConfig->setValueString(Application::APP_ID, 'case_files_path', trim($caseFilesPath, '/') ?: 'Law_Firm/Case_Files');
		}
		$deckBoardIds = $this->request->getParam('deck_project_board_ids');
		if ($deckBoardIds !== null) {
			$ids = array_filter(array_map('trim', explode(',', (string)$deckBoardIds)), static fn ($v) => ctype_digit($v) && (int)$v > 0);
			$this->appConfig->setValueString(Application::APP_ID, 'deck_project_board_ids', implode(',', $ids));
		}
		$caseAdoptionEnabled = $this->request->getParam('case_adoption_enabled');
		if ($caseAdoptionEnabled !== null) {
			$this->appConfig->setValueString(Application::APP_ID, 'case_adoption_enabled', $caseAdoptionEnabled === 'yes' ? 'yes' : 'no');
		}
		$caseAdoptionTags = $this->request->getParam('case_adoption_tags');
		if ($caseAdoptionTags !== null) {
			$names = array_filter(array_map('trim', explode(',', (string)$caseAdoptionTags)), static fn ($v) => $v !== '');
			$this->appConfig->setValueString(Application::APP_ID, 'case_adoption_tags', implode(',', $names));
		}
		// CalDAV calendar IDs the CRM should watch (empty = all calendars).
		$calendarIds = $this->request->getParam('calendar_include_ids');
		if ($calendarIds !== null) {
			$ids = array_filter(array_map('trim', explode(',', (string)$calendarIds)), static fn ($v) => ctype_digit($v) && (int)$v > 0);
			$this->appConfig->setValueString(Application::APP_ID, 'calendar_include_ids', implode(',', $ids));
		}

		// Contact import: address book URI to import from (blank = all own books).
		$importBook = $this->request->getParam('contact_import_addressbook');
		if ($importBook !== null) {
			$this->appConfig->setValueString(Application::APP_ID, 'contact_import_addressbook', trim((string)$importBook, "/ \t\n\r\0\x0B"));
		}

		// Pruning / automation settings
		$retentionDays = $this->request->getParam('activity_log_retention_days');
		if ($retentionDays !== null) {
			$days = max(7, min(3650, (int)$retentionDays));
			$this->appConfig->setValueString(Application::APP_ID, 'activity_log_retention_days', (string)$days);
		}
		$overdueDays = $this->request->getParam('overdue_threshold_days');
		if ($overdueDays !== null) {
			$this->appConfig->setValueString(Application::APP_ID, 'overdue_threshold_days', (string)max(0, min(365, (int)$overdueDays)));
		}

		// Deck reverse-provisioning
		$deckReverse = $this->request->getParam('deck_reverse_provisioning');
		if ($deckReverse !== null) {
			$this->appConfig->setValueString(Application::APP_ID, 'deck_reverse_provisioning', $deckReverse === 'yes' ? 'yes' : 'no');
		}
		$deckBoardId = $this->request->getParam('deck_reverse_board_id');
		if ($deckBoardId !== null) {
			$this->appConfig->setValueString(Application::APP_ID, 'deck_reverse_board_id', (string)(int)$deckBoardId);
		}

		return $this->getConfig();
	}
}

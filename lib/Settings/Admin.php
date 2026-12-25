<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Settings;

use OCA\ReidelCrm\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\Settings\ISettings;

class Admin implements ISettings {

	public function __construct(
		private IAppConfig $appConfig,
		private IInitialState $initialState,
	) {
	}

	public function getForm(): TemplateResponse {
		$this->initialState->provideInitialState('crmhub_nc_app-config', [
			'windmill_token_set' => $this->appConfig->getValueString(Application::APP_ID, 'windmill_token', '') !== '',
			'email_archive_subfolder' => $this->appConfig->getValueString(Application::APP_ID, 'email_archive_subfolder', 'Correspondence'),
			'default_project_folder' => $this->appConfig->getValueString(Application::APP_ID, 'default_project_folder', 'CRM Projects'),
			'case_files_path' => $this->appConfig->getValueString(Application::APP_ID, 'case_files_path', 'Law_Firm/Case_Files'),
			'deck_project_board_ids' => $this->appConfig->getValueString(Application::APP_ID, 'deck_project_board_ids', '22,12,13,23'),
			'case_adoption_enabled' => $this->appConfig->getValueString(Application::APP_ID, 'case_adoption_enabled', 'no'),
			'case_adoption_tags' => $this->appConfig->getValueString(Application::APP_ID, 'case_adoption_tags', 'Business Sale,Compliance Memo,FDD Review,Franchise Exit'),
			'calendar_include_ids' => $this->appConfig->getValueString(Application::APP_ID, 'calendar_include_ids', ''),
		]);
		return new TemplateResponse(Application::APP_ID, 'adminSettings');
	}

	public function getSection(): string {
		return 'crmhub_nc_app';
	}

	public function getPriority(): int {
		return 10;
	}
}

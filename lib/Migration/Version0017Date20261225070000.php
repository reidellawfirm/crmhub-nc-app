<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Migration;

use Closure;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use OCP\DB\ISchemaWrapper;

/**
 * Retire the `default_project_folder` setting.
 *
 * The setting fed ProjectService::autoProvisionFolder(), which was only
 * reachable through an `autoCreateFolder` flag that no UI or integration ever
 * supplied (case folders are created by the Windmill intake flow, not by the
 * CRM). The setting was therefore inert, and both it and the provisioning
 * code path have been removed. This purges any stored value.
 */
class Version0017Date20261225070000 extends SimpleMigrationStep {

	private const APP_ID = 'crmhub_nc_app';

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		return null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		try {
			if ($this->appConfig->getValueString(self::APP_ID, 'default_project_folder', '') !== '') {
				$this->appConfig->deleteKey(self::APP_ID, 'default_project_folder');
				$output->info('V0017: removed retired default_project_folder setting.');
			}
		} catch (\Throwable) {
			// Non-fatal.
		}
	}
}

<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\PreConditionNotMetException;

class ConfigController extends Controller {

	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $appConfig,
		private ?string $userId,
		private IEventDispatcher $eventDispatcher,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Set config values
	 *
	 * @param array $values key/value pairs to store in config
	 * @return DataResponse
	 * @throws PreConditionNotMetException
	 */
	#[NoAdminRequired]
	public function setConfig(array $values): DataResponse {
		if ($this->userId === null) {
			throw new PreConditionNotMetException('User must be logged in to set user config values');
		}
		foreach ($values as $key => $value) {
			$this->appConfig->setUserValue($this->userId, $key, $value);
		}
		return new DataResponse(1);
	}

	/**
	 * Set admin config values
	 *
	 * @param array $values key/value pairs to store in app config
	 * @return DataResponse
	 */
	public function setAdminConfig(array $values): DataResponse {
		$changes = [];
		foreach ($values as $key => $value) {
			$oldValue = $this->appConfig->hasAppKey($key, true)
				? $this->appConfig->getAppValueString($key, lazy: true)
				: null;
			if ($this->appConfig->setAppValueString($key, $value, lazy: true)) {
				$changes[] = [$key, $oldValue, $value];
			}
		}
		foreach ($changes as [$key, $oldValue, $newValue]) {
			$this->audit(
				'The Context Chat admin setting "%s" was changed from "%s" to "%s" by "%s"',
				[
					'setting' => $key,
					'oldValue' => $oldValue,
					'newValue' => $newValue,
					'user' => $this->userId,
				],
				'context_chat.admin_setting.updated',
			);
		}
		return new DataResponse(1);
	}

	/**
	 * Log a critical action to the admin audit log
	 *
	 * The `$operation` parameter of `CriticalActionPerformedEvent` only exists since Nextcloud 36,
	 * on older versions the extra constructor argument is ignored by PHP.
	 */
	private function audit(string $message, array $params, string $operation): void {
		/** @psalm-suppress TooManyArguments */
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			$message,
			$params,
			false,
			$operation,
		));
	}
}

<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Settings;

use OCA\ContextChat\Service\StatisticsService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IGroupManager;
use OCP\IUserSession;
use OCP\Settings\IDelegatedSettings;

class AdminSettings implements IDelegatedSettings {
	public function __construct(
		private IInitialState $initialState,
		private StatisticsService $statisticsService,
		private IGroupManager $groupManager,
		private IUserSession $userSession,
	) {
	}

	/**
	 * @return TemplateResponse
	 */
	public function getForm(): TemplateResponse {
		$stats = $this->statisticsService->getStatistics();
		$this->initialState->provideInitialState('stats', $stats);
		$user = $this->userSession->getUser();
		$this->initialState->provideInitialState('canManageIndexErrors', $user !== null && $this->groupManager->isAdmin($user->getUID()));
		return new TemplateResponse('context_chat', 'admin');
	}

	/**
	 * @return string the section ID, e.g. 'sharing'
	 */
	public function getSection(): string {
		return 'ai';
	}

	/**
	 * @return int whether the form should be rather on the top or bottom of the admin section. The forms are arranged in ascending order of the priority values. It is required to return a value between 0 and 100.
	 */
	public function getPriority(): int {
		return 50;
	}

	public function getName(): ?string {
		return null;
	}

	public function getAuthorizedAppConfig(): array {
		return [];
	}
}

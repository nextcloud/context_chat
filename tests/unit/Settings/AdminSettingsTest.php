<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Tests;

use OCA\ContextChat\Service\StatisticsService;
use OCA\ContextChat\Settings\AdminSettings;
use OCP\AppFramework\Services\IInitialState;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AdminSettingsTest extends TestCase {
	private IInitialState&MockObject $initialState;
	private StatisticsService&MockObject $statisticsService;
	private IGroupManager&MockObject $groupManager;
	private IUserSession&MockObject $userSession;
	private AdminSettings $settings;

	protected function setUp(): void {
		parent::setUp();
		$this->initialState = $this->createMock(IInitialState::class);
		$this->statisticsService = $this->createMock(StatisticsService::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->settings = new AdminSettings(
			$this->initialState,
			$this->statisticsService,
			$this->groupManager,
			$this->userSession,
		);
	}

	private function sessionUser(?IUser $user): void {
		$this->userSession->method('getUser')->willReturn($user);
	}

	public function testCanManageIndexErrorsTrueForAdmin(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$this->sessionUser($user);
		$this->groupManager->method('isAdmin')->with('admin')->willReturn(true);

		$provided = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$provided) {
				$provided[$key] = $value;
			});

		$this->settings->getForm();
		$this->assertSame(true, $provided['canManageIndexErrors']);
	}

	public function testCanManageIndexErrorsFalseForDelegatedAdmin(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('delegated');
		$this->sessionUser($user);
		$this->groupManager->method('isAdmin')->with('delegated')->willReturn(false);

		$provided = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$provided) {
				$provided[$key] = $value;
			});

		$this->settings->getForm();
		$this->assertSame(false, $provided['canManageIndexErrors']);
	}

	public function testCanManageIndexErrorsFalseWithoutSession(): void {
		$this->sessionUser(null);
		$this->groupManager->expects($this->never())->method('isAdmin');

		$provided = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$provided) {
				$provided[$key] = $value;
			});

		$this->settings->getForm();
		$this->assertSame(false, $provided['canManageIndexErrors']);
	}
}

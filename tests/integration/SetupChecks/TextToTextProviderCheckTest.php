<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Tests\SetupChecks;

use OCA\ContextChat\SetupChecks\TextToTextProviderCheck;
use OCP\IL10N;
use OCP\SetupCheck\SetupResult;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\TaskTypes\TextToText;
use PHPUnit\Framework\TestCase;

class TextToTextProviderCheckTest extends TestCase {
	public function testWarnsWhenNoProviderIsAvailable(): void {
		$taskProcessingManager = $this->createMock(IManager::class);
		$taskProcessingManager->method('getAvailableTaskTypeIds')->willReturn([]);

		$check = new TextToTextProviderCheck($this->createMock(IL10N::class), $taskProcessingManager);

		$this->assertSame(SetupResult::WARNING, $check->run()->getSeverity());
	}

	public function testSucceedsWhenProviderIsAvailable(): void {
		$taskProcessingManager = $this->createMock(IManager::class);
		$taskProcessingManager->method('getAvailableTaskTypeIds')->willReturn([TextToText::ID]);

		$check = new TextToTextProviderCheck($this->createMock(IL10N::class), $taskProcessingManager);

		$this->assertSame(SetupResult::SUCCESS, $check->run()->getSeverity());
	}
}

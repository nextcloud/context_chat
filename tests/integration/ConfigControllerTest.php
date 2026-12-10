<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Tests;

use OCA\ContextChat\AuditLog\Operation;
use OCA\ContextChat\Controller\ConfigController;
use OCA\ContextChat\Tests\AuditLog\OperationTest;
use OCP\AppFramework\Services\IAppConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;

class ConfigControllerTest extends TestCase {
	public function testSetAdminConfigLogsKeyNamesOnly(): void {
		$events = [];
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('dispatchTyped')->willReturnCallback(static function (object $event) use (&$events): void {
			$events[] = $event;
		});
		$controller = new ConfigController('context_chat', $this->createMock(IRequest::class), $this->createMock(IAppConfig::class), 'admin', $eventDispatcher);

		$controller->setAdminConfig(['logfile' => '/secret/path', 'indexing_batch_size' => '100']);

		$this->assertCount(1, $events);
		$this->assertInstanceOf(CriticalActionPerformedEvent::class, $events[0]);
		$this->assertSame('Context Chat admin settings were changed: %s', $events[0]->getLogMessage());
		$this->assertSame(['keys' => 'logfile, indexing_batch_size'], $events[0]->getParameters());
		OperationTest::assertOperation(Operation::AdminConfigUpdated, $events[0]);
	}
}

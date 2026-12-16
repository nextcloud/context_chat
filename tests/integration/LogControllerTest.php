<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Tests;

use OCA\ContextChat\AuditLog\Operation;
use OCA\ContextChat\Controller\LogController;
use OCA\ContextChat\Logger;
use OCA\ContextChat\Tests\AuditLog\OperationTest;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ZipResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;

class LogControllerTest extends TestCase {
	private array $events = [];

	private function createController(string $logFilepath): LogController {
		$logger = $this->createMock(Logger::class);
		$logger->method('getLogFilepath')->willReturn($logFilepath);
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			$this->events[] = $event;
		});
		return new LogController('context_chat', $this->createMock(IRequest::class), $logger, $eventDispatcher);
	}

	public function testDownloadIsLogged(): void {
		$logFilepath = tempnam(sys_get_temp_dir(), 'cc_log');
		try {
			$response = @$this->createController($logFilepath)->getNextcloudLogs();
		} finally {
			unlink($logFilepath);
		}

		$this->assertInstanceOf(ZipResponse::class, $response);
		$this->assertCount(1, $this->events);
		$this->assertInstanceOf(CriticalActionPerformedEvent::class, $this->events[0]);
		$this->assertSame('Context Chat log files were downloaded', $this->events[0]->getLogMessage());
		$this->assertSame([], $this->events[0]->getParameters());
		OperationTest::assertOperation(Operation::LogsDownloaded, $this->events[0]);
	}

	public function testMissingLogIsNotLogged(): void {
		$response = @$this->createController(sys_get_temp_dir() . '/cc_log_missing_' . uniqid())->getNextcloudLogs();

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame([], $this->events);
	}
}

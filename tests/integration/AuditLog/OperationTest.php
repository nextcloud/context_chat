<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Tests\AuditLog;

use OCA\ContextChat\AuditLog\Operation;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;

class OperationTest extends TestCase {
	public static function assertOperation(Operation $operation, CriticalActionPerformedEvent $event): void {
		if (method_exists($event, 'getOperation')) {
			self::assertSame($operation->value, $event->getOperation());
		}
	}

	public function testOperationIdsMatchServerFormat(): void {
		foreach (Operation::cases() as $operation) {
			$this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
			$this->assertStringStartsWith('context_chat.', $operation->value);
		}
	}

	public function testEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::LogsDownloaded->event('Context Chat log files were downloaded: %s', ['files' => 'a, b']);

		$this->assertSame('Context Chat log files were downloaded: %s', $event->getLogMessage());
		$this->assertSame(['files' => 'a, b'], $event->getParameters());
		$this->assertFalse($event->getObfuscateParameters());
		self::assertOperation(Operation::LogsDownloaded, $event);
	}

	public function testNullParameterBecomesEmptyString(): void {
		$event = Operation::LogsDownloaded->event('%s', ['files' => null]);

		$this->assertSame(['files' => ''], $event->getParameters());
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Tests\Unit\Controller;

use OCA\ContextChat\Controller\ConfigController;
use OCP\AppFramework\Services\IAppConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConfigControllerTest extends TestCase {
	private IAppConfig&MockObject $appConfig;
	/** @var list<CriticalActionPerformedEvent> */
	private array $auditEvents = [];
	private ConfigController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->auditEvents = [];
		$eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (object $event): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					$this->auditEvents[] = $event;
				}
			});

		$this->controller = new ConfigController(
			'context_chat',
			$this->createMock(IRequest::class),
			$this->appConfig,
			'admin',
			$eventDispatcher,
		);
	}

	/**
	 * @param array<string, string> $stored key/value pairs currently stored in the lazy app config
	 */
	private function mockAppConfig(array $stored): void {
		$this->appConfig->method('hasAppKey')
			->willReturnCallback(static fn (string $key, ?bool $lazy = false): bool => $lazy === true && array_key_exists($key, $stored));
		$this->appConfig->method('getAppValueString')
			->willReturnCallback(static fn (string $key, string $default = '', bool $lazy = false): string => $lazy ? ($stored[$key] ?? $default) : $default);
		$this->appConfig->method('setAppValueString')
			->willReturnCallback(static fn (string $key, string $value, bool $lazy = false): bool => ($stored[$key] ?? null) !== $value);
	}

	public function testSetAdminConfigAuditLogsChangedValues(): void {
		$this->mockAppConfig(['crawl_job_interval' => '600', 'wipe_drain_timeout' => '30']);

		$this->controller->setAdminConfig([
			'crawl_job_interval' => '300',
			'wipe_drain_timeout' => '30',
			'fs_listener_job_interval' => '60',
		]);

		self::assertCount(2, $this->auditEvents);
		self::assertSame(
			['setting' => 'crawl_job_interval', 'oldValue' => '600', 'newValue' => '300', 'user' => 'admin'],
			$this->auditEvents[0]->getParameters(),
		);
		self::assertSame(
			['setting' => 'fs_listener_job_interval', 'oldValue' => null, 'newValue' => '60', 'user' => 'admin'],
			$this->auditEvents[1]->getParameters(),
		);
		self::assertSame(
			'The Context Chat admin setting "%s" was changed from "%s" to "%s" by "%s"',
			$this->auditEvents[0]->getLogMessage(),
		);
	}

	public function testSetAdminConfigDoesNotAuditUnchangedValues(): void {
		$this->mockAppConfig(['crawl_job_interval' => '600']);

		$this->controller->setAdminConfig(['crawl_job_interval' => '600']);

		self::assertSame([], $this->auditEvents);
	}
}

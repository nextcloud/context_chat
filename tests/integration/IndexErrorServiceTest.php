<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Tests;

use OCA\ContextChat\Db\IndexErrorMapper;
use OCA\ContextChat\Db\QueueFile;
use OCA\ContextChat\Db\QueueMapper;
use OCA\ContextChat\Service\IndexErrorService;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\ContextChat\Service\IndexErrorService
 */
#[Group('DB')]
class IndexErrorServiceTest extends TestCase {
	private IDBConnection $db;
	private IndexErrorService $service;
	private IndexErrorMapper $indexErrorMapper;
	private QueueMapper $queueMapper;

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->service = Server::get(IndexErrorService::class);
		$this->indexErrorMapper = Server::get(IndexErrorMapper::class);
		$this->queueMapper = Server::get(QueueMapper::class);
		foreach (['context_chat_index_errors', 'context_chat_queue'] as $table) {
			$this->db->getQueryBuilder()->delete($table)->executeStatement();
		}
	}

	protected function tearDown(): void {
		foreach (['context_chat_index_errors', 'context_chat_queue'] as $table) {
			$this->db->getQueryBuilder()->delete($table)->executeStatement();
		}
		parent::tearDown();
	}

	private function makeQueueFile(int $fileId): QueueFile {
		$queueFile = new QueueFile();
		$queueFile->setFileId($fileId);
		$queueFile->setStorageId(1);
		$queueFile->setRootId(2);
		$queueFile->setUpdate(true);
		return $queueFile;
	}

	public function testRecordAndListIndexError(): void {
		$this->service->recordFileError($this->makeQueueFile(123456), 'File 123456 not found');

		$errors = $this->service->getErrors(10, 0);
		$this->assertCount(1, $errors);
		$this->assertSame(123456, $errors[0]->getFileId());
		$this->assertSame('File 123456 not found', $errors[0]->getError());
		$this->assertTrue($errors[0]->getUpdate());
		$this->assertSame(1, $this->service->count());
	}

	public function testRetryRequeuesAndDropsError(): void {
		$queueFile = $this->makeQueueFile(555);
		$this->service->recordFileError($queueFile, 'Couldn\'t find any mounts');
		$error = $this->service->getErrors(10, 0)[0];

		$this->assertTrue($this->service->retry($error->getId()));
		$this->assertSame(0, $this->service->count());

		$requeued = $this->queueMapper->findQueueItemByFileId(555);
		$this->assertNotNull($requeued);
		$this->assertSame(1, $requeued->getStorageId());
		$this->assertSame(2, $requeued->getRootId());
		$this->assertTrue($requeued->getUpdate());
	}

	public function testRetryOnAlreadyQueuedFileOnlyDropsError(): void {
		$this->service->recordFileError($this->makeQueueFile(777), 'error');
		$this->queueMapper->insertIntoQueue($this->makeQueueFile(777));
		$queuedCount = $this->queueMapper->count();
		$error = $this->service->getErrors(10, 0)[0];

		$this->assertTrue($this->service->retry($error->getId()));
		// no duplicate queue entry
		$this->assertSame($queuedCount, $this->queueMapper->count());
		$this->assertSame(0, $this->service->count());
	}

	public function testRetryUnknownIdReturnsFalse(): void {
		$this->assertFalse($this->service->retry(424242));
	}

	public function testDismiss(): void {
		$this->service->recordFileError($this->makeQueueFile(88), 'gone');
		$error = $this->service->getErrors(10, 0)[0];

		$this->assertTrue($this->service->dismiss($error->getId()));
		$this->assertSame(0, $this->service->count());
		$this->assertFalse($this->service->dismiss($error->getId()));
	}
}

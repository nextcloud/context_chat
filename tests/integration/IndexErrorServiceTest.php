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
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IFileAccess;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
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
	private IFileAccess&MockObject $fileAccess;

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->indexErrorMapper = Server::get(IndexErrorMapper::class);
		$this->queueMapper = Server::get(QueueMapper::class);
		$this->fileAccess = $this->createMock(IFileAccess::class);
		$this->service = new IndexErrorService(
			$this->indexErrorMapper,
			$this->queueMapper,
			$this->fileAccess,
		);
		foreach (['cc_index_errors', 'context_chat_queue'] as $table) {
			$this->db->getQueryBuilder()->delete($table)->executeStatement();
		}
	}

	protected function tearDown(): void {
		foreach (['cc_index_errors', 'context_chat_queue'] as $table) {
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

	private function cacheEntry(?string $path): ?ICacheEntry {
		if ($path === null) {
			return null;
		}
		$entry = $this->createMock(ICacheEntry::class);
		$entry->method('getPath')->willReturn($path);
		return $entry;
	}

	private function fileAt(string $path): void {
		$this->fileAccess->method('getByFileId')
			->willReturnCallback(fn (int $fileId) => $this->cacheEntry($path));
	}

	public function testRecordAndListIndexError(): void {
		$this->fileAt('files/report.odt');
		$this->service->recordFileError($this->makeQueueFile(123456), 'File 123456 not readable');

		$errors = $this->service->getErrors(10, 0);
		$this->assertCount(1, $errors);
		$this->assertSame(123456, $errors[0]->getFileId());
		$this->assertSame('File 123456 not readable', $errors[0]->getError());
		$this->assertSame('report.odt', $errors[0]->getTitle());
		$this->assertTrue($errors[0]->getUpdate());
		$this->assertSame(1, $this->service->count());
	}

	public function testSkipsFileGoneFromFileCache(): void {
		$this->fileAccess->method('getByFileId')->willReturn(null);
		$this->service->recordFileError($this->makeQueueFile(123456), 'Couldn\'t find any mounts');
		$this->assertSame(0, $this->service->count());
	}

	public function testSkipsTrashedFile(): void {
		$this->fileAt('files_trashbin/files/report.odt.d1234567890');
		$this->service->recordFileError($this->makeQueueFile(123456), 'error');
		$this->assertSame(0, $this->service->count());
	}

	public function testRepeatedErrorUpdatesSameRow(): void {
		$this->fileAt('files/report.odt');
		$this->service->recordFileError($this->makeQueueFile(123456), 'first failure');
		$this->service->recordFileError($this->makeQueueFile(123456), 'second failure');

		$errors = $this->service->getErrors(10, 0);
		$this->assertCount(1, $errors);
		$this->assertSame('second failure', $errors[0]->getError());
		$this->assertSame(1, $this->service->count());
	}

	public function testClearFileErrorRemovesRow(): void {
		$this->fileAt('files/report.odt');
		$this->service->recordFileError($this->makeQueueFile(123456), 'error');
		$this->assertSame(1, $this->service->count());

		$this->service->clearFileError(123456);
		$this->assertSame(0, $this->service->count());
	}

	public function testRetryRequeuesAndDropsError(): void {
		$this->fileAt('files/report.odt');
		$queueFile = $this->makeQueueFile(555);
		$this->service->recordFileError($queueFile, 'error');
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
		$this->fileAt('files/report.odt');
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

	public function testConditionalDeleteRemovesUnchangedRow(): void {
		$this->fileAt('files/report.odt');
		$this->service->recordFileError($this->makeQueueFile(90), 'error');
		$error = $this->service->getErrors(10, 0)[0];

		$this->indexErrorMapper->deleteByIdIfUnchanged($error->getId(), $error->getCreatedAt());
		$this->assertSame(0, $this->service->count());
	}

	public function testConditionalDeleteKeepsTouchedRow(): void {
		$this->fileAt('files/report.odt');
		$this->service->recordFileError($this->makeQueueFile(91), 'error');
		$error = $this->service->getErrors(10, 0)[0];

		$oneHourLater = (clone $error->getCreatedAt())->modify('+1 hour');
		$this->indexErrorMapper->deleteByIdIfUnchanged($error->getId(), $oneHourLater);
		$this->assertSame(1, $this->service->count());
	}

	public function testDismiss(): void {
		$this->fileAt('files/report.odt');
		$this->service->recordFileError($this->makeQueueFile(88), 'gone');
		$error = $this->service->getErrors(10, 0)[0];

		$this->assertTrue($this->service->dismiss($error->getId()));
		$this->assertSame(0, $this->service->count());
		$this->assertFalse($this->service->dismiss($error->getId()));
	}
}

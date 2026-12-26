<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Service;

use OCA\ContextChat\Db\IndexError;
use OCA\ContextChat\Db\IndexErrorMapper;
use OCA\ContextChat\Db\QueueFile;
use OCA\ContextChat\Db\QueueMapper;
use OCP\Files\Cache\IFileAccess;

class IndexErrorService {
	public const LIST_LIMIT = 50;

	public function __construct(
		private IndexErrorMapper $indexErrorMapper,
		private QueueMapper $queueMapper,
		private IFileAccess $fileAccess,
	) {
	}

	/**
	 * Records an indexing failure for a queued file. The queue row is dropped by
	 * the caller afterwards, so this keeps the reason around for the admin view.
	 * Files gone from the file cache or sitting in the trash cannot be indexed
	 * and get no row. Repeated failures of one file update the same row.
	 *
	 * @param QueueFile $queueFile
	 * @param string $error
	 * @return void
	 */
	public function recordFileError(QueueFile $queueFile, string $error): void {
		$fileId = $queueFile->getFileId();
		$path = $this->fileAccess->getByFileId($fileId)?->getPath();
		if ($path === null || str_starts_with($path, 'files_trashbin/')) {
			return;
		}

		$indexError = $this->indexErrorMapper->findByFileId($fileId) ?? new IndexError();
		$indexError->setFileId($fileId);
		$indexError->setStorageId($queueFile->getStorageId());
		$indexError->setRootId($queueFile->getRootId());
		$indexError->setUpdate($queueFile->getUpdate());
		$indexError->setTitle(str_starts_with($path, 'files/') ? substr($path, 6) : $path);
		$indexError->setError($error);
		$indexError->setCreatedAt(new \DateTime());
		if ($indexError->getId() === null) {
			$this->indexErrorMapper->insert($indexError);
		} else {
			$this->indexErrorMapper->update($indexError);
		}
	}

	/**
	 * @return list<IndexError>
	 * @throws \OCP\DB\Exception
	 */
	public function getErrors(int $limit, int $offset): array {
		return $this->indexErrorMapper->getErrors($limit, $offset);
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	public function count(): int {
		return $this->indexErrorMapper->count();
	}

	/**
	 * Drops the recorded error, e.g. once the file is handed to the indexing
	 * backend again.
	 *
	 * @param int $fileId
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function clearFileError(int $fileId): void {
		$this->indexErrorMapper->deleteByFileId($fileId);
	}

	/**
	 * Re-queues the failed file for indexing and drops the error row.
	 *
	 * @param int $id
	 * @return bool whether the file was re-queued
	 */
	public function retry(int $id): bool {
		$indexError = $this->indexErrorMapper->findById($id);
		if ($indexError === null) {
			return false;
		}
		if ($indexError->getStorageId() === null || $indexError->getRootId() === null) {
			return false;
		}
		if ($this->queueMapper->findQueueItemByFileId($indexError->getFileId()) === null) {
			$queueFile = new QueueFile();
			$queueFile->setFileId($indexError->getFileId());
			$queueFile->setStorageId($indexError->getStorageId());
			$queueFile->setRootId($indexError->getRootId());
			$queueFile->setUpdate($indexError->getUpdate());
			$this->queueMapper->insertIntoQueue($queueFile);
		}
		// A worker that re-fails the file while it is being re-queued updates the
		// same row in place; deleting by id alone would drop that fresh failure.
		$this->indexErrorMapper->deleteByIdIfUnchanged($id, $indexError->getCreatedAt());
		return true;
	}

	/**
	 * @param int $id
	 * @return bool
	 */
	public function dismiss(int $id): bool {
		$indexError = $this->indexErrorMapper->findById($id);
		if ($indexError === null) {
			return false;
		}
		$this->indexErrorMapper->deleteByIdIfUnchanged($id, $indexError->getCreatedAt());
		return true;
	}
}

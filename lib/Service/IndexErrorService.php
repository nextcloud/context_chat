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
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\IRootFolder;

class IndexErrorService {
	public const LIST_LIMIT = 50;

	public function __construct(
		private IndexErrorMapper $indexErrorMapper,
		private QueueMapper $queueMapper,
		private IRootFolder $rootFolder,
		private IUserMountCache $userMountCache,
	) {
	}

	/**
	 * Records an indexing failure for a queued file. The queue row is dropped by
	 * the caller afterwards, so this keeps the reason around for the admin view.
	 *
	 * @param QueueFile $queueFile
	 * @param string $error
	 * @return void
	 */
	public function recordFileError(QueueFile $queueFile, string $error): void {
		$indexError = new IndexError();
		$indexError->setFileId($queueFile->getFileId());
		$indexError->setStorageId($queueFile->getStorageId());
		$indexError->setRootId($queueFile->getRootId());
		$indexError->setUpdate($queueFile->getUpdate());
		$indexError->setTitle($this->resolveTitle($queueFile->getFileId()));
		$indexError->setError($error);
		$indexError->setCreatedAt(new \DateTime());
		$this->indexErrorMapper->insert($indexError);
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
		$this->indexErrorMapper->deleteById($id);
		return true;
	}

	/**
	 * @param int $id
	 * @return bool
	 */
	public function dismiss(int $id): bool {
		if ($this->indexErrorMapper->findById($id) === null) {
			return false;
		}
		$this->indexErrorMapper->deleteById($id);
		return true;
	}

	/**
	 * Best-effort display name for the file. The lookup failure is what put the
	 * file in this table, so null is expected in half of the cases.
	 *
	 * @param int $fileId
	 * @return string|null
	 */
	private function resolveTitle(int $fileId): ?string {
		foreach ($this->userMountCache->getMountsForFileId($fileId) as $mount) {
			try {
				$node = $this->rootFolder->getUserFolder($mount->getUser()->getUID())->getFirstNodeById($fileId);
			} catch (\Throwable) {
				continue;
			}
			if ($node instanceof File) {
				return $node->getInternalPath() ?: $node->getName();
			}
		}
		return null;
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Controller;

use OC\User\NoUserException;
use OCA\ContextChat\BackgroundJobs\StorageCrawlJob;
use OCA\ContextChat\Db\QueueActionMapper;
use OCA\ContextChat\Db\QueueContentItem;
use OCA\ContextChat\Db\QueueContentItemMapper;
use OCA\ContextChat\Db\QueueFile;
use OCA\ContextChat\Db\QueueMapper;
use OCA\ContextChat\Service\FetchGuard;
use OCA\ContextChat\Service\IndexErrorService;
use OCA\ContextChat\Service\ProviderConfigService;
use OCA\ContextChat\Type\Source;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\ExAppRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\Files\Config\ICachedMountInfo;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\IDBConnection;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class QueueController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private LoggerInterface $logger,
		private IAppConfig $appConfig,
		private IJobList $jobList,
		private ITimeFactory $timeFactory,
		private QueueMapper $queueMapper,
		private FetchGuard $fetchGuard,
		private IndexErrorService $indexErrorService,
		string $corsMethods = 'PUT, POST, GET, DELETE, PATCH',
		string $corsAllowedHeaders = 'Authorization, Content-Type, Accept, OCS-APIRequest',
		int $corsMaxAge = 1728000,
	) {
		parent::__construct($appName, $request, $corsMethods, $corsAllowedHeaders, $corsMaxAge);
	}

	/**
	 * ExApp-only endpoint to retrieve file contents by fileId
	 * @param IRootFolder $rootFolder
	 * @param int $fileId
	 * @param string $userId
	 * @return DataResponse|StreamResponse
	 */
	#[ExAppRequired]
	#[ApiRoute(verb: 'GET', url: '/files/{fileId}')]
	public function getFileContents(IRootFolder $rootFolder, int $fileId, string $userId) : DataResponse|Http\StreamResponse {
		try {
			$file = $rootFolder->getUserFolder($userId)->getFirstNodeById($fileId);
			if (!$file || !$file instanceof \OCP\Files\File) {
				return new DataResponse(['error' => 'Node is not a file or could not be found.'], Http::STATUS_NOT_FOUND);
			}

			$stream = $file->fopen('r');
			if (!$stream) {
				return new DataResponse(['error' => 'File could not be opened for reading.'], Http::STATUS_UNPROCESSABLE_ENTITY);
			}

			return new Http\StreamResponse($stream);
		} catch (\Throwable $e) {
			$this->logger->error('Unknown error trying to read a file for indexing: ' . $e->getMessage(), ['exception' => $e]);
			return new DataResponse(['error' => 'Unknown error occurred.'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * ExApp-only endpoint to retrieve items from documents queues
	 * @param QueueMapper $queueMapper
	 * @param QueueContentItemMapper $queueContentItemMapper
	 * @param int $n
	 * @return DataResponse
	 */
	#[ExAppRequired]
	#[ApiRoute(verb: 'GET', url: '/queues/documents/')]
	public function getDocumentsQueueItems(
		IRootFolder $rootFolder,
		QueueMapper $queueMapper,
		QueueContentItemMapper $queueContentItemMapper,
		IUserMountCache $userMountCache,
		int $n = 64,
	) : DataResponse {
		if ($n <= 0) {
			return new DataResponse(['message' => 'Parameter n must be a positive integer'], Http::STATUS_BAD_REQUEST);
		}

		$maxN = 1024;
		if ($n > $maxN) {
			$n = $maxN;
		}

		// hand out nothing, the backend waits and asks again
		// wipe everything case, only files wipe or a content provider wipe does not pause here
		if ($this->fetchGuard->isPaused()) {
			return new DataResponse([
				'files' => new \stdClass(),
				'content_providers' => new \stdClass(),
			]);
		}

		try {
			$filesKey = ProviderConfigService::getDefaultProviderKey();
			$files = [];
			// a wipe of the files holds back the files only
			while (count($files) < $n && !$this->fetchGuard->isPaused($filesKey)) {
				$limit = $n - count($files);
				$documents = $queueMapper->getFromQueue($limit);
				if (empty($documents)) {
					break;
				}
				foreach ($documents as $document) {
					if ($queueMapper->lock($document->getId())) {
						try {
							$files[$document->getId()] = $this->getFileSource($document, $rootFolder, $userMountCache);
							try {
								$this->indexErrorService->clearFileError($document->getFileId());
							} catch (\Throwable $clearError) {
								$this->logger->warning('Could not clear index error for file ' . $document->getFileId(), ['exception' => $clearError]);
							}
						} catch (\Exception $e) {
							$this->logger->warning($e->getMessage(), ['exception' => $e]);
							try {
								$this->indexErrorService->recordFileError($document, $e->getMessage());
							} catch (\Throwable $recordError) {
								$this->logger->warning('Could not record index error for file ' . $document->getFileId(), ['exception' => $recordError]);
							}
							$queueMapper->delete($document);
						}
					}
				}
			}

			$contentItems = [];
			while (count($contentItems) < $n) {
				$limit = $n - count($contentItems);
				$documents = $queueContentItemMapper->getFromQueue($limit);
				if (empty($documents)) {
					break;
				}
				foreach ($documents as $document) {
					if ($queueContentItemMapper->lock($document->getId())) {
						$contentItems[$document->getId()] = $this->getContentItemSource($document);
					}
				}
			}

			// A wipe may have started after the pause check. Do a check again here before returning the
			// response to see if that happened. If the pause did happen in between the checks,
			// wipe would be waiting for the locks to unlock, which we do, or proceed with the cleanup, which
			// is fine too since we don't return the docs to the backend, it won't be indexing them.
			//
			// Only the files and a full wipe pause. A wipe of a content provider deletes the provider's
			// items that are not locked, so a fetch can no longer lock them, and waits for the locked ones.
			if ($files !== [] && $this->fetchGuard->isPaused($filesKey)) {
				$queueMapper->unlock(array_keys($files));
				$files = [];
			}
			if ($contentItems !== [] && $this->fetchGuard->isPaused()) {
				$queueContentItemMapper->unlock(array_keys($contentItems));
				$contentItems = [];
			}

			return new DataResponse([
				'files' => (object)$files,
				'content_providers' => (object)$contentItems,
			]);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new DataResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * ExApp-only endpoint for backend to remove items from documents queues
	 * @param IDBConnection $db
	 * @param QueueMapper $queueMapper
	 * @param QueueContentItemMapper $queueContentItemMapper
	 * @param list<int> $files
	 * @param list<int> $content_providers
	 * @return DataResponse
	 */
	#[ExAppRequired]
	#[ApiRoute(verb: 'DELETE', url: '/queues/documents/')]
	public function deleteDocumentsQueueItems(IDBConnection $db, QueueMapper $queueMapper, QueueContentItemMapper $queueContentItemMapper, array $files, array $content_providers) : DataResponse {
		try {
			$db->beginTransaction();
			$queueMapper->removeFromQueue($files);
			$queueContentItemMapper->removeFromQueue($content_providers);
			$db->commit();
		} catch (Exception $e) {
			try {
				$db->rollBack();
			} catch (Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
			}
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new DataResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		try {
			$this->setInitialIndexCompletion();
		} catch (\Throwable $e) {
			$this->logger->warning('Could not check for initial index completion', ['exception' => $e]);
		}

		return new DataResponse();
	}

	/**
	 * Admin-only Stats endpoint for external auto-scalers
	 * @return DataResponse
	 */
	#[ApiRoute(verb: 'GET', url: '/queues/documents/stats')]
	#[Http\Attribute\NoCSRFRequired]
	public function countDocumentsQueueItems(QueueMapper $queueMapper, QueueContentItemMapper $contentItemMapper) : DataResponse {
		try {
			$count = $queueMapper->count();
			foreach ($contentItemMapper->count() as $providerCount) {
				$count += $providerCount;
			}
			$locked = $queueMapper->countLocked();
			foreach ($contentItemMapper->countLocked() as $providerCount) {
				$locked += $providerCount;
			}
			return new DataResponse([ 'scheduled' => $count, 'running' => $locked ]);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new DataResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * ExApp-only endpoint for backend to get actions from queue
	 * @param QueueActionMapper $queueActionMapper
	 * @param int $n
	 * @return DataResponse
	 */
	#[ExAppRequired]
	#[ApiRoute(verb: 'GET', url: '/queues/actions/')]
	public function getActionsQueueItems(QueueActionMapper $queueActionMapper, int $n = 512) : DataResponse {
		if ($this->fetchGuard->isPaused()) {
			// stdClass is used to represent an empty object in the response
			return new DataResponse(['actions' => new \stdClass()]);
		}
		try {
			$actions = [];
			while (count($actions) < $n) {
				$limit = $n - count($actions);
				$documents = $queueActionMapper->getFromQueue($limit);
				if (empty($documents)) {
					break;
				}
				foreach ($documents as $document) {
					if ($queueActionMapper->lock($document->getId())) {
						$actions[$document->getId()] = $document;
					}
				}
			}
			// see getDocumentsQueueItems(), a full wipe may have started since the previous pause check above
			if ($actions !== [] && $this->fetchGuard->isPaused()) {
				$queueActionMapper->unlock(array_keys($actions));
				$actions = [];
			}
			return new DataResponse(['actions' => (object)$actions]);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new DataResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * ExApp-only endpoint for backend to remove items from actions queue
	 * @param IDBConnection $db
	 * @param QueueActionMapper $queueActionMapper
	 * @param list<int> $actions
	 * @return DataResponse
	 */
	#[ExAppRequired]
	#[ApiRoute(verb: 'DELETE', url: '/queues/actions/')]
	public function deleteActionsQueueItems(IDBConnection $db, QueueActionMapper $queueActionMapper, array $actions) : DataResponse {
		try {
			$db->beginTransaction();
			$queueActionMapper->removeFromQueue($actions);
			$db->commit();
			return new DataResponse();
		} catch (Exception $e) {
			try {
				$db->rollBack();
			} catch (Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
			}
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new DataResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Admin-only Stats endpoint for external auto-scalers
	 * @return DataResponse
	 */
	#[ApiRoute(verb: 'GET', url: '/queues/actions/stats')]
	#[Http\Attribute\NoCSRFRequired]
	public function countActionsQueueItems(QueueActionMapper $queueActionMapper) : DataResponse {
		try {
			$count = $queueActionMapper->count();
			$locked = $queueActionMapper->countLocked();
			return new DataResponse([ 'scheduled' => $count, 'running' => $locked ]);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new DataResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function getFileSource(QueueFile $document, IRootFolder $rootFolder, IUserMountCache $userMountCache) : Source {
		$mounts = $userMountCache->getMountsForFileId($document->getFileId());
		if (empty($mounts)) {
			throw new \Exception('Couldn\'t find any mounts for file ' . $document->getFileId());
		}
		$userIds = array_values(array_unique(array_map(
			static fn (ICachedMountInfo $mountInfo) => $mountInfo->getUser()->getUID(),
			$mounts,
		)));

		$file = null;
		foreach ($userIds as $userId) {
			try {
				$node = $rootFolder->getUserFolder($userId)->getFirstNodeById($document->getFileId());
			} catch (NotPermittedException|NoUserException) {
				continue;
			}
			if ($node instanceof File) {
				$file = $node;
				break;
			}
		}
		if ($file === null) {
			throw new \Exception('File ' . $document->getFileId() . ' not found or not a file (tried users: ' . implode(', ', $userIds) . ')');
		}

		return new Source(
			$userIds,
			ProviderConfigService::getSourceId($file->getId()),
			$file->getInternalPath() ?: $file->getPath() ?: $file->getName(),
			null,
			$file->getMTime(),
			$file->getMimeType(),
			ProviderConfigService::getDefaultProviderKey(),
			$file->getSize()
		);
	}

	private function getContentItemSource(QueueContentItem $document) : Source {
		$providerKey = ProviderConfigService::getConfigKey($document->getAppId(), $document->getProviderId());
		return new Source(
			explode(',', $document->getUsers()),
			ProviderConfigService::getSourceId($document->getItemId(), $providerKey),
			$document->getTitle(),
			$document->getContent(),
			$document->getLastModified()->getTimestamp(),
			$document->getDocumentType(),
			$providerKey,
			strlen($document->getContent()),
		);
	}

	/**
	 * @template T of \OCP\BackgroundJob\Job
	 * @psalm-param T::class $jobClass
	 */
	public function getJobCount(string $jobClass): int {
		$countByClass = array_values(array_filter($this->jobList->countByClass(), fn ($row) => $row['class'] == $jobClass));
		$jobCount = count($countByClass) > 0 ? $countByClass[0]['count'] : 0;
		return $jobCount;
	}

	private function setInitialIndexCompletion(): void {
		if ($this->appConfig->getAppValueInt('last_indexed_time', 0, lazy: true) !== 0) {
			return;
		}

		try {
			$crawlJobCount = $this->getJobCount(StorageCrawlJob::class);
			if ($crawlJobCount > 0) {
				$this->logger->debug('StorageCrawlJob\'s still scheduled for execution, intial indexing has not completed.');
				return;
			}
		} catch (\Exception $e) {
			$this->logger->warning('Could not get count of scheduled StorageCrawlJob jobs', ['exception' => $e]);
			return;
		}

		try {
			$lastEnqueuedDbId = $this->appConfig->getAppValueInt('last_enqueued_db_id', -1, lazy: true);
			if ($lastEnqueuedDbId === -1) {
				// Instances that completed their crawl before this value was introduced never got
				// it set, and the migration only backfills it while the referenced file is still
				// queued. Seed it from the queue instead of falling through to counting every file
				// in the file cache on every single request.
				$maxQueuedDbId = $this->queueMapper->getMaxId();
				if ($maxQueuedDbId === null) {
					// no crawl jobs left and nothing queued, so everything has been indexed once
					$this->logger->info('Initial index completion detected, setting last indexed time');
					$this->appConfig->setAppValueInt('last_indexed_time', $this->timeFactory->getTime(), lazy: true);
					return;
				}
				$this->appConfig->setAppValueInt('last_enqueued_db_id', $maxQueuedDbId, lazy: true);
				$lastEnqueuedDbId = $maxQueuedDbId;
			}

			$initiallyQueuedFilesExist = $this->queueMapper->existsQueueItemsUpToDbId($lastEnqueuedDbId);
			if ($initiallyQueuedFilesExist) {
				$this->logger->debug('Initially queued files still in the queue, intial indexing has not completed.');
				return;
			}
			$this->logger->info('Initial index completion detected, setting last indexed time');
			$this->appConfig->setAppValueInt('last_indexed_time', $this->timeFactory->getTime(), lazy: true);
			return;
		} catch (\Exception $e) {
			$this->logger->warning('Could not get last enqueued file\'s DB id', ['exception' => $e]);
		}

		// last enqueued file's ID could not be retrieved, fall back to checking whether the queue is
		// empty. With no crawl jobs left, nothing more will be queued for the initial index.
		try {
			if ($this->queueMapper->getMaxId() === null) {
				$this->logger->info('Initial index completion detected, setting last indexed time');
				$this->appConfig->setAppValueInt('last_indexed_time', $this->timeFactory->getTime(), lazy: true);
			}
		} catch (\Exception $e) {
			$this->logger->warning('Could not check whether the queue is empty', ['exception' => $e]);
		}
	}
}

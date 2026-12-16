<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Controller;

use OCA\ContextChat\Service\IndexErrorService;
use OCA\ContextChat\Settings\AdminSettings;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\DB\Exception;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class IndexErrorController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private IndexErrorService $indexErrorService,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Admin endpoint listing the recorded indexing failures, newest first
	 * @param int $limit
	 * @param int $offset
	 * @return DataResponse
	 */
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/index-errors')]
	public function getIndexErrors(int $limit = IndexErrorService::LIST_LIMIT, int $offset = 0): DataResponse {
		if ($limit <= 0) {
			return new DataResponse(['message' => 'Parameter limit must be a positive integer'], Http::STATUS_BAD_REQUEST);
		}
		$limit = min($limit, 200);
		try {
			return new DataResponse([
				'errors' => $this->indexErrorService->getErrors($limit, $offset),
				'total' => $this->indexErrorService->count(),
			]);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new DataResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Admin endpoint re-queueing a failed file for indexing
	 * @param int $id
	 * @return DataResponse
	 */
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'POST', url: '/index-errors/{id}/retry')]
	public function retryIndexError(int $id): DataResponse {
		try {
			if (!$this->indexErrorService->retry($id)) {
				return new DataResponse(['message' => 'Index error not found or file cannot be re-queued'], Http::STATUS_NOT_FOUND);
			}
			return new DataResponse();
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new DataResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Admin endpoint dismissing a recorded indexing failure
	 * @param int $id
	 * @return DataResponse
	 */
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'DELETE', url: '/index-errors/{id}')]
	public function dismissIndexError(int $id): DataResponse {
		try {
			if (!$this->indexErrorService->dismiss($id)) {
				return new DataResponse(['message' => 'Index error not found'], Http::STATUS_NOT_FOUND);
			}
			return new DataResponse();
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new DataResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}

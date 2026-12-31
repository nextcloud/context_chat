<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Class IndexError
 *
 * An indexing attempt that failed on the PHP side, stored so admins can see
 * why a file never reached the vector database and re-queue it.
 *
 * @package OCA\ContextChat\Db
 * @method int getFileId()
 * @method setFileId(int $fileId)
 * @method ?int getStorageId()
 * @method setStorageId(?int $storageId)
 * @method ?int getRootId()
 * @method setRootId(?int $rootId)
 * @method bool getUpdate()
 * @method setUpdate(bool $update)
 * @method ?string getTitle()
 * @method setTitle(?string $title)
 * @method string getError()
 * @method setError(string $error)
 * @method \DateTime getCreatedAt()
 * @method setCreatedAt(\DateTime $createdAt)
 */
class IndexError extends Entity implements \JsonSerializable {
	protected $fileId;
	protected $storageId;
	protected $rootId;
	protected $update;
	protected $title;
	protected $error;
	protected $createdAt;

	/** @var string[] */
	public static array $columns = ['id', 'file_id', 'storage_id', 'root_id', 'update', 'title', 'error', 'created_at'];
	/** @var string[] */
	public static array $fields = ['id', 'fileId', 'storageId', 'rootId', 'update', 'title', 'error', 'createdAt'];

	public function __construct() {
		$this->addType('fileId', 'integer');
		$this->addType('storageId', 'integer');
		$this->addType('rootId', 'integer');
		$this->addType('update', 'boolean');
		$this->addType('title', 'string');
		$this->addType('error', 'string');
		$this->addType('createdAt', 'datetime');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'fileId' => $this->fileId,
			'storageId' => $this->storageId,
			'rootId' => $this->rootId,
			'update' => $this->update,
			'title' => $this->title,
			'error' => $this->error,
			'createdAt' => $this->createdAt?->getTimestamp(),
		];
	}
}

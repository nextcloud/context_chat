<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<IndexError>
 */
class IndexErrorMapper extends QBMapper {
	protected $db;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'cc_index_errors', IndexError::class);
	}

	/**
	 * @param int $limit
	 * @param int $offset
	 * @return list<IndexError>
	 * @throws \OCP\DB\Exception
	 */
	public function getErrors(int $limit, int $offset): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(IndexError::$columns)
			->from($this->getTableName())
			->setMaxResults($limit)
			->setFirstResult($offset)
			->addOrderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * @return int
	 * @throws \OCP\DB\Exception
	 */
	public function count(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName());
		return (int)$qb->executeQuery()->fetchOne();
	}

	/**
	 * @param int $id
	 * @return IndexError|null
	 */
	public function findById(int $id): ?IndexError {
		$qb = $this->db->getQueryBuilder();
		$qb->select(IndexError::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($id, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|\OCP\DB\Exception) {
			return null;
		}
	}

	/**
	 * @param int $fileId
	 * @return IndexError|null
	 */
	public function findByFileId(int $fileId): ?IndexError {
		$qb = $this->db->getQueryBuilder();
		$qb->select(IndexError::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('file_id', $qb->createPositionalParameter($fileId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|\OCP\DB\Exception) {
			return null;
		}
	}

	/**
	 * @param int $id
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function deleteById(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * Drops the row only if it still carries the given creation timestamp, i.e.
	 * no fresher failure has overwritten it since the caller read it.
	 *
	 * @param int $id
	 * @param \DateTime $createdAt
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function deleteByIdIfUnchanged(int $id, \DateTime $createdAt): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('created_at', $qb->createPositionalParameter($createdAt, IQueryBuilder::PARAM_DATETIME_MUTABLE)))
			->executeStatement();
	}

	/**
	 * @param int $fileId
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function deleteByFileId(int $fileId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('file_id', $qb->createPositionalParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}

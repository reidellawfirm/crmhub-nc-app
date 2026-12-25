<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<CalendarLink>
 */
class CalendarLinkMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'reidel_calendar_links', CalendarLink::class);
	}

	public function find(int $id): CalendarLink {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	public function findOrNull(int $id): ?CalendarLink {
		try {
			return $this->find($id);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** Lookup by the unique (calendar_id, object_uri) pair. */
	public function findByObject(int $calendarId, string $objectUri): ?CalendarLink {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('calendar_id', $qb->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('object_uri', $qb->createNamedParameter($objectUri)))
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return CalendarLink[] */
	public function findByContactId(int $contactId, int $limit = 100): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('contact_id', $qb->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
			->orderBy('starts_at', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/** @return CalendarLink[] */
	public function findByProjectId(int $projectId, int $limit = 100): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('starts_at', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Links belonging to a contact OR any of that contact's projects — the
	 * unified list shown on the contact page.
	 *
	 * @param int[] $projectIds
	 * @return CalendarLink[]
	 */
	public function findByContactOrProjects(int $contactId, array $projectIds, int $limit = 200): array {
		$qb = $this->db->getQueryBuilder();
		$cond = $qb->expr()->eq('contact_id', $qb->createNamedParameter($contactId, IQueryBuilder::PARAM_INT));
		if ($projectIds !== []) {
			$cond = $qb->expr()->orX(
				$cond,
				$qb->expr()->in('project_id', $qb->createNamedParameter($projectIds, IQueryBuilder::PARAM_INT_ARRAY)),
			);
		}
		$qb->select('*')->from($this->getTableName())
			->where($cond)
			->orderBy('starts_at', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function deleteByObject(int $calendarId, string $objectUri): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('calendar_id', $qb->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('object_uri', $qb->createNamedParameter($objectUri)));
		return $qb->executeStatement();
	}

	public function deleteByContactId(int $contactId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('contact_id', $qb->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/** Re-point a link when a contact is merged (RecordOpsController::merge). */
	public function reassignContact(int $fromContactId, int $toContactId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('contact_id', $qb->createNamedParameter($toContactId, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('contact_id', $qb->createNamedParameter($fromContactId, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}
}

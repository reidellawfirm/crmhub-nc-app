<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Nextcloud Calendar event (VEVENT) or Tasks task (VTODO) linked to a CRM
 * contact and/or project. Read-only mirror — the CRM never writes to Calendar.
 *
 * @method int getCalendarId()
 * @method void setCalendarId(int $v)
 * @method string getObjectUri()
 * @method void setObjectUri(string $v)
 * @method string getComponentType()
 * @method void setComponentType(string $v)
 * @method string|null getUid()
 * @method void setUid(?string $v)
 * @method string getOwnerId()
 * @method void setOwnerId(string $v)
 * @method string|null getSummary()
 * @method void setSummary(?string $v)
 * @method string|null getLocation()
 * @method void setLocation(?string $v)
 * @method int|null getStartsAt()
 * @method void setStartsAt(?int $v)
 * @method int|null getEndsAt()
 * @method void setEndsAt(?int $v)
 * @method int getAllDay()
 * @method void setAllDay(int $v)
 * @method string|null getStatus()
 * @method void setStatus(?string $v)
 * @method int|null getCompletedAt()
 * @method void setCompletedAt(?int $v)
 * @method string|null getAttendeesJson()
 * @method void setAttendeesJson(?string $v)
 * @method int|null getContactId()
 * @method void setContactId(?int $v)
 * @method int|null getProjectId()
 * @method void setProjectId(?int $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class CalendarLink extends Entity {
	protected int $calendarId = 0;
	protected string $objectUri = '';
	protected string $componentType = 'VEVENT';
	protected ?string $uid = null;
	protected string $ownerId = '';
	protected ?string $summary = null;
	protected ?string $location = null;
	protected ?int $startsAt = null;
	protected ?int $endsAt = null;
	protected int $allDay = 0;
	protected ?string $status = null;
	protected ?int $completedAt = null;
	protected ?string $attendeesJson = null;
	protected ?int $contactId = null;
	protected ?int $projectId = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('calendarId', 'integer');
		$this->addType('allDay', 'integer');
		$this->addType('startsAt', 'integer');
		$this->addType('endsAt', 'integer');
		$this->addType('completedAt', 'integer');
		$this->addType('contactId', 'integer');
		$this->addType('projectId', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function isTask(): bool {
		return strtoupper($this->componentType) === 'VTODO';
	}

	public function jsonSerialize(): array {
		return [
			'id'            => $this->id,
			'calendarId'    => $this->calendarId,
			'objectUri'     => $this->objectUri,
			'componentType' => $this->componentType,
			'isTask'        => $this->isTask(),
			'uid'           => $this->uid,
			'summary'       => $this->summary,
			'location'      => $this->location,
			'startsAt'      => $this->startsAt,
			'endsAt'        => $this->endsAt,
			'allDay'        => (bool)$this->allDay,
			'status'        => $this->status,
			'completedAt'   => $this->completedAt,
			'attendees'     => $this->attendeesJson ? json_decode($this->attendeesJson, true) : [],
			'contactId'     => $this->contactId,
			'projectId'     => $this->projectId,
		];
	}
}

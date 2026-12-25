<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getVcardUid()
 * @method void setVcardUid(string $v)
 * @method string|null getVcardAddressbookUri()
 * @method void setVcardAddressbookUri(?string $v)
 * @method string|null getEmail()
 * @method void setEmail(?string $v)
 * @method string|null getFirstName()
 * @method void setFirstName(?string $v)
 * @method string|null getLastName()
 * @method void setLastName(?string $v)
 * @method string|null getPhone()
 * @method void setPhone(?string $v)
 * @method string|null getOrganization()
 * @method void setOrganization(?string $v)
 * @method string|null getOwnerId()
 * @method void setOwnerId(?string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method string|null getLeadSource()
 * @method void setLeadSource(?string $v)
 * @method string|null getPipelineStage()
 * @method void setPipelineStage(?string $v)
 * @method string|null getSubmissionId()
 * @method void setSubmissionId(?string $v)
 * @method string|null getFormId()
 * @method void setFormId(?string $v)
 * @method string|null getOriginationLink()
 * @method void setOriginationLink(?string $v)
 * @method int|null getLastActivityAt()
 * @method void setLastActivityAt(?int $v)
 * @method string|null getTagsJson()
 * @method void setTagsJson(?string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class Contact extends Entity {
	protected string $vcardUid = '';
	protected ?string $vcardAddressbookUri = null;
	protected ?string $email = null;
	protected ?string $firstName = null;
	protected ?string $lastName = null;
	protected ?string $phone = null;
	protected ?string $organization = null;
	protected ?string $ownerId = null;
	protected string $status = 'active';
	protected ?string $leadSource    = null;
	protected ?string $pipelineStage = null;
	protected ?string $submissionId = null;
	protected ?string $formId = null;
	protected ?string $originationLink = null;
	protected ?int $lastActivityAt = null;
	protected ?string $tagsJson = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('vcardUid', 'string');
		$this->addType('vcardAddressbookUri', 'string');
		$this->addType('email', 'string');
		$this->addType('firstName', 'string');
		$this->addType('lastName', 'string');
		$this->addType('phone', 'string');
		$this->addType('organization', 'string');
		$this->addType('ownerId', 'string');
		$this->addType('status', 'string');
		$this->addType('leadSource', 'string');
		$this->addType('pipelineStage', 'string');
		$this->addType('submissionId', 'string');
		$this->addType('formId', 'string');
		$this->addType('originationLink', 'string');
		$this->addType('lastActivityAt', 'integer');
		$this->addType('tagsJson', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'vcardUid' => $this->vcardUid,
			'vcardAddressbookUri' => $this->vcardAddressbookUri,
			'email' => $this->email,
			'firstName' => $this->firstName,
			'lastName' => $this->lastName,
			'phone' => $this->phone,
			'organization' => $this->organization,
			'ownerId' => $this->ownerId,
			'status'        => $this->status,
			'leadSource'    => $this->leadSource,
			'pipelineStage' => $this->pipelineStage,
			'submissionId' => $this->submissionId,
			'formId' => $this->formId,
			'originationLink' => $this->originationLink,
			'lastActivityAt' => $this->lastActivityAt,
			'tags' => $this->tagsJson ? json_decode($this->tagsJson, true) : [],
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
		];
	}
}

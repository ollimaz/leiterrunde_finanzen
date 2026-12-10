<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * @method int getPersonId()
 * @method void setPersonId(int $v)
 * @method string getDataEnc()
 * @method void setDataEnc(string $v)
 * @method string getIbanLast4()
 * @method void setIbanLast4(string $v)
 * @method string getUpdatedBy()
 * @method void setUpdatedBy(string $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class BankDetails extends BaseEntity {
	protected int $personId = 0;
	protected string $dataEnc = '';
	protected string $ibanLast4 = '';
	protected string $updatedBy = '';
	protected int $updatedAt = 0;

	public function __construct() {
		foreach (['personId', 'updatedAt'] as $p) {
			$this->addType($p, 'integer');
		}
	}

	/** Never serialize the ciphertext or even metadata wholesale — controllers pick fields explicitly. */
	public function jsonSerialize(): array {
		return [];
	}
}

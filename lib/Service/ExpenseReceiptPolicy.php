<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeFinanzen\Db\Expense;

class ExpenseReceiptPolicy {
	public static function requireReceipt(?int $fileId, ?string $owner): void {
		if ($fileId === null || $fileId <= 0 || $owner === null || trim($owner) === '') {
			throw new ApiException('Upload a receipt before approving or booking this expense', 422);
		}
	}

	/**
	 * Approval gate: the treasurer completes everything the submitter left
	 * open — a receipt-only upload must not be approvable as-is.
	 */
	public static function requireComplete(Expense $e): void {
		self::requireReceipt($e->getFileId(), $e->getFileOwner());
		if ($e->getAmount() === null || (float)$e->getAmount() <= 0) {
			throw new ApiException('Enter an amount before approving this expense', 422);
		}
		$date = $e->getExpenseDate();
		if ($date === null || \DateTimeImmutable::createFromFormat('!Y-m-d', $date) === false) {
			throw new ApiException('Enter a date before approving this expense', 422);
		}
	}

	public static function requirePending(string $status): void {
		if ($status !== 'pending') {
			throw new ApiException('Only pending expenses can be changed; reopen the expense for review first', 409);
		}
	}
}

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

	/** A file the server refused (e.g. too large) must not end up as an expense without a receipt. */
	public static function requireTransferred(?array $upload): void {
		$error = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
		if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
			throw new ApiException('The file is too large for this server', 422);
		}
		if ($error !== UPLOAD_ERR_OK && $error !== UPLOAD_ERR_NO_FILE) {
			throw new ApiException('The file could not be uploaded, please try again', 422);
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
		if (in_array($e->getPaymentMethod(), ['card', 'transfer'], true) && $e->getSourceAccountId() === null) {
			throw new ApiException('Select the bank account used for this payment', 422);
		}
	}

	/** Card, transfer and cash already left the organization's money: only advances are paid back to the person. */
	public static function isRefund(Expense $e): bool {
		return $e->getPaymentMethod() === 'personal';
	}

	public static function canReopen(Expense $e): bool {
		return in_array($e->getStatus(), ['approved', 'rejected'], true)
			|| ($e->getStatus() === 'paid' && !self::isRefund($e));
	}

	public static function requirePending(string $status): void {
		if ($status !== 'pending') {
			throw new ApiException('Only pending expenses can be changed; reopen the expense for review first', 409);
		}
	}
}

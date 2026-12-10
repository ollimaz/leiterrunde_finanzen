<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeFinanzen\Db\Expense;
use OCA\LeiterrundeFinanzen\Service\ExpenseReceiptPolicy;
use PHPUnit\Framework\TestCase;

class ExpenseCompletenessTest extends TestCase {
	private function completeExpense(): Expense {
		$e = new Expense();
		$e->setFileId(5);
		$e->setFileOwner('storage');
		$e->setAmount('12.50');
		$e->setExpenseDate('2026-12-01');
		return $e;
	}

	public function testCompleteExpensePasses(): void {
		ExpenseReceiptPolicy::requireComplete($this->completeExpense());
		$this->addToAssertionCount(1);
	}

	public function testReceiptOnlySubmissionIsNotApprovable(): void {
		$e = new Expense();
		$e->setFileId(5);
		$e->setFileOwner('storage');
		$this->expectException(ApiException::class);
		ExpenseReceiptPolicy::requireComplete($e);
	}

	public function testMissingReceiptBlocks(): void {
		$e = $this->completeExpense();
		$e->setFileId(null);
		$this->expectException(ApiException::class);
		ExpenseReceiptPolicy::requireComplete($e);
	}

	public function testZeroAmountBlocks(): void {
		$e = $this->completeExpense();
		$e->setAmount('0.00');
		$this->expectException(ApiException::class);
		ExpenseReceiptPolicy::requireComplete($e);
	}

	public function testMissingDateBlocks(): void {
		$e = $this->completeExpense();
		$e->setExpenseDate(null);
		$this->expectException(ApiException::class);
		ExpenseReceiptPolicy::requireComplete($e);
	}

	public function testMalformedDateBlocks(): void {
		$e = $this->completeExpense();
		$e->setExpenseDate('not-a-date');
		$this->expectException(ApiException::class);
		ExpenseReceiptPolicy::requireComplete($e);
	}
}

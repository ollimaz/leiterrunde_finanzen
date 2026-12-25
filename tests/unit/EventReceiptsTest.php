<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Tests;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Module\IEventCatalog;
use OCA\LeiterrundeFinanzen\Service\BookService;
use OCA\LeiterrundeFinanzen\Service\ExpenseReceiptPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EventReceiptsTest extends TestCase {
	private function service(bool $mayReadEvents, bool $moduleActive = true): BookService {
		$catalog = $this->createMock(IEventCatalog::class);
		$catalog->method('eventOptions')->willReturn([['id' => 3, 'title' => 'Zeltlager'], ['id' => 4, 'title' => 'Ausflug']]);
		$perm = $this->createMock(\OCA\Leiterrunde\Service\PermissionService::class);
		$perm->method('has')->willReturn($mayReadEvents);
		$modules = $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$modules->method('provider')->willReturn($moduleActive ? $catalog : null);
		return new BookService($perm, $modules,
			$this->createMock(\OCA\LeiterrundeFinanzen\Db\BookMapper::class),
			$this->createMock(\OCA\LeiterrundeFinanzen\Db\AccountMapper::class),
			$this->createMock(\OCA\LeiterrundeFinanzen\Db\ObligationMapper::class),
			$this->createMock(\OCA\Leiterrunde\Service\AuditService::class));
	}

	public function testEventTitle(): void {
		$this->assertSame('Ausflug', $this->service(true)->eventTitle(4));
		$this->assertNull($this->service(true)->eventTitle(null));
		$this->assertNull($this->service(true)->eventTitle(99));
	}

	public function testEventTitleNeedsAccessAndModule(): void {
		$this->assertNull($this->service(false)->eventTitle(4));
		$this->assertNull($this->service(true, false)->eventTitle(4));
	}

	public static function refusedUploads(): array {
		return ['too large' => [UPLOAD_ERR_INI_SIZE], 'form limit' => [UPLOAD_ERR_FORM_SIZE], 'aborted' => [UPLOAD_ERR_PARTIAL], 'disk' => [UPLOAD_ERR_CANT_WRITE]];
	}

	#[DataProvider('refusedUploads')]
	public function testRefusedUploadIsNotSilentlyDropped(int $error): void {
		$this->expectException(ApiException::class);
		ExpenseReceiptPolicy::requireTransferred(['error' => $error, 'tmp_name' => '']);
	}

	public function testCompleteOrMissingUploadPasses(): void {
		ExpenseReceiptPolicy::requireTransferred(['error' => UPLOAD_ERR_OK, 'tmp_name' => '/tmp/x']);
		ExpenseReceiptPolicy::requireTransferred(['error' => UPLOAD_ERR_NO_FILE, 'tmp_name' => '']);
		ExpenseReceiptPolicy::requireTransferred(null);
		$this->addToAssertionCount(1);
	}

	/** @param int[] $accountIds */
	private function withAccounts(array $accountIds): BookService {
		$accounts = $this->createMock(\OCA\LeiterrundeFinanzen\Db\AccountMapper::class);
		$list = array_map(static function (int $id) {
			$a = new \OCA\LeiterrundeFinanzen\Db\Account();
			$a->setId($id);
			$a->setActive(true);
			return $a;
		}, $accountIds);
		$accounts->method('findAll')->willReturn($list);
		$accounts->method('find')->willReturnCallback(static fn (int $id) => $list[array_search($id, $accountIds, true)]);
		return new BookService($this->createMock(\OCA\Leiterrunde\Service\PermissionService::class),
			$this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class),
			$this->createMock(\OCA\LeiterrundeFinanzen\Db\BookMapper::class), $accounts,
			$this->createMock(\OCA\LeiterrundeFinanzen\Db\ObligationMapper::class),
			$this->createMock(\OCA\Leiterrunde\Service\AuditService::class));
	}

	public function testCardReceiptTakesTheOnlyAccountAndOtherwiseLeavesItOpen(): void {
		$card = fn (array $ids, ?int $chosen = null) => $this->withAccounts($ids)->expenseFields(null, null, 'card', $chosen, draft: true)['source_account_id'];
		$this->assertSame(5, $card([5]));
		$this->assertNull($card([5, 6]));
		$this->assertSame(6, $card([5, 6], 6));
		$this->assertNull($card([]));
	}
}

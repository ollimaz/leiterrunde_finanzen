<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Tests;

use OCA\LeiterrundeFinanzen\Db\Account;
use OCA\LeiterrundeFinanzen\Db\AccountMapper;
use OCA\LeiterrundeFinanzen\Service\BankAccountCatalog;
use PHPUnit\Framework\TestCase;

class BankAccountCatalogTest extends TestCase {
	public function testOnlyPayableAccountsAndNoInternalFields(): void {
		$list = [];
		foreach ([1 => 'DE89370400440532013000', 2 => '', 3 => 'DE00370400440532013000'] as $id => $iban) {
			$a = new Account();
			$a->setId($id);
			$a->setName('Konto ' . $id);
			$a->setHolder('Kolpingjugend');
			$a->setIban($iban);
			$a->setMailHint('intern');
			$list[] = $a;
		}
		$accounts = $this->createMock(AccountMapper::class);
		$accounts->expects($this->atLeastOnce())->method('findAll')->with(true)->willReturn($list);
		$catalog = new BankAccountCatalog($accounts);
		$expected = ['id' => 1, 'name' => 'Konto 1', 'holder' => 'Kolpingjugend', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => '', 'bank' => ''];
		$this->assertSame([$expected], $catalog->all());
		$this->assertSame($expected, $catalog->get(1));
		$this->assertNull($catalog->get(3));
		$this->assertNull($catalog->get(99));
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Service;

use OCA\LeiterrundeFinanzen\Db\Account;
use OCA\LeiterrundeFinanzen\Db\AccountMapper;

/**
 * Read-only list for other apps of the suite: active accounts with a valid
 * IBAN, only with what a payer needs. Used by leiterrunde_veranstaltungen, so
 * keep the shape stable.
 *
 * There is no permission check here, because emails are also sent by background
 * jobs. Whoever shows the list to a user has to check that.
 */
class BankAccountCatalog {
	public function __construct(private AccountMapper $accounts) {
	}

	/** @return list<array{id: int, name: string, holder: string, iban: string, bic: string, bank: string}> */
	public function all(): array {
		$payable = array_filter($this->accounts->findAll(true),
			static fn (Account $a) => BankDetailsService::isValidIban((string)$a->getIban()));
		return array_values(array_map(static fn (Account $a) => [
			'id' => $a->getId(),
			'name' => $a->getName(),
			'holder' => (string)$a->getHolder(),
			'iban' => BankDetailsService::formatIban((string)$a->getIban()),
			'bic' => (string)$a->getBic(),
			'bank' => (string)$a->getBank(),
		], $payable));
	}

	/** Null when the account was deleted, deactivated or has no valid IBAN. */
	public function get(int $id): ?array {
		foreach ($this->all() as $account) {
			if ($account['id'] === $id) {
				return $account;
			}
		}
		return null;
	}
}

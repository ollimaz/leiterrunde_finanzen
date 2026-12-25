<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\LeiterrundeFinanzen\Db\Account;
use OCA\LeiterrundeFinanzen\Db\AccountMapper;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeFinanzen\Service\BankDetailsService;
use OCA\LeiterrundeFinanzen\Service\BankMail\ParserRegistry;
use OCA\Leiterrunde\Service\PermissionService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class AccountsController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private AccountMapper $mapper,
		private ParserRegistry $parsers,
		private AuditService $audit,
	) {
		parent::__construct('leiterrunde_finanzen', $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('finance.read');
			return array_map(static fn ($a) => $a->jsonSerialize(), $this->mapper->findAll());
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function parsers(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('finance.read');
			return $this->parsers->all();
		});
	}

	#[NoAdminRequired]
	public function create(
		string $name,
		?string $iban = null,
		?string $parser_key = null,
		?string $mail_hint = null,
		bool $active = true,
		?string $holder = null,
		?string $bic = null,
		?string $bank = null,
	): JSONResponse {
		return $this->wrap(function () use ($name, $iban, $parser_key, $mail_hint, $active, $holder, $bic, $bank) {
			$this->perm->require('finance.write');
			if (trim($name) === '') {
				throw new ApiException('Name required', 422);
			}
			$a = new Account();
			$a->setName(trim($name));
			$this->setPaymentData($a, $iban, $holder, $bic, $bank);
			$a->setParserKey($parser_key);
			$a->setMailHint($mail_hint);
			$a->setActive($active);
			$a = $this->mapper->insert($a);
			$this->audit->diff('account', $a->getId(), null, ['_action' => 'created']);
			return new JSONResponse($a->jsonSerialize(), Http::STATUS_CREATED);
		});
	}

	#[NoAdminRequired]
	public function update(
		int $id,
		?string $name = null,
		?string $iban = null,
		?string $parser_key = null,
		?string $mail_hint = null,
		?bool $active = null,
		?string $holder = null,
		?string $bic = null,
		?string $bank = null,
	): JSONResponse {
		return $this->wrap(function () use ($id, $name, $iban, $parser_key, $mail_hint, $active, $holder, $bic, $bank) {
			$this->perm->require('finance.write');
			$a = $this->mapper->find($id);
			$before = $a->jsonSerialize();
			if ($name !== null) $a->setName(trim($name));
			$this->setPaymentData($a, $iban, $holder, $bic, $bank);
			if ($parser_key !== null) $a->setParserKey($parser_key);
			if ($mail_hint !== null) $a->setMailHint($mail_hint);
			if ($active !== null) $a->setActive($active);
			$a = $this->mapper->update($a);
			$this->audit->diff('account', $a->getId(), $before, $a->jsonSerialize());
			return $a->jsonSerialize();
		});
	}

	/** Families may get these in an email, so a typing error must not get through. Null leaves a value as it is. */
	private function setPaymentData(Account $a, ?string $iban, ?string $holder, ?string $bic, ?string $bank): void {
		if ($iban !== null && $iban !== $a->getIban()) {
			if (trim($iban) !== '' && !BankDetailsService::isValidIban($iban)) {
				throw new ApiException('The IBAN is not valid (checksum mismatch)', 422);
			}
			$a->setIban(trim($iban) !== '' ? BankDetailsService::formatIban($iban) : null);
		}
		if ($holder !== null) {
			if (mb_strlen(trim($holder)) > 200) {
				throw new ApiException('Account holder name is too long', 422);
			}
			$a->setHolder(trim($holder) !== '' ? trim($holder) : null);
		}
		if ($bic !== null) {
			$bic = strtoupper((string)preg_replace('/\s+/', '', $bic));
			if (!BankDetailsService::isValidBic($bic)) {
				throw new ApiException('The BIC is not valid', 422);
			}
			$a->setBic($bic !== '' ? $bic : null);
		}
		if ($bank !== null) {
			if (mb_strlen(trim($bank)) > 200) {
				throw new ApiException('The bank name is too long', 422);
			}
			$a->setBank(trim($bank) !== '' ? trim($bank) : null);
		}
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('finance.write');
			$this->mapper->delete($this->mapper->find($id));
			$this->audit->diff('account', $id, null, ['_action' => 'deleted']);
			return ['ok' => true];
		});
	}
}

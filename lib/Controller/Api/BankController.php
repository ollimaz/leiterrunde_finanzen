<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Controller\Api;

use OCA\Leiterrunde\AppInfo\Application;
use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\NotificationService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeFinanzen\Db\BankDetails;
use OCA\LeiterrundeFinanzen\Db\BankDetailsMapper;
use OCA\LeiterrundeFinanzen\Service\BankDetailsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Per-person bank details (IBAN) for expense payouts.
 *
 * Access model: the linked user manages their own data; the treasury
 * (finance.write) may correct it — the user is notified in that case. The
 * full IBAN leaves the server only for the owner or the paying role
 * (expenses.pay), and only on explicit request (reveal=1); list/display
 * responses are always masked. The IBAN is never written to the audit log.
 */
class BankController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private BankDetailsMapper $mapper,
		private PersonMapper $personMapper,
		private BankDetailsService $bank,
		private AuditService $audit,
		private NotificationService $notifications,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $personId, bool $reveal = false): JSONResponse {
		return $this->wrap(function () use ($personId, $reveal) {
			$this->assertCanRead($personId);
			try {
				$row = $this->mapper->findForPerson($personId);
			} catch (DoesNotExistException) {
				return new JSONResponse(['person_id' => $personId, 'has_details' => false]);
			}
			$data = $this->bank->decryptData($row->getDataEnc());
			$out = [
				'person_id' => $personId,
				'has_details' => true,
				'iban_masked' => BankDetailsService::maskIban($data['iban']),
				'iban_last4' => $row->getIbanLast4(),
				'bic' => $data['bic'],
				'holder' => $data['holder'],
				'updated_at' => $row->getUpdatedAt(),
			];
			if ($reveal) {
				$out['iban'] = BankDetailsService::formatIban($data['iban']);
				$this->audit->diff('bank_details', $row->getId(), null, ['_action' => 'revealed', 'person_id' => $personId]);
			}
			return new JSONResponse($out);
		});
	}

	#[NoAdminRequired]
	public function update(int $personId, string $iban, ?string $bic = null, ?string $holder = null): JSONResponse {
		return $this->wrap(function () use ($personId, $iban, $bic, $holder) {
			$own = $this->perm->currentPerson();
			$isOwn = $own !== null && $own->getId() === $personId;
			if (!$isOwn) {
				$this->perm->require('finance.write');
			}
			$this->requirePerson($personId);
			[$ibanNorm, $bicNorm, $holderNorm] = $this->bank->validate($iban, $bic, $holder);
			$uid = $this->perm->requireLoggedIn()->getUID();
			$created = false;
			try {
				$row = $this->mapper->findForPerson($personId);
			} catch (DoesNotExistException) {
				$row = new BankDetails();
				$row->setPersonId($personId);
				$created = true;
			}
			$row->setDataEnc($this->bank->encryptData($ibanNorm, $bicNorm, $holderNorm));
			$row->setIbanLast4(substr($ibanNorm, -4));
			$row->setUpdatedBy($uid);
			$row->setUpdatedAt(time());
			$row = $created ? $this->mapper->insert($row) : $this->mapper->update($row);
			$this->audit->diff('bank_details', $row->getId(), null,
				['_action' => $created ? 'created' : 'updated', 'person_id' => $personId, 'editor' => $uid, 'self_service' => $isOwn]);
			if (!$isOwn) {
				$this->notifyOwner($personId);
			}
			return new JSONResponse([
				'person_id' => $personId,
				'has_details' => true,
				'iban_masked' => BankDetailsService::maskIban($ibanNorm),
				'iban_last4' => $row->getIbanLast4(),
				'bic' => $bicNorm,
				'holder' => $holderNorm,
				'updated_at' => $row->getUpdatedAt(),
			]);
		});
	}

	#[NoAdminRequired]
	public function destroy(int $personId): JSONResponse {
		return $this->wrap(function () use ($personId) {
			$own = $this->perm->currentPerson();
			$isOwn = $own !== null && $own->getId() === $personId;
			if (!$isOwn) {
				$this->perm->require('finance.write');
			}
			$this->mapper->deleteForPerson($personId);
			$this->audit->diff('bank_details', $personId, null,
				['_action' => 'deleted', 'person_id' => $personId, 'self_service' => $isOwn]);
			if (!$isOwn) {
				$this->notifyOwner($personId);
			}
			return ['ok' => true];
		});
	}

	private function assertCanRead(int $personId): void {
		$own = $this->perm->currentPerson();
		if ($own !== null && $own->getId() === $personId) {
			return;
		}
		$this->perm->require('expenses.pay');
	}

	private function requirePerson(int $personId): void {
		try {
			$this->personMapper->find($personId);
		} catch (\Throwable) {
			throw new ApiException('Unknown person', 404);
		}
	}

	private function notifyOwner(int $personId): void {
		try {
			$person = $this->personMapper->find($personId);
		} catch (\Throwable) {
			return;
		}
		$uid = $person->getNcUserId();
		if ($uid === null || $uid === '') {
			return;
		}
		$name = trim($person->getFirstName() . ' ' . $person->getLastName());
		$this->notifications->notifyState(
			'bank_details_changed',
			['person_id' => $personId, 'first_name' => $person->getFirstName(), 'last_name' => $person->getLastName()],
			[],
			$uid,
			'Bank details changed',
			"Hello {$name},\n\nyour bank details for expense payouts were changed by the treasury. Please check them in the finances app and get in touch if anything is wrong.\n",
		);
	}
}

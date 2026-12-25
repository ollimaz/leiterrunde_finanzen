<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\LeiterrundeFinanzen\Db\Expense;
use OCA\LeiterrundeFinanzen\Db\ExpenseMapper;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\DocumentStorageService;
use OCA\Leiterrunde\Service\NotificationService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\Leiterrunde\Service\SettingsService;
use OCA\LeiterrundeFinanzen\Db\BookMapper;
use OCA\LeiterrundeFinanzen\Service\BookService;
use OCA\LeiterrundeFinanzen\Service\ExpenseArchiveService;
use OCA\LeiterrundeFinanzen\Service\ExpenseReceiptPolicy;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class ExpensesController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private ExpenseMapper $mapper,
		private PersonMapper $personMapper,
		private DocumentStorageService $files,
		private AuditService $audit,
		private NotificationService $notifications,
		private SettingsService $settings,
		private BookService $books,
		private ExpenseArchiveService $archive,
		private BookMapper $bookMapper,
		private IL10N $l,
	) {
		parent::__construct('leiterrunde_finanzen', $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function categories(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('expenses.submitOwn');
			$raw = (string)$this->settings->get('expense_categories', '');
			return array_values(array_filter(array_map('trim', explode(',', $raw))));
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(?int $person_id = null, ?string $status = null, ?int $event_id = null): JSONResponse {
		return $this->wrap(function () use ($person_id, $status, $event_id) {
			if ($this->perm->has('expenses.readAll')) {
				return array_map(static fn ($e) => $e->jsonSerialize(), $this->mapper->findFiltered($person_id, $status, $event_id));
			}
			$this->perm->require('expenses.submitOwn');
			$own = $this->perm->currentPerson();
			if ($own === null) {
				return [];
			}
			return array_map(static fn ($e) => $e->jsonSerialize(), $this->mapper->findFiltered($own->getId(), $status, $event_id));
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$e = $this->mapper->find($id);
			$this->assertCanView($e);
			return $e->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function create(
		?int $person_id = null,
		?string $expense_date = null,
		?float $amount = null,
		?string $category = null,
		?string $description = null,
		?int $event_id = null,
		?int $book_id = null,
		string $payment_method = 'personal',
		?int $source_account_id = null,
		?string $new_event = null,
	): JSONResponse {
		return $this->wrap(function () use ($person_id, $expense_date, $amount, $category, $description, $event_id, $book_id, $payment_method, $source_account_id, $new_event) {
			$own = $this->perm->currentPerson();
			if ($person_id === null) {
				if ($own === null) {
					throw new ApiException('No person is linked to your account', 422);
				}
				$person_id = $own->getId();
			}
			$isOwn = $own !== null && $own->getId() === $person_id;
			if ($isOwn) {
				$this->perm->require('expenses.submitOwn');
			} else {
				$this->perm->require('finance.write');
			}
			$d = $expense_date !== null && $expense_date !== ''
				? \DateTimeImmutable::createFromFormat('!Y-m-d', $expense_date) : null;
			if ($expense_date !== null && $expense_date !== '' && $d === false) {
				throw new ApiException('Invalid date (YYYY-MM-DD)', 422);
			}
			if ($amount !== null && $amount <= 0) {
				throw new ApiException('Invalid amount', 422);
			}
			$user = $this->perm->requireLoggedIn();
			$upload = $this->request->getUploadedFile('file');
			ExpenseReceiptPolicy::requireTransferred($upload);
			$hasUpload = is_array($upload) && !empty($upload['tmp_name']) && is_file($upload['tmp_name']);
			if (!$hasUpload && ($amount === null || $d === null || $d === false)) {
				throw new ApiException('Upload a receipt or enter date and amount', 422);
			}
			$e = new Expense();
			$e->setPersonId($person_id);
			$e->setSubmittedBy($user->getUID());
			if ($d !== null && $d !== false) {
				$e->setExpenseDate($d->format('Y-m-d'));
			}
			if ($amount !== null) {
				$e->setAmount(number_format($amount, 2, '.', ''));
			}
			$e->setCategory($category);
			$e->setDescription($description);
			$event_id = $this->books->resolveEvent($event_id > 0 ? $event_id : null, $new_event);
			$fields = $this->books->expenseFields(
				$event_id, $book_id > 0 ? $book_id : null,
				$payment_method, $source_account_id > 0 ? $source_account_id : null, draft: true);
			foreach ($fields as $k => $v) {
				$e->{'set' . str_replace(' ', '', ucwords(str_replace('_', ' ', $k)))}($v);
			}
			$e->setStatus('pending');
			$e->setCreatedAt(time());
			if ($hasUpload) {
				$vars = $this->docVars($person_id, $e->getEventId());
				$stored = $this->files->store('beleg', $user->getUID(), $upload, $vars);
				$e->setFileId($stored['file_id']);
				$e->setFileOwner($stored['file_owner']);
				$e->setFileName($stored['file_name']);
			}
			$e = $this->mapper->insert($e);
			$this->audit->diff('expense', $e->getId(), null, ['_action' => 'created']);
			$person = $own ?? null;
			try {
				$person ??= $this->personMapper->find($person_id);
			} catch (\Throwable) {
			}
			$eventTitle = $this->books->eventTitle($e->getEventId());
			$this->notifications->notifyState(
				'expense_submitted',
				['person_id' => $person_id, 'first_name' => $person?->getFirstName() ?? '', 'last_name' => $person?->getLastName() ?? ''],
				$this->settings->notifyGroups('finance'),
				null,
				$this->l->t('New expense'),
				// The core translates the text again, so a percent sign must not look like a placeholder.
				str_replace('%', '%%', implode("\n", array_filter([
					$this->l->t('Hello,') . "\n",
					$this->l->t('%s submitted a receipt.', [trim(($person?->getFirstName() ?? '') . ' ' . ($person?->getLastName() ?? ''))]),
					$e->getAmount() !== null ? $this->l->t('Amount: %s EUR', [number_format((float)$e->getAmount(), 2, ',', '.')]) : null,
					$this->l->t('Payment method: %s', [$this->l->t(['cash' => 'Cash', 'card' => 'Card', 'transfer' => 'Bank transfer'][$e->getPaymentMethod()] ?? 'Personal advance')]),
					$eventTitle !== null ? $this->l->t('Event: %s', [$eventTitle]) : null,
				], static fn ($line) => $line !== null)) . "\n"),
			);
			return new JSONResponse($e->jsonSerialize(), Http::STATUS_CREATED);
		});
	}

	#[NoAdminRequired]
	public function update(
		int $id,
		?string $expense_date = null,
		?float $amount = null,
		?string $category = null,
		?string $description = null,
		?int $event_id = null,
		?int $book_id = null,
		?string $payment_method = null,
		?int $source_account_id = null,
	): JSONResponse {
		return $this->wrap(function () use ($id, $expense_date, $amount, $category, $description, $event_id, $book_id, $payment_method, $source_account_id) {
			$e = $this->mapper->find($id);
			$this->perm->assertRecordMutation($e->getPersonId(), $e->getSubmittedBy(), $e->getStatus(), 'expenses.decide');
			ExpenseReceiptPolicy::requirePending($e->getStatus());
			$before = $e->jsonSerialize();
			if ($expense_date !== null) {
				$d = \DateTimeImmutable::createFromFormat('!Y-m-d', $expense_date);
				if ($d === false) {
					throw new ApiException('Invalid date (YYYY-MM-DD)', 422);
				}
				$e->setExpenseDate($d->format('Y-m-d'));
			}
			if ($amount !== null) {
				if ($amount <= 0) {
					throw new ApiException('Invalid amount', 422);
				}
				$e->setAmount(number_format($amount, 2, '.', ''));
			}
			if ($category !== null) {
				$e->setCategory($category);
			}
			if ($description !== null) {
				$e->setDescription($description);
			}
			$params = $this->request->getParams();
			if (array_key_exists('event_id', $params) || array_key_exists('book_id', $params)
				|| array_key_exists('payment_method', $params) || array_key_exists('source_account_id', $params)) {
				$fields = $this->books->expenseFields(
					array_key_exists('event_id', $params) ? ($event_id > 0 ? $event_id : null) : $e->getEventId(),
					array_key_exists('book_id', $params) ? ($book_id > 0 ? $book_id : null) : $e->getBookId(),
					$payment_method ?? $e->getPaymentMethod(),
					array_key_exists('source_account_id', $params) ? ($source_account_id > 0 ? $source_account_id : null) : $e->getSourceAccountId(), draft: true);
				foreach ($fields as $k => $v) {
					$e->{'set' . str_replace(' ', '', ucwords(str_replace('_', ' ', $k)))}($v);
				}
			}
			$e = $this->mapper->update($e);
			$this->audit->diff('expense', $e->getId(), $before, $e->jsonSerialize());
			return $e->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function approve(int $id, ?string $decision_note = null): JSONResponse {
		return $this->decide($id, 'approved', $decision_note);
	}

	#[NoAdminRequired]
	public function reject(int $id, ?string $decision_note = null): JSONResponse {
		return $this->decide($id, 'rejected', $decision_note);
	}

	private function decide(int $id, string $status, ?string $note): JSONResponse {
		return $this->wrap(function () use ($id, $status, $note) {
			$this->perm->require('expenses.decide');
			$e = $this->mapper->find($id);
			if ($e->getStatus() !== 'pending') {
				throw new ApiException('Only open expenses can be decided', 409);
			}
			if ($status === 'approved') {
				ExpenseReceiptPolicy::requireComplete($e);
				$this->files->get($e->getFileOwner(), $e->getFileId());
			}
			$before = $e->jsonSerialize();
			$e->setStatus($status);
			$e->setDecidedBy($this->perm->requireLoggedIn()->getUID());
			$e->setDecidedAt(time());
			$e->setDecisionNote($note);
			if ($status === 'approved' && !ExpenseReceiptPolicy::isRefund($e)) {
				// Nothing is left to pay out.
				$e->setStatus('paid');
				$e->setPaidAt(time());
			}
			$e = $this->mapper->update($e);
			$this->audit->diff('expense', $e->getId(), $before, $e->jsonSerialize());
			return $e->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function pay(int $id, ?int $transaction_id = null): JSONResponse {
		return $this->wrap(function () use ($id, $transaction_id) {
			$this->perm->require('expenses.pay');
			$e = $this->mapper->find($id);
			if ($e->getStatus() !== 'approved') {
				throw new ApiException('Only approved expenses can be marked as paid', 409);
			}
			$this->requireReceipt($e);
			$before = $e->jsonSerialize();
			$e->setStatus('paid');
			$e->setPaidAt(time());
			$e->setTransactionId($transaction_id);
			$e = $this->mapper->update($e);
			$this->audit->diff('expense', $e->getId(), $before, $e->jsonSerialize());
			return $e->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$e = $this->mapper->find($id);
			$this->perm->assertRecordMutation($e->getPersonId(), $e->getSubmittedBy(), $e->getStatus(), 'expenses.decide');
			$this->mapper->delete($e);
			$this->audit->diff('expense', $id, null, ['_action' => 'deleted']);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function file(int $id): Response {
		try {
			$e = $this->mapper->find($id);
			$this->assertCanView($e);
			if ($e->getFileId() === null || $e->getFileOwner() === null) {
				throw new ApiException('No file present', 404);
			}
			$file = $this->files->get($e->getFileOwner(), $e->getFileId());
			$res = new StreamResponse($file->fopen('rb'));
			$res->addHeader('Content-Type', $file->getMimeType());
			$res->addHeader('Content-Disposition', "inline; filename*=UTF-8''" . rawurlencode($e->getFileName() ?? 'beleg'));
			$res->addHeader('X-Content-Type-Options', 'nosniff');
			$csp = new Http\EmptyContentSecurityPolicy();
			$csp->addAllowedFrameAncestorDomain("'self'");
			$res->setContentSecurityPolicy($csp);
			return $res;
		} catch (ApiException $ex) {
			return new JSONResponse(['error' => $ex->getMessage()], $ex->getStatus());
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			return new JSONResponse(['error' => 'Nicht gefunden'], 404);
		}
	}

	#[NoAdminRequired]
	public function uploadFile(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$e = $this->mapper->find($id);
			$this->perm->assertRecordMutation($e->getPersonId(), $e->getSubmittedBy(), $e->getStatus(), 'expenses.decide');
			ExpenseReceiptPolicy::requirePending($e->getStatus());
			$upload = $this->request->getUploadedFile('file');
			ExpenseReceiptPolicy::requireTransferred($upload);
			if (!is_array($upload) || empty($upload['tmp_name']) || !is_file($upload['tmp_name'])) {
				throw new ApiException('No file uploaded', 422);
			}
			$stored = $this->files->store('beleg', $this->perm->requireLoggedIn()->getUID(), $upload,
				['kategorie' => $e->getCategory() ?? ''] + $this->docVars($e->getPersonId(), $e->getEventId()));
			$before = $e->jsonSerialize();
			$e->setFileId($stored['file_id']);
			$e->setFileOwner($stored['file_owner']);
			$e->setFileName($stored['file_name']);
			$e = $this->mapper->update($e);
			$this->audit->diff('expense', $e->getId(), $before, $e->jsonSerialize());
			return $e->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function archive(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('expenses.decide');
			$e = $this->mapper->find($id);
			if (!in_array($e->getStatus(), ['approved', 'paid'], true)) {
				throw new ApiException('Only approved or paid expenses can be archived', 409);
			}
			$this->requireReceipt($e);
			$user = $this->perm->requireLoggedIn();
			$receipt = $this->files->get($e->getFileOwner(), $e->getFileId());
			$person = null;
			try { $person = $this->personMapper->find($e->getPersonId()); } catch (\Throwable) {}
			$personName = $person !== null ? trim($person->getFirstName() . ' ' . $person->getLastName()) : '#' . $e->getPersonId();
			$bookName = null;
			if ($e->getBookId() !== null) {
				try { $bookName = $this->bookMapper->find($e->getBookId())->getName(); } catch (\Throwable) {}
			}
			$title = 'Auslage #' . $e->getId() . ' — ' . $personName
				. ($e->getAmount() !== null ? ' — ' . number_format((float)$e->getAmount(), 2, ',', '.') . ' EUR' : '')
				. ($e->getExpenseDate() !== null ? ' — ' . $e->getExpenseDate() : '');
			$notes = ['Angaben'];
			if ($e->getCategory() !== null && $e->getCategory() !== '') {
				$notes[] = 'Kategorie: ' . $e->getCategory();
			}
			if ($bookName !== null) {
				$notes[] = 'Buch: ' . $bookName;
			}
			if ($e->getDescription() !== null && $e->getDescription() !== '') {
				$notes[] = 'Beschreibung: ' . $e->getDescription();
			}
			if ($e->getDecisionNote() !== null && $e->getDecisionNote() !== '') {
				$notes[] = 'Vermerk: ' . $e->getDecisionNote();
			}
			$notes[] = 'Genehmigt: ' . ($e->getDecidedBy() ?? '–') . ($e->getDecidedAt() !== null ? ', ' . date('d.m.Y', $e->getDecidedAt()) : '');
			if ($e->getPaidAt() !== null) {
				$notes[] = 'Ausgezahlt: ' . date('d.m.Y', $e->getPaidAt());
			}
			$pdf = $this->archive->build($title, $receipt, $e->getFileName() ?? 'beleg', $notes);
			$stored = $this->files->storeContent('belegarchiv', $user->getUID(), $pdf,
				'auslage-' . $e->getId() . '.pdf', $this->docVars($e->getPersonId(), $e->getEventId()));
			$before = $e->jsonSerialize();
			$e->setArchiveFileId($stored['file_id']);
			$e->setArchiveFileOwner($stored['file_owner']);
			$e->setArchiveFileName($stored['file_name']);
			$e->setArchivedAt(time());
			$e = $this->mapper->update($e);
			$this->audit->diff('expense', $e->getId(), $before, $e->jsonSerialize());
			return $e->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function archiveFile(int $id): Response {
		try {
			$e = $this->mapper->find($id);
			$this->assertCanView($e);
			if ($e->getArchiveFileId() === null || $e->getArchiveFileOwner() === null) {
				throw new ApiException('No archive PDF present', 404);
			}
			$file = $this->files->get($e->getArchiveFileOwner(), $e->getArchiveFileId());
			$res = new StreamResponse($file->fopen('rb'));
			$res->addHeader('Content-Type', 'application/pdf');
			$res->addHeader('Content-Disposition', "inline; filename*=UTF-8''" . rawurlencode($e->getArchiveFileName() ?? 'archiv.pdf'));
			$res->addHeader('X-Content-Type-Options', 'nosniff');
			return $res;
		} catch (ApiException $ex) {
			return new JSONResponse(['error' => $ex->getMessage()], $ex->getStatus());
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			return new JSONResponse(['error' => 'Nicht gefunden'], 404);
		}
	}

	#[NoAdminRequired]
	public function reopen(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('expenses.decide');
			$e = $this->mapper->find($id);
			if (!ExpenseReceiptPolicy::canReopen($e)) {
				throw new ApiException('Only approved or rejected expenses can be reopened', 409);
			}
			$before = $e->jsonSerialize();
			$e->setStatus('pending');
			$e->setDecidedBy(null);
			$e->setDecidedAt(null);
			$e->setDecisionNote(null);
			$e->setPaidAt(null);
			$e->setTransactionId(null);
			$e = $this->mapper->update($e);
			$this->audit->diff('expense', $e->getId(), $before, $e->jsonSerialize());
			return $e->jsonSerialize();
		});
	}

	private function requireReceipt(Expense $expense): void {
		ExpenseReceiptPolicy::requireReceipt($expense->getFileId(), $expense->getFileOwner());
		$this->files->get($expense->getFileOwner(), $expense->getFileId());
	}

	private function docVars(int $personId, ?int $eventId): array {
		return $this->files->personVars($this->personMapper, $personId)
			+ ['kategorie' => (string)($this->request->getParam('category') ?? ''),
				'veranstaltung' => $this->books->eventTitle($eventId) ?? ''];
	}

	private function assertCanView(Expense $e): void {
		$this->perm->assertRecordView($e->getPersonId(), 'expenses.readAll');
	}
}

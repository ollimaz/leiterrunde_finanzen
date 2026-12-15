<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCP\Files\File;

/**
 * Builds the archive PDF for an approved expense: title on top, the receipt
 * embedded (images directly, PDF receipts as scaled page templates), notes
 * below. Uses FPDF/FPDI — no external binaries required.
 */
class ExpenseArchiveService {
	/** Receipt placement box on the first page (mm). */
	private const BOX_W = 170.0;
	private const BOX_H = 150.0;
	private const BOX_X = 20.0;
	private const BOX_TOP = 40.0;

	/** Bound resource use when importing multi-page PDF receipts. */
	private const MAX_PAGES = 50;

	/** Bound image decode memory before embedding uploaded receipts. */
	private const MAX_IMAGE_PIXELS = 25000000;
	private const MAX_IMAGE_DIMENSION = 10000;

	/**
	 * @param string[] $noteLines pre-formatted UTF-8 lines printed below the receipt
	 * @return string PDF bytes
	 * @throws ApiException when the receipt format cannot be embedded
	 */
	public function build(string $title, File $receipt, string $fileName, array $noteLines): string {
		$ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
		if (in_array($ext, ['jpg', 'jpeg'], true)) {
			return $this->buildImagePdf($title, $receipt, 'jpg', $noteLines);
		}
		if ($ext === 'png') {
			return $this->buildImagePdf($title, $receipt, 'png', $noteLines);
		}
		if ($ext === 'pdf') {
			return $this->buildPdfReceiptPdf($title, $receipt, $noteLines);
		}
		throw new ApiException('This receipt format cannot be embedded in the archive PDF — convert it to JPG, PNG or PDF first', 422);
	}

	private function buildImagePdf(string $title, File $receipt, string $type, array $noteLines): string {
		$tmp = $this->spool($receipt, '.' . $type);
		try {
			$size = @getimagesize($tmp);
			if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
				throw new ApiException('The receipt image could not be read', 422);
			}
			if ($size[0] > self::MAX_IMAGE_DIMENSION || $size[1] > self::MAX_IMAGE_DIMENSION
				|| $size[0] * $size[1] > self::MAX_IMAGE_PIXELS) {
				throw new ApiException('The receipt image is too large — resize it before uploading', 422);
			}
			$pdf = $this->newPdf();
			$this->writeHeader($pdf, $title);
			[$w, $h] = $this->fit((float)$size[0], (float)$size[1], self::BOX_W, self::BOX_H);
			$x = self::BOX_X + (self::BOX_W - $w) / 2;
			$pdf->Image($tmp, $x, self::BOX_TOP, $w, $h, $type);
			$this->writeNotes($pdf, $noteLines, self::BOX_TOP + self::BOX_H + 8);
			return $pdf->Output('S');
		} finally {
			@unlink($tmp);
		}
	}

	private function buildPdfReceiptPdf(string $title, File $receipt, array $noteLines): string {
		$tmp = $this->spool($receipt, '.pdf');
		try {
			$pdf = $this->newPdf();
			$this->writeHeader($pdf, $title);
			try {
				$pageCount = $pdf->setSourceFile($tmp);
			} catch (\Throwable) {
				throw new ApiException('The receipt PDF could not be read', 422);
			}
			if ($pageCount > self::MAX_PAGES) {
				throw new ApiException('The receipt PDF has too many pages', 422);
			}
			$tpl = $pdf->importPage(1);
			$size = $pdf->getTemplateSize($tpl);
			if ($size['width'] <= 0 || $size['height'] <= 0) {
				throw new ApiException('The receipt PDF could not be read', 422);
			}
			[$w, $h] = $this->fit((float)$size['width'], (float)$size['height'], self::BOX_W, self::BOX_H);
			$x = self::BOX_X + (self::BOX_W - $w) / 2;
			$pdf->useTemplate($tpl, $x, self::BOX_TOP, $w, $h);
			$this->writeNotes($pdf, $noteLines, self::BOX_TOP + self::BOX_H + 8);
			for ($i = 2; $i <= $pageCount; $i++) {
				$tpl = $pdf->importPage($i);
				$size = $pdf->getTemplateSize($tpl);
				$pdf->AddPage($size['width'] > $size['height'] ? 'L' : 'P', [$size['width'], $size['height']]);
				$pdf->useTemplate($tpl, 0, 0, $size['width'], $size['height']);
			}
			return $pdf->Output('S');
		} finally {
			@unlink($tmp);
		}
	}

	private function newPdf(): \setasign\Fpdi\Fpdi {
		$pdf = new \setasign\Fpdi\Fpdi('P', 'mm', 'A4');
		$pdf->AddPage();
		$pdf->SetAutoPageBreak(false);
		return $pdf;
	}

	private function writeHeader(\setasign\Fpdi\Fpdi $pdf, string $title): void {
		$pdf->SetFont('Helvetica', 'B', 16);
		$pdf->SetXY(self::BOX_X, 14);
		$pdf->MultiCell(self::BOX_W, 8, self::enc($title), 0, 'L');
		$pdf->SetDrawColor(180, 180, 180);
		$pdf->Line(self::BOX_X, 34, self::BOX_X + self::BOX_W, 34);
	}

	private function writeNotes(\setasign\Fpdi\Fpdi $pdf, array $noteLines, float $top): void {
		$pdf->SetXY(self::BOX_X, $top);
		$pdf->SetFont('Helvetica', '', 10);
		foreach ($noteLines as $i => $line) {
			if ($i === 0) {
				$pdf->SetFont('Helvetica', 'B', 11);
				$pdf->MultiCell(self::BOX_W, 6, self::enc($line), 0, 'L');
				$pdf->SetFont('Helvetica', '', 10);
			} else {
				$pdf->MultiCell(self::BOX_W, 5, self::enc($line), 0, 'L');
			}
		}
	}

	/** @return array{0:float,1:float} width/height fitted into the box, aspect preserved */
	private function fit(float $w, float $h, float $maxW, float $maxH): array {
		$scale = min($maxW / $w, $maxH / $h, 1.0);
		return [$w * $scale, $h * $scale];
	}

	/** Copy the receipt into a temp file — FPDF/FPDI need seekable local paths. */
	private function spool(File $file, string $suffix): string {
		$tmp = (string)tempnam(sys_get_temp_dir(), 'lra');
		if ($suffix !== '') {
			$renamed = $tmp . $suffix;
			if (!@rename($tmp, $renamed)) {
				@unlink($tmp);
				throw new ApiException('Temporary file could not be created', 500);
			}
			$tmp = $renamed;
		}
		$in = $file->fopen('rb');
		$out = @fopen($tmp, 'wb');
		if ($in === false || $out === false) {
			@unlink($tmp);
			throw new ApiException('The receipt file could not be read', 500);
		}
		stream_copy_to_stream($in, $out);
		fclose($in);
		fclose($out);
		return $tmp;
	}

	/** FPDF core fonts are cp1252 — transliterate UTF-8 down. */
	private static function enc(string $s): string {
		$out = @iconv('UTF-8', 'windows-1252//TRANSLIT', $s);
		return $out !== false ? $out : (string)preg_replace('/[^\x20-\x7E]/', '?', $s);
	}
}

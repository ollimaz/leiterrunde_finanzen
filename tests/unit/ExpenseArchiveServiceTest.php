<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeFinanzen\Service\ExpenseArchiveService;
use OCP\Files\File;
use PHPUnit\Framework\TestCase;

class ExpenseArchiveServiceTest extends TestCase {
	private function fileOf(string $path): File {
		return new class($path) implements File {
			public function __construct(private string $path) {
			}
			public function fopen($mode) {
				return fopen($this->path, $mode);
			}
		};
	}

	private function pngReceipt(): string {
		$im = imagecreatetruecolor(400, 250);
		$bg = imagecolorallocate($im, 240, 240, 240);
		imagefill($im, 0, 0, $bg);
		$fg = imagecolorallocate($im, 20, 20, 20);
		imagestring($im, 5, 20, 100, 'RECEIPT TEST 12,50 EUR', $fg);
		$tmp = (string)tempnam(sys_get_temp_dir(), 'lrt') . '.png';
		imagepng($im, $tmp);
		return $tmp;
	}

	private function pdfReceipt(): string {
		// Minimal one-page PDF produced by FPDF itself.
		$pdf = new \FPDF();
		$pdf->AddPage();
		$pdf->SetFont('Helvetica', '', 12);
		$pdf->Text(20, 40, 'Receipt PDF content');
		$tmp = (string)tempnam(sys_get_temp_dir(), 'lrt') . '.pdf';
		file_put_contents($tmp, $pdf->Output('S'));
		return $tmp;
	}

	public function testImageReceiptProducesPdf(): void {
		$png = $this->pngReceipt();
		try {
			$out = (new ExpenseArchiveService())->build(
				'Auslage #1 — Max Muster — 12,50 EUR — 2026-12-01',
				$this->fileOf($png), 'beleg.png', ['Angaben', 'Kategorie: Verpflegung', 'Beschreibung: äöü Test']);
			$this->assertStringStartsWith('%PDF', $out);
			$this->assertStringContainsString('endstream', $out);
			$this->assertGreaterThan(1000, strlen($out));
		} finally {
			@unlink($png);
		}
	}

	public function testPdfReceiptIsEmbeddedAsTemplate(): void {
		$src = $this->pdfReceipt();
		try {
			$out = (new ExpenseArchiveService())->build(
				'Auslage #2', $this->fileOf($src), 'beleg.pdf', ['Angaben']);
			$this->assertStringStartsWith('%PDF', $out);
			$this->assertGreaterThan(strlen((string)file_get_contents($src)), strlen($out));
		} finally {
			@unlink($src);
		}
	}

	public function testUnsupportedFormatRejected(): void {
		$png = $this->pngReceipt();
		try {
			$this->expectException(ApiException::class);
			(new ExpenseArchiveService())->build('t', $this->fileOf($png), 'beleg.heic', []);
		} finally {
			@unlink($png);
		}
	}

	public function testOversizedImageRejected(): void {
		$chunk = static function (string $type, string $data): string {
			return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
		};
		$png = "\x89PNG\r\n\x1a\n"
			. $chunk('IHDR', pack('NNCCCCC', 20000, 20000, 8, 2, 0, 0, 0))
			. $chunk('IEND', '');
		$tmp = (string)tempnam(sys_get_temp_dir(), 'lrt') . '.png';
		file_put_contents($tmp, $png);
		try {
			$this->expectException(ApiException::class);
			$this->expectExceptionMessage('too large');
			(new ExpenseArchiveService())->build('t', $this->fileOf($tmp), 'beleg.png', []);
		} finally {
			@unlink($tmp);
		}
	}

	public function testBrokenImageRejected(): void {
		$tmp = (string)tempnam(sys_get_temp_dir(), 'lrt') . '.png';
		file_put_contents($tmp, 'not an image');
		try {
			$this->expectException(ApiException::class);
			(new ExpenseArchiveService())->build('t', $this->fileOf($tmp), 'beleg.png', []);
		} finally {
			@unlink($tmp);
		}
	}
}

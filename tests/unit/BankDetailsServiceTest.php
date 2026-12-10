<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeFinanzen\Service\BankDetailsService;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

class BankDetailsServiceTest extends TestCase {
	private function service(): BankDetailsService {
		// XOR-free deterministic fake: tests must not depend on a real secret,
		// but roundtrips must preserve data and detect tampering structure.
		$crypto = new class implements ICrypto {
			public function calculateHMAC(string $message, string $password = ''): string {
				return hash_hmac('sha256', $message, $password);
			}
			public function encrypt(string $plaintext, string $password = ''): string {
				return base64_encode($plaintext) . '|' . hash_hmac('sha256', $plaintext, $password ?: 'secret');
			}
			public function decrypt(string $authenticatedCiphertext, string $password = ''): string {
				[$data, $mac] = explode('|', $authenticatedCiphertext) + ['', ''];
				$plain = (string)base64_decode($data, true);
				if (!hash_equals(hash_hmac('sha256', $plain, $password ?: 'secret'), $mac)) {
					throw new \Exception('HMAC mismatch');
				}
				return $plain;
			}
		};
		return new BankDetailsService($crypto);
	}

	public function testValidIbanPassesChecksum(): void {
		$this->assertTrue(BankDetailsService::isValidIban('DE89370400440532013000'));
		$this->assertTrue(BankDetailsService::isValidIban('DE89 3704 0044 0532 0130 00'));
	}

	public function testInvalidIbanFailsChecksum(): void {
		$this->assertFalse(BankDetailsService::isValidIban('DE89370400440532013001'));
		$this->assertFalse(BankDetailsService::isValidIban('XX00'));
		$this->assertFalse(BankDetailsService::isValidIban(''));
		$this->assertFalse(BankDetailsService::isValidIban('DE89 3704 0044 0532 0130 00 00 00 00 00 00 00 00 00'));
	}

	public function testValidationRejectsBadIban(): void {
		$this->expectException(ApiException::class);
		$this->service()->validate('DE00370400440532013000', null, null);
	}

	public function testValidationNormalizesAndKeepsHolder(): void {
		[$iban, $bic, $holder] = $this->service()->validate('de89 3704 0044 0532 0130 00', 'coBadeffxxx', '  Max Muster  ');
		$this->assertSame('DE89370400440532013000', $iban);
		$this->assertSame('COBADEFFXXX', $bic);
		$this->assertSame('Max Muster', $holder);
	}

	public function testEmptyBicAndHolderBecomeNull(): void {
		[, $bic, $holder] = $this->service()->validate('DE89370400440532013000', '', '');
		$this->assertNull($bic);
		$this->assertNull($holder);
	}

	public function testInvalidBicRejected(): void {
		$this->expectException(ApiException::class);
		$this->service()->validate('DE89370400440532013000', 'not-a-bic!', null);
	}

	public function testMaskHidesMiddleKeepsLast4(): void {
		$masked = BankDetailsService::maskIban('DE89370400440532013000');
		$compact = str_replace(' ', '', $masked);
		$this->assertStringStartsWith('DE89', $compact);
		$this->assertStringEndsWith('3000', $compact);
		$this->assertSame(mb_strlen('DE89370400440532013000'), mb_strlen($compact));
		$this->assertStringNotContainsString('3704', $compact);
		$this->assertStringNotContainsString('0532', $compact);
	}

	public function testCryptoRoundtrip(): void {
		$svc = $this->service();
		$enc = $svc->encryptData('DE89370400440532013000', 'COBADEFFXXX', 'Max Muster');
		$this->assertStringNotContainsString('DE89370400440532013000', $enc);
		$data = $svc->decryptData($enc);
		$this->assertSame('DE89370400440532013000', $data['iban']);
		$this->assertSame('COBADEFFXXX', $data['bic']);
		$this->assertSame('Max Muster', $data['holder']);
	}

	public function testTamperedCiphertextRejected(): void {
		$svc = $this->service();
		$this->expectException(ApiException::class);
		$svc->decryptData(base64_encode('{"iban":"DE89370400440532013000"}') . '|deadbeef');
	}
}

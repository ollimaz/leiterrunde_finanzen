<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCP\Security\ICrypto;

/**
 * IBAN validation/normalization/masking plus encrypted persistence of a
 * person's bank details. Encryption uses the platform primitive (ICrypto,
 * authenticated encryption keyed by the instance secret in config.php), so a
 * database dump alone does not expose account data.
 */
class BankDetailsService {
	public function __construct(private ICrypto $crypto) {
	}

	/** Strip whitespace/separators and uppercase; null-safe. */
	public static function normalizeIban(string $iban): string {
		return strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $iban));
	}

	/** ISO-13616 mod-97 checksum validation. */
	public static function isValidIban(string $iban): bool {
		$iban = self::normalizeIban($iban);
		if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban)) {
			return false;
		}
		$rearranged = substr($iban, 4) . substr($iban, 0, 4);
		$numeric = '';
		foreach (str_split($rearranged) as $ch) {
			$numeric .= ctype_digit($ch) ? $ch : (string)(ord($ch) - 55);
		}
		$remainder = 0;
		foreach (str_split($numeric) as $digit) {
			$remainder = ($remainder * 10 + (int)$digit) % 97;
		}
		return $remainder === 1;
	}

	public static function isValidBic(string $bic): bool {
		return $bic === '' || (bool)preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', strtoupper($bic));
	}

	/** Grouped display form, e.g. "DE12 3456 7890 1234 5678 90". */
	public static function formatIban(string $iban): string {
		return self::group4(self::normalizeIban($iban));
	}

	/** chunk_split is byte-based and would split multibyte mask characters — group multibyte-safe. */
	private static function group4(string $s): string {
		preg_match_all('/.{1,4}/us', $s, $m);
		return implode(' ', $m[0]);
	}

	/** Masked display: first group and last 4 digits visible, everything else hidden. */
	public static function maskIban(string $iban): string {
		$iban = self::normalizeIban($iban);
		$len = strlen($iban);
		$out = '';
		for ($i = 0; $i < $len; $i++) {
			$visible = $i < 4 || $i >= $len - 4;
			$out .= $visible ? $iban[$i] : '•';
			if (($i + 1) % 4 === 0 && $i + 1 < $len) {
				$out .= ' ';
			}
		}
		return $out;
	}

	/**
	 * Validate and normalize the trio. Returns [iban, bic, holder].
	 * @throws ApiException on invalid input
	 */
	public function validate(string $iban, ?string $bic, ?string $holder): array {
		$iban = self::normalizeIban($iban);
		if (!self::isValidIban($iban)) {
			throw new ApiException('The IBAN is not valid (checksum mismatch)', 422);
		}
		$bic = strtoupper(trim((string)$bic));
		if (!self::isValidBic($bic)) {
			throw new ApiException('The BIC is not valid', 422);
		}
		$holder = trim((string)$holder);
		if (mb_strlen($holder) > 200) {
			throw new ApiException('Account holder name is too long', 422);
		}
		return [$iban, $bic !== '' ? $bic : null, $holder !== '' ? $holder : null];
	}

	public function encryptData(string $iban, ?string $bic, ?string $holder): string {
		return $this->crypto->encrypt((string)json_encode(['iban' => $iban, 'bic' => $bic, 'holder' => $holder]));
	}

	/** @return array{iban:string,bic:?string,holder:?string} */
	public function decryptData(string $ciphertext): array {
		try {
			$plain = $this->crypto->decrypt($ciphertext);
		} catch (\Throwable) {
			throw new ApiException('Bank details could not be decrypted', 500);
		}
		$data = json_decode($plain, true);
		if (!is_array($data) || !isset($data['iban'])) {
			throw new ApiException('Bank details are corrupted', 500);
		}
		return ['iban' => (string)$data['iban'], 'bic' => $data['bic'] ?? null, 'holder' => $data['holder'] ?? null];
	}
}

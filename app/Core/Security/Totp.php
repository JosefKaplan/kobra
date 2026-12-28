<?php declare(strict_types=1);

namespace App\Core\Security;

use Nette\Utils\Strings;

/** Time-based one-time codes of authenticator apps (RFC 6238 with the defaults every app supports: SHA-1, 6 digits, 30 s). */
final class Totp
{
	private const int PERIOD = 30;
	private const int DIGITS = 6;
	/** Steps accepted before and after the current one: the phone's clock may be off and typing takes a while. */
	private const int WINDOW = 1;
	private const string BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
	/** 128 bits, the least RFC 4226 allows. */
	private const int MIN_SECRET_LENGTH = 26;

	public static function generateSecret(): string
	{
		return self::randomBase32(32);
	}

	/** @param int<1, max> $length */
	public static function randomBase32(int $length): string
	{
		$result = '';
		while (strlen($result) < $length) {
			$result .= self::BASE32[random_int(0, 31)];
		}

		return $result;
	}

	public static function isValidSecret(#[\SensitiveParameter] string $secret): bool
	{
		return strlen($secret) >= self::MIN_SECRET_LENGTH && strspn($secret, self::BASE32) === strlen($secret);
	}

	/**
	 * The time step the code belongs to, or null when it is wrong. Steps up to $lastUsedStep are refused, so a code
	 * works only once.
	 */
	public static function matchStep(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, ?int $lastUsedStep = null, ?int $time = null): ?int
	{
		$currentStep = intdiv($time ?? time(), self::PERIOD);
		for ($step = $currentStep - self::WINDOW; $step <= $currentStep + self::WINDOW; $step++) {
			if (($lastUsedStep === null || $step > $lastUsedStep) && hash_equals(self::codeAt($secret, $step), $code)) {
				return $step;
			}
		}

		return null;
	}

	/** The link an authenticator app reads from the QR code; the issuer and the username are what it shows. */
	public static function uri(#[\SensitiveParameter] string $secret, string $issuer, string $username): string
	{
		// with these limits the link always fits into the QR code (213 bytes)
		$issuer = self::encodeLabel($issuer, 50);
		$username = self::encodeLabel($username, 45);

		return "otpauth://totp/$issuer:$username?secret=$secret&issuer=$issuer";
	}

	private static function encodeLabel(string $text, int $maxLength): string
	{
		$text = Strings::toAscii($text);
		while (strlen(rawurlencode($text)) > $maxLength) {
			$text = substr($text, 0, -1);
		}

		return rawurlencode($text);
	}

	private static function codeAt(#[\SensitiveParameter] string $secret, int $step): string
	{
		$hash = hash_hmac('sha1', pack('J', $step), self::decodeBase32($secret), binary: true);
		$offset = ord($hash[19]) & 0x0F;
		$number = unpack('N', $hash, $offset)[1] & 0x7FFFFFFF;

		return str_pad((string) ($number % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
	}

	private static function decodeBase32(#[\SensitiveParameter] string $text): string
	{
		$bits = '';
		foreach (str_split($text) as $char) {
			$bits .= sprintf('%05b', strpos(self::BASE32, $char));
		}

		$bytes = '';
		foreach (str_split($bits, 8) as $byte) {
			if (strlen($byte) === 8) {
				$bytes .= chr((int) bindec($byte));
			}
		}

		return $bytes;
	}
}

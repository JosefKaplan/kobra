<?php declare(strict_types=1);

namespace App\Core\Security;

use App\Entity\User;
use App\Helpers\FormHelper;
use App\Models\LoginLogManager;
use App\Models\UserManager;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Nette\Security\AuthenticationException;

/**
 * The second step of every login: a code from an authenticator app, or one of the recovery codes. The user's row is
 * locked meanwhile, so of two parallel requests with the same code only one passes and none slips past the limit.
 * The secret is encrypted in the database; the root admin's is in the config.
 */
final readonly class TwoFactor
{
	private const string CIPHER = 'aes-256-gcm';
	private const int NONCE_LENGTH = 12;
	private const int TAG_LENGTH = 16;
	private const int MIN_KEY_LENGTH = 32;
	private const int RECOVERY_CODES = 8;
	private const int RECOVERY_CODE_LENGTH = 16;

	public function __construct(
		#[\SensitiveParameter]
		private string                 $encryptionKey,
		private EntityManagerInterface $em,
		private UserManager            $userManager,
		private LoginLogManager        $loginLogManager,
		private RootAdmin              $rootAdmin,
	) {
	}

	/**
	 * Called once the password is right: a mistake in the config is a login error, not an exception that would take
	 * down the public site too.
	 *
	 * @throws AuthenticationException
	 */
	public function checkConfiguration(User $user): void
	{
		if ($this->userManager->isRootAdmin($user)) {
			if (!$this->rootAdmin->hasTotpSecret()) {
				throw new AuthenticationException(FormHelper::ERR_ROOT_ADMIN_TOTP);
			}
		} elseif (strlen($this->encryptionKey) < self::MIN_KEY_LENGTH) {
			throw new AuthenticationException(FormHelper::ERR_TOTP_KEY);
		}
	}

	/**
	 * Saves the secret once a code proves it is in the user's app. A wrong code isn't logged: the secret is on the
	 * screen, so nobody is guessing anything.
	 *
	 * @return list<string> recovery codes, readable only now
	 * @throws AuthenticationException
	 */
	public function enrol(int $userId, string $fingerprint, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code): array
	{
		$recoveryCodes = [];
		for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
			$recoveryCodes[] = Totp::randomBase32(self::RECOVERY_CODE_LENGTH);
		}

		$this->withLockedUser($userId, $fingerprint, function (User $user) use ($secret, $code, $recoveryCodes): ?string {
			if ($this->userManager->hasTwoFactor($user)) {
				return FormHelper::ERR_LOGIN_EXPIRED;
			}
			$step = Totp::matchStep($secret, self::normalizeCode($code));
			if ($step === null) {
				return FormHelper::ERR_CODE_INVALID;
			}

			$user->setTotpSecret($this->encrypt($secret))
				->setTotpLastStep($step)
				->setTotpRecoveryCodes(array_map(self::hashRecoveryCode(...), $recoveryCodes));
			$this->loginLogManager->logAttempt($user->getUsername(), true, isCode: true);

			return null;
		});

		return array_map(fn (string $code): string => implode('-', str_split($code, 4)), $recoveryCodes);
	}

	/** @throws AuthenticationException */
	public function verify(int $userId, string $fingerprint, #[\SensitiveParameter] string $code): void
	{
		$this->withLockedUser($userId, $fingerprint, function (User $user) use ($code): ?string {
			if (!$this->userManager->hasTwoFactor($user)) {
				return FormHelper::ERR_LOGIN_EXPIRED;
			}
			if ($this->loginLogManager->isLockedOut()) {
				return sprintf(FormHelper::ERR_LOCKED_OUT, LoginLogManager::LOCKOUT_MINUTES);
			}
			if ($this->loginLogManager->isAccountLockedOut($user->getUsername())) {
				return sprintf(FormHelper::ERR_LOCKED_OUT, LoginLogManager::ACCOUNT_LOCKOUT_MINUTES);
			}

			$secret = $this->userManager->isRootAdmin($user)
				? $this->rootAdmin->totpSecret
				: $this->decrypt((string) $user->getTotpSecret());
			if ($secret === null) {
				return FormHelper::ERR_TOTP_KEY;
			}

			$isValid = $this->useCode($user, $secret, self::normalizeCode($code));
			$this->loginLogManager->logAttempt($user->getUsername(), $isValid, isCode: true);

			return $isValid ? null : FormHelper::ERR_CODE_INVALID;
		});
	}

	private function useCode(User $user, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code): bool
	{
		$step = Totp::matchStep($secret, $code, $user->getTotpLastStep());
		if ($step !== null) {
			$user->setTotpLastStep($step);
			return true;
		}

		$unused = array_values(array_diff($user->getTotpRecoveryCodes(), [self::hashRecoveryCode($code)]));
		if (count($unused) === count($user->getTotpRecoveryCodes())) {
			return false;
		}
		$user->setTotpRecoveryCodes($unused);

		return true;
	}

	/**
	 * @param callable(User): ?string $check returns an error message; throwing would roll back the logged failure
	 * @throws AuthenticationException
	 */
	private function withLockedUser(int $userId, string $fingerprint, callable $check): void
	{
		$error = $this->em->wrapInTransaction(function () use ($userId, $fingerprint, $check): ?string {
			$user = $this->em->find(User::class, $userId, LockMode::PESSIMISTIC_WRITE);

			return $user !== null && $this->userManager->canLogIn($user, $fingerprint)
				? $check($user)
				: FormHelper::ERR_LOGIN_EXPIRED;
		});

		if ($error !== null) {
			throw new AuthenticationException($error);
		}
	}

	/** Apps show "123 456" and recovery codes have dashes. */
	private static function normalizeCode(#[\SensitiveParameter] string $code): string
	{
		return strtoupper((string) preg_replace('~[^0-9a-z]~i', '', $code));
	}

	/** A plain hash is enough: the codes are random, 80 bits each. */
	private static function hashRecoveryCode(#[\SensitiveParameter] string $code): string
	{
		return hash('sha256', $code);
	}

	private function encrypt(#[\SensitiveParameter] string $secret): string
	{
		$nonce = random_bytes(self::NONCE_LENGTH);
		$encrypted = openssl_encrypt($secret, self::CIPHER, $this->cipherKey(), OPENSSL_RAW_DATA, $nonce, $tag, '', self::TAG_LENGTH);
		if ($encrypted === false) {
			throw new \RuntimeException('Encrypting the TOTP secret failed.');
		}

		return base64_encode($nonce . $tag . $encrypted);
	}

	/** Null when the key in the config isn't the one the secret was encrypted with. */
	private function decrypt(#[\SensitiveParameter] string $stored): ?string
	{
		$data = (string) base64_decode($stored, true);
		$secret = openssl_decrypt(
			substr($data, self::NONCE_LENGTH + self::TAG_LENGTH),
			self::CIPHER,
			$this->cipherKey(),
			OPENSSL_RAW_DATA,
			substr($data, 0, self::NONCE_LENGTH),
			substr($data, self::NONCE_LENGTH, self::TAG_LENGTH),
		);

		return $secret === false ? null : $secret;
	}

	private function cipherKey(): string
	{
		return hash('sha256', $this->encryptionKey, binary: true);
	}
}

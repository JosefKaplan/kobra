<?php declare(strict_types=1);

namespace App\Core\Security;

use InvalidArgumentException;

/**
 * The root admin from `parameters.rootAdmin` (config/local.neon, not in git): always an active admin, and the password
 * is checked only against the hash there, so access can be recovered by editing that file. Nobody can change this account
 * in the admin. Not configured = empty username.
 */
final readonly class RootAdmin
{
	public function __construct(
		public string $username,
		public string $email,
		#[\SensitiveParameter]
		public string $passwordHash,
		#[\SensitiveParameter]
		public string $totpSecret = '',
	) {
		if ($username !== '' && ($email === '' || password_get_info($passwordHash)['algo'] === null)) {
			throw new InvalidArgumentException('parameters.rootAdmin needs an email and a passwordHash (bin/console app:hash-password) next to the username.');
		}
	}

	/** Without a valid one the root admin can't log in (TwoFactor::checkConfiguration()). */
	public function hasTotpSecret(): bool
	{
		return Totp::isValidSecret($this->totpSecret);
	}

	/**
	 * For the users row only, whose username UserManager::syncRootAdmin() copies from here. Input typed by someone
	 * goes through UserManager::namesRootAdmin(), which compares like the database ("ádmin" = "admin").
	 */
	public function isUsername(string $username): bool
	{
		return $this->username !== '' && mb_strtolower($username) === mb_strtolower($this->username);
	}
}

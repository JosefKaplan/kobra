<?php declare(strict_types=1);

namespace App\Core\Security;

use App\Entity\User;
use App\Helpers\FormHelper;
use App\Models\LoginLogManager;
use App\Models\UserManager;
use Nette\Security\AuthenticationException;
use Nette\Security\Authenticator as NetteAuthenticator;
use Nette\Security\IdentityHandler;
use Nette\Security\IIdentity;
use Nette\Security\Passwords;
use Nette\Security\SimpleIdentity;

readonly class Authenticator implements NetteAuthenticator, IdentityHandler
{
	/** How long a login lasts without activity; the session section keeps the one chosen at login for createIdentity()'s re-login. */
	public const string EXPIRATION_DEFAULT = '1 hour';
	public const string EXPIRATION_REMEMBER = '14 days';
	public const string SESSION_SECTION = 'login';

	/** A hash of a random password nobody knows: an unknown username is checked against it, so it takes as long as a wrong password. */
	private const string TIMING_HASH = '$2y$12$6waJWpo2BdClCX3kfrxIVebVz7LGY7BhZ4s0Z5clDgwVKYwHoBPm2';

	public function __construct(
		private UserManager     $userManager,
		private LoginLogManager $loginLogManager,
		private Passwords       $passwords,
		private RootAdmin       $rootAdmin,
	) {
	}

	/** Nette's User::login($name, $password) would skip the second step, so it must never work. */
	public function authenticate(string $username, #[\SensitiveParameter] string $password): never
	{
		throw new \LogicException('A password alone does not log anyone in: use verifyPassword(), TwoFactor and User::login($identity).');
	}

	/**
	 * The first step of a login; AuthPresenter goes on with the code (TwoFactor).
	 *
	 * @throws AuthenticationException
	 */
	public function verifyPassword(string $username, #[\SensitiveParameter] string $password): User
	{
		$fail = function (string $message) use ($username): never {
			$this->loginLogManager->logAttempt($username, false);
			throw new AuthenticationException($message);
		};

		// not logged: a refused attempt would count as another failure and keep prolonging the lockout
		if ($this->loginLogManager->isLockedOut()) {
			throw new AuthenticationException(sprintf(FormHelper::ERR_LOCKED_OUT, LoginLogManager::LOCKOUT_MINUTES));
		}

		if ($this->userManager->namesRootAdmin($username)) {
			// the root admin's password is the hash in the config; their users row holds none
			if (!$this->passwords->verify($password, $this->rootAdmin->passwordHash)) {
				$fail(FormHelper::ERR_LOGIN_INVALID);
			}
			$user = $this->userManager->syncRootAdmin() ?? $fail(FormHelper::ERR_ROOT_ADMIN_EMAIL_TAKEN);
		} else {
			$user = $this->userManager->findByUsername($username);
			// one message for an unknown name and a wrong password: the form doesn't tell which usernames exist
			$passwordOk = $this->passwords->verify($password, $user?->getPassword() ?? self::TIMING_HASH);
			if ($user === null || !$passwordOk) {
				$fail(FormHelper::ERR_LOGIN_INVALID);
			}
			// only told to someone who knows the password
			if (!$user->isApproved()) {
				$fail(FormHelper::ERR_LOGIN_PENDING);
			}
			if (!$user->isActive()) {
				$fail(FormHelper::ERR_LOGIN_INACTIVE);
			}
		}

		// also without a code after it: that is how a leaked password shows
		$this->loginLogManager->logAttempt($username, true);

		return $user;
	}

	public function sleepIdentity(IIdentity $identity): IIdentity
	{
		return $identity;
	}

	/**
	 * Re-reads the account on every request: a deleted, deactivated or demoted user loses access at once, and so does
	 * every session opened with a password or a two-factor secret changed since, not when the session runs out (up to 14 days with
	 * "stay logged in"). Null logs them out.
	 */
	public function wakeupIdentity(IIdentity $identity): ?IIdentity
	{
		$user = $this->userManager->getById((int) $identity->getId());

		return $user !== null
			&& $this->userManager->hasTwoFactor($user)
			&& $this->userManager->canLogIn($user, $identity->getData()['credentialsFingerprint'] ?? '')
				? $this->createIdentity($user)
				: null;
	}

	/** Only for someone who passed both steps, or changed their own password: they stay logged in with a fresh identity. */
	public function createIdentity(User $user): SimpleIdentity
	{
		return new SimpleIdentity(
			$user->getId(),
			$user->getRole(),
			[
				'username' => $user->getUsername(),
				'name' => $user->getFirstName() . ' ' . $user->getLastName(),
				'credentialsFingerprint' => $this->userManager->getCredentialsFingerprint($user),
			],
		);
	}
}

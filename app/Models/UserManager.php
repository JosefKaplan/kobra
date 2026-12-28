<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Security\RootAdmin;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Nette\Security\Passwords;

class UserManager
{
	/** The root admin row's password column: password_verify() never matches it, the real hash stays in the config. */
	private const string NO_PASSWORD = '!';

	public function __construct(
		private readonly EntityManagerInterface $em,
		private readonly Passwords $passwords,
		private readonly RootAdmin $rootAdmin,
	) {
	}

	/** A registration request: it can't log in until an admin approves it (approve()). */
	public function register(string $username, string $firstName, string $lastName, string $email, string $phone, string $password): User
	{
		$user = $this->newUser($username, $firstName, $lastName, $email, $phone, $password);
		$this->em->persist($user);
		$this->em->flush();

		return $user;
	}

	/** An account an admin adds directly is approved by that admin. */
	public function create(string $username, string $firstName, string $lastName, string $email, string $phone, string $password, string $role, bool $isActive, ?User $createdBy): User
	{
		$user = $this->newUser($username, $firstName, $lastName, $email, $phone, $password)
			->setRole($role)
			->setIsActive($isActive)
			->approve($createdBy);
		$this->em->persist($user);
		$this->em->flush();

		return $user;
	}

	public function approve(User $user, string $role, ?User $approvedBy): void
	{
		$user->setRole($role)->approve($approvedBy);
		$this->em->flush();
	}

	/** @return list<User> registration requests, oldest first */
	public function findPending(): array
	{
		return $this->em->getRepository(User::class)->findBy(['approvedDate' => null], ['id' => 'ASC']);
	}

	public function countPending(): int
	{
		return $this->em->getRepository(User::class)->count(['approvedDate' => null]);
	}

	/**
	 * The root admin's own users row, created on their first login and put back on every one: an active, approved admin
	 * whose password column matches nothing (a renamed or rotated root admin leaves no usable old password behind).
	 * The row exists because the audit columns (created_by…) refer to users. A root admin renamed in the config keeps
	 * their row, found by the e-mail. Null when another account has the root admin's e-mail: flushing would hit the unique key.
	 */
	public function syncRootAdmin(): ?User
	{
		$sameEmail = $this->em->getRepository(User::class)->findOneBy(['email' => $this->rootAdmin->email]);
		$renamedRootAdmin = $sameEmail?->getPassword() === self::NO_PASSWORD ? $sameEmail : null;
		$user = $this->findByUsername($this->rootAdmin->username)
			?? $renamedRootAdmin
			?? (new User())->setFirstName('Hlavní')->setLastName('administrátor')->setPhone('');
		if ($sameEmail !== null && $sameEmail !== $user) {
			return null;
		}

		$user->setUsername($this->rootAdmin->username)
			->setEmail($this->rootAdmin->email)
			->setPassword(self::NO_PASSWORD)
			->setTotpSecret(null)
			->setTotpRecoveryCodes(null)
			->setRole('admin')
			->setIsActive(true);
		if (!$user->isApproved()) {
			$user->approve(null);
		}
		$this->em->persist($user);
		$this->em->flush();

		return $user;
	}

	/**
	 * The root admin's username and e-mail belong to nobody else, even before their first login creates the row:
	 * syncRootAdmin() takes over the row with that username, so a user renamed to it would become the root admin.
	 */
	public function isTakenByRootAdmin(string $username, string $email): bool
	{
		return $this->namesRootAdmin($username)
			|| ($this->rootAdmin->email !== '' && $this->isSameForDatabase($email, $this->rootAdmin->email));
	}

	/** Also "ADMIN", "ádmin" or "ａdmin" for "admin": the database finds the same row for any of them. */
	public function namesRootAdmin(string $username): bool
	{
		return $this->rootAdmin->username !== '' && $this->isSameForDatabase($username, $this->rootAdmin->username);
	}

	/** The row syncRootAdmin() keeps: its username is the config's, so no database round trip (the grid asks per row). */
	public function isRootAdmin(User $user): bool
	{
		return $this->rootAdmin->isUsername($user->getUsername());
	}

	public function hasTwoFactor(User $user): bool
	{
		return $this->isRootAdmin($user) ? $this->rootAdmin->hasTotpSecret() : $user->getTotpSecret() !== null;
	}

	/** The user sets two-factor login up again at the next login; whoever is logged in to the account is logged out. */
	public function resetTwoFactor(User $user): void
	{
		$user->setTotpSecret(null)->setTotpLastStep(null)->setTotpRecoveryCodes(null);
		$this->em->flush();
	}

	/**
	 * Changes with the password and with the two-factor secret, which ends every session and every half-done login
	 * that started with the old ones. A hash, because the originals have no business in session files.
	 */
	public function getCredentialsFingerprint(User $user): string
	{
		return hash('sha256', $this->isRootAdmin($user)
			? $this->rootAdmin->passwordHash . "\0" . $this->rootAdmin->totpSecret
			: $user->getPassword() . "\0" . $user->getTotpSecret());
	}

	/** Is the account still usable, with the same credentials as when the fingerprint was made? */
	public function canLogIn(User $user, string $fingerprint): bool
	{
		return $user->isApproved() && $user->isActive() && hash_equals($this->getCredentialsFingerprint($user), $fingerprint);
	}

	/** Compared the way the unique keys and findBy() compare (utf8mb4_unicode_ci: no case, no accents, no trailing spaces). */
	private function isSameForDatabase(string $a, string $b): bool
	{
		return (bool) $this->em->getConnection()->fetchOne('SELECT ? = ? COLLATE utf8mb4_unicode_ci', [$a, $b]);
	}

	private function newUser(string $username, string $firstName, string $lastName, string $email, string $phone, string $password): User
	{
		return (new User())
			->setUsername($username)
			->setFirstName($firstName)
			->setLastName($lastName)
			->setEmail($email)
			->setPhone($phone)
			->setPassword($this->passwords->hash($password));
	}

	public function findByUsername(string $username): ?User
	{
		return $this->em->getRepository(User::class)->findOneBy(['username' => $username]);
	}

	/** Also true for the root admin's username or e-mail, before their first login creates the row. */
	public function isDuplicate(string $username, string $email): bool
	{
		if ($this->isTakenByRootAdmin($username, $email)) {
			return true;
		}

		$qb = $this->em->createQueryBuilder();
		$qb->select('COUNT(u.id)')
			->from(User::class, 'u')
			->where('(u.username = :username OR u.email = :email)')
			->setParameter('username', $username)
			->setParameter('email', $email);

		return (int) $qb->getQuery()->getSingleScalarResult() > 0;
	}

	/**
	 * Returns all users as a Doctrine QueryBuilder (for datagrid compatibility).
	 */
	public function findAll(): \Doctrine\ORM\QueryBuilder
	{
		return $this->em->createQueryBuilder()
			->select('u')
			->from(User::class, 'u');
	}

	public function getById(int $id): ?User
	{
		return $this->em->getRepository(User::class)->find($id);
	}

	/** @param array<string, mixed> $data */
	public function update(int $id, array $data): void
	{
		$user = $this->getById($id);
		if (!$user) {
			throw new \Exception('Uživatel nebyl nalezen.');
		}

		if (isset($data['username'])) {
			$user->setUsername($data['username']);
		}
		if (isset($data['first_name'])) {
			$user->setFirstName($data['first_name']);
		}
		if (isset($data['last_name'])) {
			$user->setLastName($data['last_name']);
		}
		if (isset($data['email'])) {
			$user->setEmail($data['email']);
		}
		if (isset($data['phone'])) {
			$user->setPhone($data['phone']);
		}
		if (isset($data['password'])) {
			$user->setPassword($this->passwords->hash($data['password']));
		}
		if (isset($data['role'])) {
			$user->setRole($data['role']);
		}
		if (array_key_exists('is_active', $data)) {
			$user->setIsActive((bool) $data['is_active']);
		}

		$this->em->flush();
	}

	/** Hard delete — audit references to the user (created_by/edited_by) become NULL (FK ON DELETE SET NULL); login_logs stay. */
	public function delete(int $id): void
	{
		$user = $this->getById($id);
		if ($user) {
			$this->em->remove($user);
			$this->em->flush();
		}
	}
}

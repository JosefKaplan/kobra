<?php

declare(strict_types=1);

namespace App\Models;

use App\Entity\LoginLog;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Nette\Utils\Strings;

class LoginLogManager
{
    /** Failed attempts from one IP address within LOCKOUT_MINUTES that block further ones from it. */
    private const int MAX_FAILURES = 10;
    public const int LOCKOUT_MINUTES = 15;

    public function __construct(
        private readonly EntityManagerInterface $em,
    )
    {
    }

    public function logAttempt(string $username, bool $success, string $ipAddress, string $userAgent): void
    {
        $log = new LoginLog();
        // the columns hold 255 characters and the DB is in strict mode: a longer value would make the INSERT fail
        $log->setUsernameAttempt(Strings::truncate($username, 255, ''));
        $log->setIsSuccess($success);
        $log->setIpAddress($ipAddress);
        $log->setUserAgent(Strings::truncate($userAgent, 255, ''));
        $log->setCreatedAt(new DateTime());

        $this->em->persist($log);

        $this->em->flush();
    }

    /** Failed logins and registrations with a taken name count together: both are ways to guess accounts. */
    public function isLockedOut(string $ipAddress): bool
    {
        $since = new DateTimeImmutable('-' . self::LOCKOUT_MINUTES . ' minutes');

        return $this->countFailuresSince($ipAddress, $since) >= self::MAX_FAILURES;
    }

    private function countFailuresSince(string $ipAddress, DateTimeInterface $since): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(l.id)')
            ->from(LoginLog::class, 'l')
            ->where('l.ipAddress = :ip AND l.isSuccess = false AND l.createdAt >= :since')
            ->setParameter('ip', $ipAddress)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();
    }
}

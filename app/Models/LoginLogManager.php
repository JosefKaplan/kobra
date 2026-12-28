<?php

declare(strict_types=1);

namespace App\Models;

use App\Entity\LoginLog;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Nette\Http\Request;
use Nette\Utils\Strings;

class LoginLogManager
{
    /** Failed attempts from one IP address within LOCKOUT_MINUTES that block further ones from it. */
    private const int MAX_FAILURES = 10;
    public const int LOCKOUT_MINUTES = 15;

    /**
     * Wrong codes for one account, from any address: a code has only six digits, so many addresses could guess it.
     * Wrong passwords don't count here, or anyone could lock out anybody; the code step takes the right password first.
     */
    private const int ACCOUNT_MAX_FAILURES = 10;
    public const int ACCOUNT_LOCKOUT_MINUTES = 60;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Request $httpRequest,
    )
    {
    }

    public function logAttempt(string $username, bool $success, bool $isCode = false): void
    {
        $log = new LoginLog();
        // the columns hold 255 characters and the DB is in strict mode: a longer value would make the INSERT fail
        $log->setUsernameAttempt(Strings::truncate($username, 255, ''));
        $log->setIsSuccess($success);
        $log->setIsCode($isCode);
        $log->setIpAddress($this->getIpAddress());
        $log->setUserAgent(Strings::truncate($this->httpRequest->getHeader('User-Agent') ?? 'unknown', 255, ''));
        $log->setCreatedAt(new DateTime());

        $this->em->persist($log);

        $this->em->flush();
    }

    /** Failed logins (either step) and registrations with a taken name count together: all are ways to guess accounts. */
    public function isLockedOut(): bool
    {
        return $this->countFailures(['ipAddress' => $this->getIpAddress()], self::LOCKOUT_MINUTES) >= self::MAX_FAILURES;
    }

    public function isAccountLockedOut(string $username): bool
    {
        return $this->countFailures(['usernameAttempt' => $username, 'isCode' => true], self::ACCOUNT_LOCKOUT_MINUTES) >= self::ACCOUNT_MAX_FAILURES;
    }

    /**
     * An IPv6 address is logged as its /64 network, e.g. "2001:db8:1:2::/64": that is what one customer gets, so
     * counting single addresses would let them use a new one for every try.
     */
    private function getIpAddress(): string
    {
        $address = $this->httpRequest->getRemoteAddress() ?? 'unknown';
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $address;
        }

        $bytes = (string) inet_pton($address);
        if (str_starts_with($bytes, str_repeat("\0", 10) . "\xFF\xFF")) {
            return (string) inet_ntop(substr($bytes, 12)); // IPv4 written as "::ffff:192.0.2.1"
        }

        return inet_ntop(substr($bytes, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /** @param array<string, string|bool> $conditions */
    private function countFailures(array $conditions, int $minutes): int
    {
        $query = $this->em->createQueryBuilder()
            ->select('COUNT(l.id)')
            ->from(LoginLog::class, 'l')
            ->where('l.isSuccess = false AND l.createdAt >= :since')
            ->setParameter('since', new DateTimeImmutable("-$minutes minutes"));
        foreach ($conditions as $field => $value) {
            $query->andWhere("l.$field = :$field")->setParameter($field, $value);
        }

        return (int) $query->getQuery()->getSingleScalarResult();
    }
}

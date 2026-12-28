<?php

declare(strict_types=1);

namespace App\Entity;

use DateTime;
use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;
use LogicException;

#[ORM\Entity]
#[ORM\Table(name: 'login_logs')]
class LoginLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'username_attempt', type: 'string', length: 255)]
    private string $usernameAttempt;

    #[ORM\Column(name: 'is_success', type: 'boolean')]
    private bool $isSuccess;

    /** The second step (a code) rather than the password. */
    #[ORM\Column(name: 'is_code', type: 'boolean', options: ['default' => false])]
    private bool $isCode = false;

    #[ORM\Column(name: 'ip_address', type: 'string', length: 45)]
    private string $ipAddress;

    #[ORM\Column(name: 'user_agent', type: 'string', length: 255)]
    private string $userAgent;

    #[ORM\Column(name: 'created_at', type: 'datetime')]
    private DateTimeInterface $createdAt;


    public function __construct()
    {
        $this->createdAt = new DateTime();
    }

    public function getId(): int
    {
        return $this->id ?? throw new LogicException('Login log has no ID until it is persisted.');
    }

    public function getUsernameAttempt(): string
    {
        return $this->usernameAttempt;
    }

    public function setUsernameAttempt(string $usernameAttempt): self
    {
        $this->usernameAttempt = $usernameAttempt;
        return $this;
    }

    public function isSuccess(): bool
    {
        return $this->isSuccess;
    }

    public function setIsSuccess(bool $isSuccess): self
    {
        $this->isSuccess = $isSuccess;
        return $this;
    }

    public function isCode(): bool
    {
        return $this->isCode;
    }

    public function setIsCode(bool $isCode): self
    {
        $this->isCode = $isCode;
        return $this;
    }

    public function getIpAddress(): string
    {
        return $this->ipAddress;
    }

    public function setIpAddress(string $ipAddress): self
    {
        $this->ipAddress = $ipAddress;
        return $this;
    }

    public function getUserAgent(): string
    {
        return $this->userAgent;
    }

    public function setUserAgent(string $userAgent): self
    {
        $this->userAgent = $userAgent;
        return $this;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTimeInterface $createdAt): self
    {
        $this->createdAt = $createdAt;
        return $this;
    }
}

<?php

declare(strict_types=1);

namespace App\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use LogicException;

#[ORM\Entity]
#[ORM\Table(name: 'users')]
class User
{
    /** Role ⇒ label, for the forms, the users grid filter and the approval of a registration. */
    public const array ROLES = ['user' => 'Uživatel', 'admin' => 'Administrátor'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 255, unique: true)]
    private string $username;

    #[ORM\Column(name: 'first_name', type: 'string', length: 255)]
    private string $firstName;

    #[ORM\Column(name: 'last_name', type: 'string', length: 255)]
    private string $lastName;

    #[ORM\Column(type: 'string', length: 255, unique: true)]
    private string $email;

    #[ORM\Column(type: 'string', length: 20)]
    private string $phone;

    #[ORM\Column(type: 'string', length: 255)]
    private string $password;

    #[ORM\Column(type: 'string', length: 10, options: ['default' => 'user'])]
    private string $role = 'user';

    #[ORM\Column(name: 'is_active', type: 'boolean', options: ['default' => true])]
    private bool $isActive = true;

    /** Null = a registration request nobody has approved yet: such an account can't log in. */
    #[ORM\Column(name: 'approved_date', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $approvedDate = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'approved_by', nullable: true, onDelete: 'SET NULL')]
    private ?User $approvedBy = null;

    /** Encrypted by TwoFactor. Null = two-factor login not set up yet; always null for the root admin, whose secret is in the config. */
    #[ORM\Column(name: 'totp_secret', type: 'string', length: 255, nullable: true)]
    private ?string $totpSecret = null;

    /** The time step of the last code used, so no code works twice. */
    #[ORM\Column(name: 'totp_last_step', type: 'integer', nullable: true)]
    private ?int $totpLastStep = null;

    /** @var list<string>|null hashes of the unused recovery codes */
    #[ORM\Column(name: 'totp_recovery_codes', type: 'json', nullable: true)]
    private ?array $totpRecoveryCodes = null;

    public function getId(): int
    {
        return $this->id ?? throw new LogicException('User has no ID until it is persisted.');
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function setUsername(string $username): self
    {
        $this->username = $username;
        return $this;
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function setFirstName(string $firstName): self
    {
        $this->firstName = $firstName;
        return $this;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }

    public function setLastName(string $lastName): self
    {
        $this->lastName = $lastName;
        return $this;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): self
    {
        $this->email = $email;
        return $this;
    }

    public function getPhone(): string
    {
        return $this->phone;
    }

    public function setPhone(string $phone): self
    {
        $this->phone = $phone;
        return $this;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $password): self
    {
        $this->password = $password;
        return $this;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function setRole(string $role): self
    {
        $this->role = $role;
        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): self
    {
        $this->isActive = $isActive;
        return $this;
    }

    public function isApproved(): bool
    {
        return $this->approvedDate !== null;
    }

    /** @param User|null $approvedBy null for the root admin, whom the config approves */
    public function approve(?User $approvedBy): self
    {
        $this->approvedDate = new DateTimeImmutable();
        $this->approvedBy = $approvedBy;
        return $this;
    }

    public function getTotpSecret(): ?string
    {
        return $this->totpSecret;
    }

    public function setTotpSecret(?string $totpSecret): self
    {
        $this->totpSecret = $totpSecret;
        return $this;
    }

    public function getTotpLastStep(): ?int
    {
        return $this->totpLastStep;
    }

    public function setTotpLastStep(?int $totpLastStep): self
    {
        $this->totpLastStep = $totpLastStep;
        return $this;
    }

    /** @return list<string> */
    public function getTotpRecoveryCodes(): array
    {
        return $this->totpRecoveryCodes ?? [];
    }

    /** @param list<string>|null $totpRecoveryCodes */
    public function setTotpRecoveryCodes(?array $totpRecoveryCodes): self
    {
        $this->totpRecoveryCodes = $totpRecoveryCodes;
        return $this;
    }
}

<?php

namespace App\Entity;

use App\Repository\AdminProfileRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AdminProfileRepository::class)]
class AdminProfile
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    
    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private ?User $user = null;


    #[ORM\Column(length: 255)]
    private ?string $displayName = null;

    #[ORM\Column]
    private ?bool $mfaEnabled = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $mfaSecretEnc = null;

    #[ORM\Column]
    private ?bool $isSuperAdmin = null;

    public function getId(): ?int
    {
        return $this->id;
    }
       public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;
        return $this;
    }

    public function getDisplayName(): ?string
    {
        return $this->displayName;
    }

    public function setDisplayName(string $displayName): static
    {
        $this->displayName = $displayName;

        return $this;
    }

    public function isMfaEnabled(): ?bool
    {
        return $this->mfaEnabled;
    }

    public function setMfaEnabled(bool $mfaEnabled): static
    {
        $this->mfaEnabled = $mfaEnabled;

        return $this;
    }

    public function getMfaSecretEnc(): ?string
    {
        return $this->mfaSecretEnc;
    }

    public function setMfaSecretEnc(?string $mfaSecretEnc): static
    {
        $this->mfaSecretEnc = $mfaSecretEnc;

        return $this;
    }

    public function isSuperAdmin(): ?bool
    {
        return $this->isSuperAdmin;
    }

    public function setIsSuperAdmin(bool $isSuperAdmin): static
    {
        $this->isSuperAdmin = $isSuperAdmin;

        return $this;
    }
}

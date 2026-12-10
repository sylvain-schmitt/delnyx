<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CarteScanRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une ouverture de la carte de visite (/carte) depuis la puce NFC ou le QR code.
 *
 * Volontairement ANONYME : ni IP, ni navigateur, ni identifiant. On veut savoir
 * combien de fois la carte sert, pas qui l'ouvre — rien ici n'est une donnée
 * personnelle, donc rien à déclarer ni à purger.
 */
#[ORM\Entity(repositoryClass: CarteScanRepository::class)]
#[ORM\Table(name: 'carte_scans')]
#[ORM\Index(columns: ['created_at'], name: 'idx_carte_scans_created_at')]
class CarteScan
{
    public const SOURCES = ['nfc', 'qr'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(type: Types::STRING, length: 8)]
    private string $source;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $source)
    {
        $this->source = $source;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}

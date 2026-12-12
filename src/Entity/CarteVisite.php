<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CarteVisiteRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Carte de visite connectée vendue à un client — page publique /c/{slug}.
 *
 * ⚠️ Le SLUG est écrit dans la puce NFC et dans le QR code imprimé : une fois la
 * carte livrée, le changer casse toutes les cartes distribuées par le client.
 * Tout le reste (texte, photo, numéro, couleurs) se modifie librement.
 *
 * Ma propre carte (/carte) n'est PAS une ligne de cette table : elle garde son
 * contrôleur, ses réalisations, et partage seulement le gabarit.
 */
#[ORM\Entity(repositoryClass: CarteVisiteRepository::class)]
#[ORM\Table(name: 'cartes_visite')]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['slug'], message: 'Cette adresse est déjà prise par une autre carte.')]
class CarteVisite
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    /** Court exprès : plus l'adresse est courte, plus les carrés du QR imprimé sont gros. */
    #[ORM\Column(type: Types::STRING, length: 40, unique: true)]
    #[Assert\NotBlank(message: 'L\'adresse de la carte est obligatoire.')]
    #[Assert\Length(min: 2, max: 40)]
    #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', message: 'Minuscules, chiffres et tirets uniquement (ex. : jean-dupont).')]
    private ?string $slug = null;

    #[ORM\Column(type: Types::STRING, length: 80)]
    #[Assert\NotBlank(message: 'Le prénom est obligatoire.')]
    #[Assert\Length(max: 80)]
    private ?string $prenom = null;

    #[ORM\Column(type: Types::STRING, length: 80)]
    #[Assert\NotBlank(message: 'Le nom est obligatoire.')]
    #[Assert\Length(max: 80)]
    private ?string $nom = null;

    /** Métier ou fonction : « Agent immobilier », « Plombier chauffagiste »… */
    #[ORM\Column(type: Types::STRING, length: 120, nullable: true)]
    #[Assert\Length(max: 120)]
    private ?string $titre = null;

    #[ORM\Column(type: Types::STRING, length: 120, nullable: true)]
    #[Assert\Length(max: 120)]
    private ?string $entreprise = null;

    /** Ligne sous le nom : activité et secteur (« Transactions et estimations · Lure et environs »). */
    #[ORM\Column(type: Types::STRING, length: 160, nullable: true)]
    #[Assert\Length(max: 160)]
    private ?string $accroche = null;

    #[ORM\Column(type: Types::STRING, length: 30, nullable: true)]
    #[Assert\Length(max: 30)]
    #[Assert\Regex(pattern: '/^[+0-9 .()-]{6,30}$/', message: 'Numéro de téléphone invalide.')]
    private ?string $telephone = null;

    #[ORM\Column(type: Types::STRING, length: 180, nullable: true)]
    #[Assert\Email(message: 'Adresse e-mail invalide.')]
    private ?string $email = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Assert\Url(message: 'Adresse du site invalide (elle doit commencer par https://).', requireTld: true)]
    private ?string $site = null;

    #[ORM\Column(type: Types::STRING, length: 160, nullable: true)]
    #[Assert\Length(max: 160)]
    private ?string $rue = null;

    #[ORM\Column(type: Types::STRING, length: 10, nullable: true)]
    #[Assert\Length(max: 10)]
    private ?string $codePostal = null;

    #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    private ?string $ville = null;

    /** Identifiant de lieu Google (Place ID) : ouvre directement le formulaire d'avis. Vide = pas de bouton. */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $googlePlaceId = null;

    /** Photo ou logo, dans public/uploads/cartes/. Vide = initiales. */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $photo = null;

    #[ORM\Column(type: Types::STRING, length: 7)]
    #[Assert\Regex(pattern: '/^#[0-9a-fA-F]{6}$/')]
    private string $couleurPrincipale = '#3b82f6';

    #[ORM\Column(type: Types::STRING, length: 7)]
    #[Assert\Regex(pattern: '/^#[0-9a-fA-F]{6}$/')]
    private string $couleurSecondaire = '#8b5cf6';

    /** Désactivée = la page répond « carte inactive » au lieu des coordonnées. */
    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $active = true;

    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Client $client = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function toucher(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getNomComplet(): string
    {
        return trim(($this->prenom ?? '') . ' ' . ($this->nom ?? ''));
    }

    public function getInitiales(): string
    {
        return mb_strtoupper(mb_substr($this->prenom ?? '', 0, 1) . mb_substr($this->nom ?? '', 0, 1));
    }

    /** Numéro au format international pour les liens tel: et la vCard (06… → +336…). */
    public function getTelephoneInternational(): ?string
    {
        if ($this->telephone === null || trim($this->telephone) === '') {
            return null;
        }
        $chiffres = preg_replace('/[^0-9+]/', '', $this->telephone);
        if (str_starts_with($chiffres, '00')) {
            return '+' . substr($chiffres, 2);
        }
        if (preg_match('/^0[1-9][0-9]{8}$/', $chiffres)) {
            return '+33' . substr($chiffres, 1);
        }

        return $chiffres;
    }

    /** Numéro tel qu'on le lit en France : 06 78 31 26 84. */
    public function getTelephoneAffiche(): ?string
    {
        $intl = $this->getTelephoneInternational();
        if ($intl === null) {
            return null;
        }
        if (preg_match('/^\+33([1-9])([0-9]{8})$/', $intl, $m)) {
            return '0' . $m[1] . ' ' . implode(' ', str_split($m[2], 2));
        }

        return $this->telephone;
    }

    public function getAdresse(): ?string
    {
        $ville = trim(($this->codePostal ?? '') . ' ' . ($this->ville ?? ''));
        $parties = array_filter([trim($this->rue ?? ''), $ville], static fn ($p) => $p !== '');

        return $parties ? implode(', ', $parties) : null;
    }

    /**
     * Couleur du texte posé sur le dégradé des couleurs de la carte : blanc, sauf si
     * le client a choisi des teintes claires (jaune, vert d'eau…) où il deviendrait illisible.
     */
    public function getTexteSurAccent(): string
    {
        // Blanc tant qu'il garde un contraste d'au moins 3:1 sur les DEUX bouts du dégradé
        // (le bleu Delnyx est à 3,7) ; en dessous — jaune, vert, bleu ciel — texte sombre.
        $plusClaire = max(self::luminance($this->couleurPrincipale), self::luminance($this->couleurSecondaire));
        $contrasteBlanc = 1.05 / ($plusClaire + 0.05);

        return $contrasteBlanc >= 3.0 ? '#ffffff' : '#0b1120';
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(
            static function (string $c): float {
                $v = hexdec($c) / 255;

                return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            },
            str_split(ltrim($hex, '#'), 2),
        );

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    public function getId(): ?int { return $this->id; }

    public function getSlug(): ?string { return $this->slug; }
    public function setSlug(?string $slug): static { $this->slug = $slug !== null ? strtolower(trim($slug)) : null; return $this; }

    public function getPrenom(): ?string { return $this->prenom; }
    public function setPrenom(?string $prenom): static { $this->prenom = $prenom !== null ? trim($prenom) : null; return $this; }

    public function getNom(): ?string { return $this->nom; }
    public function setNom(?string $nom): static { $this->nom = $nom !== null ? trim($nom) : null; return $this; }

    public function getTitre(): ?string { return $this->titre; }
    public function setTitre(?string $titre): static { $this->titre = $titre; return $this; }

    public function getEntreprise(): ?string { return $this->entreprise; }
    public function setEntreprise(?string $entreprise): static { $this->entreprise = $entreprise; return $this; }

    public function getAccroche(): ?string { return $this->accroche; }
    public function setAccroche(?string $accroche): static { $this->accroche = $accroche; return $this; }

    public function getTelephone(): ?string { return $this->telephone; }
    public function setTelephone(?string $telephone): static { $this->telephone = $telephone; return $this; }

    public function getEmail(): ?string { return $this->email; }
    public function setEmail(?string $email): static { $this->email = $email; return $this; }

    public function getSite(): ?string { return $this->site; }
    public function setSite(?string $site): static { $this->site = $site; return $this; }

    public function getRue(): ?string { return $this->rue; }
    public function setRue(?string $rue): static { $this->rue = $rue; return $this; }

    public function getCodePostal(): ?string { return $this->codePostal; }
    public function setCodePostal(?string $codePostal): static { $this->codePostal = $codePostal; return $this; }

    public function getVille(): ?string { return $this->ville; }
    public function setVille(?string $ville): static { $this->ville = $ville; return $this; }

    public function getGooglePlaceId(): ?string { return $this->googlePlaceId; }
    public function setGooglePlaceId(?string $googlePlaceId): static { $this->googlePlaceId = $googlePlaceId !== null ? trim($googlePlaceId) : null; return $this; }

    public function getPhoto(): ?string { return $this->photo; }
    public function setPhoto(?string $photo): static { $this->photo = $photo; return $this; }

    public function getCouleurPrincipale(): string { return $this->couleurPrincipale; }
    public function setCouleurPrincipale(string $c): static { $this->couleurPrincipale = strtolower($c); return $this; }

    public function getCouleurSecondaire(): string { return $this->couleurSecondaire; }
    public function setCouleurSecondaire(string $c): static { $this->couleurSecondaire = strtolower($c); return $this; }

    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): static { $this->active = $active; return $this; }

    public function getClient(): ?Client { return $this->client; }
    public function setClient(?Client $client): static { $this->client = $client; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
}

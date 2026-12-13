<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\CarteVisite;
use App\Form\CarteVisiteType;
use App\Repository\CarteScanRepository;
use App\Repository\CarteVisiteRepository;
use App\Service\CarteQrCode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Cartes de visite connectées vendues aux clients (page publique /c/{slug}).
 */
#[Route('/admin/cartes', name: 'admin_carte_')]
class CarteVisiteController extends AbstractController
{
    /** Côté de la photo affichée sur la page (2× les 132 px de l'écran). */
    private const COTE_PAGE = 400;
    /** Côté de la photo intégrée à la fiche contact : petite, la vCard reste légère. */
    private const COTE_VCARD = 256;
    /** Au-delà, la mémoire demandée (≈ 350 Mo) n'est plus raisonnable pour une photo de profil. */
    private const PIXELS_MAX = 50_000_000;

    public function __construct(
        private readonly CarteVisiteRepository $cartes,
        private readonly EntityManagerInterface $em,
    ) {}

    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(CarteScanRepository $scans): Response
    {
        return $this->render('admin/carte/index.html.twig', [
            'cartes' => $this->cartes->findBy([], ['createdAt' => 'DESC']),
            'ouvertures' => $scans->compterParCarte(),
            // MA carte (/carte) n'est pas une CarteVisite : ses adresses sont rappelées ici pour
            // pouvoir réécrire une puce sans fouiller le code (13/12/2026).
            'ma_carte' => [
                'adresse_nfc' => $this->generateUrl('app_carte', ['src' => 'nfc'], UrlGeneratorInterface::ABSOLUTE_URL),
                'adresse_qr' => $this->generateUrl('app_carte', ['src' => 'qr'], UrlGeneratorInterface::ABSOLUTE_URL),
                'mois' => $scans->compterDepuis(new \DateTimeImmutable('first day of this month 00:00')),
                'total' => $scans->compterDepuis(new \DateTimeImmutable('@0')),
            ],
        ]);
    }

    /** QR code de MA carte (/carte?src=qr), comme celui imprimé au dos. */
    #[Route('/ma-carte/qr.svg', name: 'ma_qr', methods: ['GET'])]
    public function maCarteQr(CarteQrCode $qrCode): Response
    {
        $reponse = new Response($qrCode->svgFichier(
            $this->generateUrl('app_carte', ['src' => 'qr'], UrlGeneratorInterface::ABSOLUTE_URL),
        ));
        $reponse->headers->set('Content-Type', 'image/svg+xml');
        $reponse->headers->set('Content-Disposition', $reponse->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            'qr-ma-carte.svg',
        ));

        return $reponse;
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $carte = new CarteVisite();

        return $this->formulaire($request, $carte, 'Nouvelle carte de visite', 'Carte créée');
    }

    #[Route('/{id}/edit', name: 'edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, CarteVisite $carte, CarteScanRepository $scans): Response
    {
        return $this->formulaire($request, $carte, 'Modifier la carte de ' . $carte->getNomComplet(), 'Carte enregistrée', [
            'stats' => [
                'mois' => $scans->compterDepuis(new \DateTimeImmutable('first day of this month 00:00'), $carte),
                'total' => $scans->compterDepuis(new \DateTimeImmutable('@0'), $carte),
            ],
        ]);
    }

    #[Route('/{id}/delete', name: 'delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, CarteVisite $carte): Response
    {
        if ($this->isCsrfTokenValid('delete' . $carte->getId(), (string) $request->request->get('_token'))) {
            $this->supprimerPhoto($carte);
            $this->em->remove($carte);
            $this->em->flush();
            $this->addFlash('success', 'Carte supprimée');
        }

        return $this->redirectToRoute('admin_carte_index');
    }

    /** QR code à imprimer au dos de la carte : il pointe vers ?src=qr pour compter les ouvertures. */
    #[Route('/{id}/qr.svg', name: 'qr', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function qr(CarteVisite $carte, CarteQrCode $qrCode): Response
    {
        $reponse = new Response($qrCode->svgFichier($this->adresse($carte, 'qr')));
        $reponse->headers->set('Content-Type', 'image/svg+xml');
        $reponse->headers->set('Content-Disposition', $reponse->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            'qr-' . $carte->getSlug() . '.svg',
        ));

        return $reponse;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function formulaire(Request $request, CarteVisite $carte, string $titre, string $message, array $extra = []): Response
    {
        $form = $this->createForm(CarteVisiteType::class, $carte);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $erreur = $this->traiterPhoto($form, $carte);
            if ($erreur === null) {
                if ($carte->getId() === null) {
                    $this->em->persist($carte);
                }
                $this->em->flush();
                $this->addFlash('success', $message);

                return $this->redirectToRoute('admin_carte_edit', ['id' => $carte->getId()]);
            }
            // Erreur de CHAMP et non message flash : le formulaire devient invalide, render()
            // répond 422, et Turbo affiche la page. Sur une réponse 200, Turbo n'affiche RIEN.
            $form->get('fichierPhoto')->addError(new FormError($erreur));
        }

        return $this->render('admin/carte/form.html.twig', $extra + [
            'carte' => $carte,
            'form' => $form,
            'title' => $titre,
            'adresse_nfc' => $carte->getSlug() && $carte->getId() ? $this->adresse($carte, 'nfc') : null,
            'adresse_qr' => $carte->getSlug() && $carte->getId() ? $this->adresse($carte, 'qr') : null,
        ]);
    }

    private function adresse(CarteVisite $carte, string $source): string
    {
        return $this->generateUrl('app_carte_client', ['slug' => $carte->getSlug(), 'src' => $source], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /** Retourne un message d'erreur, ou null si tout s'est bien passé. */
    private function traiterPhoto(FormInterface $form, CarteVisite $carte): ?string
    {
        if ($form->get('supprimerPhoto')->getData()) {
            $this->supprimerPhoto($carte);
            $carte->setPhoto(null);
        }

        $fichier = $form->get('fichierPhoto')->getData();
        if (!$fichier instanceof UploadedFile) {
            return null;
        }

        // Une photo d'iPhone fait 24 Mpx (5712 × 4284) : décompressée, elle pèse ~100 Mo,
        // et la limite de PHP (128 Mo) faisait PLANTER la page (12/12/2026, en prod seulement :
        // en dev la photo venait de l'ordinateur). On lit la taille AVANT de décoder, et on
        // relève la mémoire juste pour ce traitement.
        $dimensions = @getimagesize($fichier->getPathname());
        if ($dimensions === false) {
            return 'Image illisible : envoyez un JPEG ou un PNG.';
        }
        $pixels = $dimensions[0] * $dimensions[1];
        if ($pixels > self::PIXELS_MAX) {
            return sprintf('Image trop grande (%d × %d) : 50 mégapixels maximum.', $dimensions[0], $dimensions[1]);
        }
        // 5 octets par pixel (image décodée + marge de GD), plus de quoi faire tourner Symfony.
        $besoin = (int) ceil(($pixels * 5 + 96 * 1024 * 1024) / 1048576);
        if ($besoin > self::megaoctets((string) ini_get('memory_limit'))) {
            ini_set('memory_limit', $besoin . 'M');
        }

        $source = match ($fichier->getMimeType()) {
            'image/jpeg' => @imagecreatefromjpeg($fichier->getPathname()),
            'image/png' => @imagecreatefrompng($fichier->getPathname()),
            default => false,
        };
        if ($source === false) {
            return 'Image illisible : envoyez un JPEG ou un PNG.';
        }

        $dossier = $this->dossierPhotos();
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            return 'Impossible de créer le dossier des photos.';
        }

        // Nom imprévisible : une photo remplacée n'est pas ressortie par le cache du navigateur.
        $base = ($carte->getSlug() ?: 'carte') . '-' . bin2hex(random_bytes(4));
        $ok = $this->enregistrerCarre($source, $dossier . '/' . $base . '.jpg', self::COTE_PAGE, 85)
            && $this->enregistrerCarre($source, $dossier . '/vcard-' . $base . '.jpg', self::COTE_VCARD, 80);
        imagedestroy($source);
        if (!$ok) {
            return 'Erreur lors de l\'enregistrement de la photo.';
        }

        $this->supprimerPhoto($carte);
        $carte->setPhoto($base . '.jpg');

        return null;
    }

    /** Recadre au centre en carré, réduit à $cote px, fond blanc sous la transparence d'un PNG. */
    private function enregistrerCarre(\GdImage $source, string $chemin, int $cote, int $qualite): bool
    {
        $l = imagesx($source);
        $h = imagesy($source);
        $carre = min($l, $h);
        $cible = imagecreatetruecolor($cote, $cote);
        imagefill($cible, 0, 0, (int) imagecolorallocate($cible, 255, 255, 255));
        imagecopyresampled($cible, $source, 0, 0, intdiv($l - $carre, 2), intdiv($h - $carre, 2), $cote, $cote, $carre, $carre);
        $ok = imagejpeg($cible, $chemin, $qualite);
        imagedestroy($cible);

        return $ok;
    }

    private function supprimerPhoto(CarteVisite $carte): void
    {
        $photo = $carte->getPhoto();
        if ($photo === null) {
            return;
        }
        foreach ([$photo, 'vcard-' . $photo] as $nom) {
            $chemin = $this->dossierPhotos() . '/' . basename($nom);
            if (is_file($chemin)) {
                @unlink($chemin);
            }
        }
    }

    /** « 128M » → 128 ; « -1 » (illimité) → PHP_INT_MAX. */
    private static function megaoctets(string $valeur): int
    {
        if ($valeur === '-1') {
            return PHP_INT_MAX;
        }
        $n = (int) $valeur;

        return match (strtoupper(substr(trim($valeur), -1))) {
            'G' => $n * 1024,
            'M' => $n,
            'K' => intdiv($n, 1024),
            default => intdiv($n, 1048576),
        };
    }

    private function dossierPhotos(): string
    {
        return $this->getParameter('kernel.project_dir') . '/public/uploads/cartes';
    }
}

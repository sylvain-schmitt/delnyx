<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\CarteScan;
use App\Entity\CarteVisite;
use App\Repository\CarteVisiteRepository;
use App\Repository\CompanySettingsRepository;
use App\Repository\ProjectRepository;
use App\Service\CarteVue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Cartes de visite numériques — ouvertes par la puce NFC ou le QR code.
 *
 * - /carte        : MA carte. ⚠️ Adresse ÉCRITE SUR LES PUCES déjà distribuées.
 * - /c/{slug}     : la carte d'un client (gérée dans l'admin). ⚠️ Même règle : le slug
 *                   est dans la puce et le QR imprimé, il ne doit plus changer après livraison.
 *
 * La puce pointe vers ?src=nfc, le QR vers ?src=qr : l'ouverture est comptée, puis on
 * renvoie vers l'adresse nue pour qu'un rechargement ou un partage ne recompte pas.
 * Les deux pages partagent le gabarit templates/carte/_page.html.twig.
 *
 * - /C et /C/{CODE} : adresses COURTES des QR imprimés (13/12/2026). Écrites en MAJUSCULES, elles
 *   tiennent dans le plus petit QR (21×21, mode alphanumérique) : 25 mm sur la carte au lieu de 40.
 *   ⚠️ Elles aussi sont imprimées : ne plus les changer. Elles renvoient vers ?src=qr, donc comptées.
 */
final class CarteController extends AbstractController
{
    private const PRENOM = 'Sylvain';
    private const NOM = 'Schmitt';
    private const TITRE = 'Agence web';
    private const TELEPHONE = '+33678312684';
    private const TELEPHONE_AFFICHE = '06 78 31 26 84';
    private const EMAIL = 'sylvain.schmitt@delnyx.fr';
    private const SITE = 'https://delnyx.fr';
    private const RUE = '2 rue Neuve';
    private const CODE_POSTAL = '70250';
    private const VILLE = 'Ronchamp';

    /** Repli si l'identifiant de la fiche Google n'est pas renseigné en base. */
    private const FICHE_GOOGLE = 'https://www.google.com/search?kgmid=/g/11xw8djf4l';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CarteVue $carteVue,
    ) {}

    #[Route('/carte', name: 'app_carte', methods: ['GET'])]
    public function index(
        Request $request,
        CompanySettingsRepository $settingsRepository,
        ProjectRepository $projectRepository,
        AssetMapperInterface $assetMapper,
    ): Response {
        if ($this->compterOuverture($request, null)) {
            return $this->redirectToRoute('app_carte');
        }

        $placeId = $settingsRepository->findOneBy([])?->getGooglePlaceId();
        $lienAvis = $placeId
            ? 'https://search.google.com/local/writereview?placeid=' . rawurlencode($placeId)
            : self::FICHE_GOOGLE;

        // Trois réalisations publiées, avec image, les plus récentes d'abord.
        $realisations = array_slice(array_values(array_filter(
            $projectRepository->findPublishedWithDetails(),
            static fn ($p) => $p->getImages()->count() > 0,
        )), 0, 3);

        $c = $this->carteVue->construire([
            'prenom' => self::PRENOM,
            'nom' => self::NOM,
            'titre' => self::TITRE,
            'entreprise' => 'Delnyx',
            'accroche' => 'Sites internet et applications web · Ronchamp, Haute-Saône',
            'telephone' => self::TELEPHONE,
            'telephone_affiche' => self::TELEPHONE_AFFICHE,
            'email' => self::EMAIL,
            'site' => self::SITE,
            'rue' => self::RUE,
            'code_postal' => self::CODE_POSTAL,
            'ville' => self::VILLE,
            'lien_avis' => $lienAvis,
            'photo_url' => $assetMapper->getPublicPath('images/carte/portrait.webp'),
            'couleur1' => '#3b82f6',
            'couleur2' => '#8b5cf6',
            'texte_accent' => '#ffffff',
            'page_url' => $this->generateUrl('app_carte', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'vcard_url' => $this->generateUrl('app_carte_vcard'),
            'description' => self::PRENOM . ' ' . self::NOM . ', Delnyx — agence web à Ronchamp (Haute-Saône). Ajoutez le contact en un geste.',
        ]);

        return $this->render('carte/index.html.twig', [
            'c' => $c,
            'realisations' => $realisations,
        ]);
    }

    #[Route('/C', name: 'app_carte_qr_court', methods: ['GET'])]
    public function qrCourt(): Response
    {
        return $this->redirectToRoute('app_carte', ['src' => 'qr']);
    }

    #[Route('/C/{code}', name: 'app_carte_client_qr_court', requirements: ['code' => '[A-Z0-9]+(?:-[A-Z0-9]+)*'], methods: ['GET'])]
    public function clientQrCourt(string $code): Response
    {
        return $this->redirectToRoute('app_carte_client', ['slug' => strtolower($code), 'src' => 'qr']);
    }

    #[Route('/carte/contact.vcf', name: 'app_carte_vcard', methods: ['GET'])]
    public function vcard(AssetMapperInterface $assetMapper): Response
    {
        return $this->carteVue->vcard([
            'prenom' => self::PRENOM,
            'nom' => self::NOM,
            'entreprise' => 'Delnyx',
            'titre' => self::TITRE,
            'telephone' => self::TELEPHONE,
            'email' => self::EMAIL,
            'site' => self::SITE,
            'rue' => self::RUE,
            'code_postal' => self::CODE_POSTAL,
            'ville' => self::VILLE,
            'note' => 'Création de sites internet et applications web sur mesure.',
            'photo_chemin' => $assetMapper->getAsset('images/carte/portrait-vcard.jpg')?->sourcePath,
            'nom_fichier' => 'sylvain-schmitt-delnyx.vcf',
        ]);
    }

    #[Route('/c/{slug}', name: 'app_carte_client', requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'], methods: ['GET'])]
    public function client(Request $request, string $slug, CarteVisiteRepository $cartes): Response
    {
        $carte = $this->trouver($cartes, $slug);
        if (!$carte->isActive()) {
            return $this->render('carte/inactive.html.twig', [], new Response('', Response::HTTP_GONE));
        }
        if ($this->compterOuverture($request, $carte)) {
            return $this->redirectToRoute('app_carte_client', ['slug' => $slug]);
        }

        return $this->render('carte/client.html.twig', ['c' => $this->carteVue->depuisCarte($carte)]);
    }

    #[Route('/c/{slug}/contact.vcf', name: 'app_carte_client_vcard', requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'], methods: ['GET'])]
    public function clientVcard(string $slug, CarteVisiteRepository $cartes): Response
    {
        $carte = $this->trouver($cartes, $slug);
        if (!$carte->isActive()) {
            throw new NotFoundHttpException();
        }
        $photo = $carte->getPhoto();

        return $this->carteVue->vcard([
            'prenom' => $carte->getPrenom() ?? '',
            'nom' => $carte->getNom() ?? '',
            'entreprise' => $carte->getEntreprise(),
            'titre' => $carte->getTitre(),
            'telephone' => $carte->getTelephoneInternational(),
            'email' => $carte->getEmail(),
            'site' => $carte->getSite(),
            'rue' => $carte->getRue(),
            'code_postal' => $carte->getCodePostal(),
            'ville' => $carte->getVille(),
            'note' => $carte->getAccroche(),
            'photo_chemin' => $photo ? $this->getParameter('kernel.project_dir') . '/public/uploads/cartes/vcard-' . pathinfo($photo, PATHINFO_FILENAME) . '.jpg' : null,
            'nom_fichier' => $carte->getSlug() . '.vcf',
        ]);
    }

    private function trouver(CarteVisiteRepository $cartes, string $slug): CarteVisite
    {
        return $cartes->findOneBy(['slug' => $slug]) ?? throw new NotFoundHttpException('Carte inconnue');
    }

    /** Vrai si l'ouverture vient d'être comptée : l'appelant renvoie alors vers l'adresse nue. */
    private function compterOuverture(Request $request, ?CarteVisite $carte): bool
    {
        $source = $request->query->get('src');
        if (!\in_array($source, CarteScan::SOURCES, true)) {
            return false;
        }
        $this->em->persist(new CarteScan($source, $carte));
        $this->em->flush();

        return true;
    }
}

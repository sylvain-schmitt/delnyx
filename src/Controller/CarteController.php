<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\CarteScan;
use App\Repository\CompanySettingsRepository;
use App\Repository\ProjectRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Carte de visite numérique — ouverte par la puce NFC ou le QR code.
 *
 * ⚠️ L'adresse /carte est ÉCRITE SUR LES PUCES déjà distribuées : elle ne doit
 * jamais changer. Tout le reste (texte, photo, numéro) se modifie ici librement.
 * La puce pointe vers /carte?src=nfc, le QR vers /carte?src=qr.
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

    #[Route('/carte', name: 'app_carte', methods: ['GET'])]
    public function index(
        Request $request,
        EntityManagerInterface $em,
        CompanySettingsRepository $settingsRepository,
        ProjectRepository $projectRepository,
    ): Response {
        // On compte l'ouverture, puis on renvoie vers l'adresse nue : un
        // rechargement ou un partage ne recompte pas, et le lien partagé reste propre.
        $source = $request->query->get('src');
        if (\in_array($source, CarteScan::SOURCES, true)) {
            $em->persist(new CarteScan($source));
            $em->flush();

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

        return $this->render('carte/index.html.twig', [
            'prenom' => self::PRENOM,
            'nom' => self::NOM,
            'titre' => self::TITRE,
            'telephone' => self::TELEPHONE,
            'telephone_affiche' => self::TELEPHONE_AFFICHE,
            'email' => self::EMAIL,
            'site' => self::SITE,
            'adresse' => self::RUE . ', ' . self::CODE_POSTAL . ' ' . self::VILLE,
            'lien_avis' => $lienAvis,
            'lien_itineraire' => 'https://www.google.com/maps/dir/?api=1&destination='
                . rawurlencode('Delnyx, ' . self::RUE . ', ' . self::CODE_POSTAL . ' ' . self::VILLE),
            'realisations' => $realisations,
        ]);
    }

    /**
     * Fiche contact (vCard 3.0) avec la photo intégrée : le visage s'affiche
     * dans le répertoire de la personne, sur iPhone comme sur Android.
     */
    #[Route('/carte/contact.vcf', name: 'app_carte_vcard', methods: ['GET'])]
    public function vcard(AssetMapperInterface $assetMapper): Response
    {
        $lignes = [
            'BEGIN:VCARD',
            'VERSION:3.0',
            'N:' . self::NOM . ';' . self::PRENOM . ';;;',
            'FN:' . self::PRENOM . ' ' . self::NOM,
            'ORG:Delnyx',
            'TITLE:' . self::TITRE,
            'TEL;TYPE=CELL,VOICE:' . self::TELEPHONE,
            'EMAIL;TYPE=INTERNET,WORK:' . self::EMAIL,
            'URL:' . self::SITE,
            'ADR;TYPE=WORK:;;' . self::RUE . ';' . self::VILLE . ';;' . self::CODE_POSTAL . ';France',
            'NOTE:Création de sites internet et applications web sur mesure.',
        ];

        $photo = $assetMapper->getAsset('images/carte/portrait-vcard.jpg');
        if ($photo !== null) {
            $lignes[] = 'PHOTO;ENCODING=b;TYPE=JPEG:' . base64_encode((string) file_get_contents($photo->sourcePath));
        }
        $lignes[] = 'END:VCARD';

        $contenu = implode("\r\n", array_map(self::replier(...), $lignes)) . "\r\n";

        $reponse = new Response($contenu);
        $reponse->headers->set('Content-Type', 'text/vcard; charset=utf-8');
        $reponse->headers->set('Content-Disposition', $reponse->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            'sylvain-schmitt-delnyx.vcf',
        ));

        return $reponse;
    }

    /**
     * La norme vCard limite une ligne à 75 octets : la suite passe à la ligne
     * suivante, précédée d'une espace. mb_strcut ne coupe jamais un caractère accentué.
     */
    private static function replier(string $ligne): string
    {
        $morceaux = [];
        $largeur = 75;
        while (\strlen($ligne) > $largeur) {
            $morceau = mb_strcut($ligne, 0, $largeur, 'UTF-8');
            $morceaux[] = $morceau;
            $ligne = substr($ligne, \strlen($morceau));
            $largeur = 74; // les lignes de suite commencent par l'espace
        }
        $morceaux[] = $ligne;

        return implode("\r\n ", $morceaux);
    }
}

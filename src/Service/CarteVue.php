<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CarteVisite;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Données d'une carte de visite, sous LA forme que lit le gabarit commun
 * (templates/carte/_page.html.twig) — et fiche contact vCard correspondante.
 *
 * Ma carte (/carte) et celles des clients (/c/{slug}) passent toutes les deux par
 * ici : une seule forme, donc un seul gabarit et une seule vCard à maintenir.
 */
final class CarteVue
{
    public function __construct(
        private readonly UrlGeneratorInterface $urls,
        private readonly CarteQrCode $qrCode,
    ) {}

    /**
     * @param array{
     *     prenom: string, nom: string, titre: ?string, entreprise: ?string, accroche: ?string,
     *     telephone: ?string, telephone_affiche: ?string, email: ?string, site: ?string,
     *     rue: ?string, code_postal: ?string, ville: ?string, lien_avis: ?string,
     *     photo_url: ?string, couleur1: string, couleur2: string, texte_accent: string,
     *     page_url: string, vcard_url: string, description: ?string
     * } $d
     *
     * @return array<string, mixed>
     */
    public function construire(array $d): array
    {
        $ville = trim(($d['code_postal'] ?? '') . ' ' . ($d['ville'] ?? ''));
        $parties = array_values(array_filter([trim($d['rue'] ?? ''), $ville], static fn ($p) => $p !== ''));
        $adresse = $parties ? implode(', ', $parties) : null;

        $nomComplet = trim($d['prenom'] . ' ' . $d['nom']);
        $titrePage = $d['entreprise'] ? $nomComplet . ' — ' . $d['entreprise'] : $nomComplet;

        $itineraire = null;
        if ($adresse !== null) {
            $destination = $d['entreprise'] ? $d['entreprise'] . ', ' . $adresse : $adresse;
            $itineraire = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($destination);
        }

        $site = $d['site'] ?: null;

        return [
            'nom_complet' => $nomComplet,
            'initiales' => mb_strtoupper(mb_substr($d['prenom'], 0, 1) . mb_substr($d['nom'], 0, 1)),
            'titre' => $d['titre'] ?: null,
            'entreprise' => $d['entreprise'] ?: null,
            'accroche' => $d['accroche'] ?: null,
            'titre_page' => $titrePage,
            'description' => $d['description'] ?? null,
            'photo_url' => $d['photo_url'] ?: null,
            'telephone' => $d['telephone'] ?: null,
            'telephone_affiche' => $d['telephone_affiche'] ?: $d['telephone'],
            'email' => $d['email'] ?: null,
            'site' => $site,
            // Mon site est la maison : on y va dans le même onglet. Un site client s'ouvre à côté.
            'site_interne' => $site !== null && str_starts_with($site, 'https://delnyx.fr'),
            'adresse' => $adresse,
            'lien_itineraire' => $itineraire,
            'lien_avis' => $d['lien_avis'] ?: null,
            'couleur1' => $d['couleur1'],
            'couleur2' => $d['couleur2'],
            'texte_accent' => $d['texte_accent'],
            'page_url' => $d['page_url'],
            'vcard_url' => $d['vcard_url'],
            // Le QR affiché à l'écran compte ses ouvertures comme celui de la carte imprimée.
            'qr_svg' => $this->qrCode->svgEnLigne($d['page_url'] . '?src=qr'),
        ];
    }

    /** @return array<string, mixed> */
    public function depuisCarte(CarteVisite $carte): array
    {
        $placeId = $carte->getGooglePlaceId();

        return $this->construire([
            'prenom' => $carte->getPrenom() ?? '',
            'nom' => $carte->getNom() ?? '',
            'titre' => $carte->getTitre(),
            'entreprise' => $carte->getEntreprise(),
            'accroche' => $carte->getAccroche(),
            'telephone' => $carte->getTelephoneInternational(),
            'telephone_affiche' => $carte->getTelephoneAffiche(),
            'email' => $carte->getEmail(),
            'site' => $carte->getSite(),
            'rue' => $carte->getRue(),
            'code_postal' => $carte->getCodePostal(),
            'ville' => $carte->getVille(),
            'lien_avis' => $placeId ? 'https://search.google.com/local/writereview?placeid=' . rawurlencode($placeId) : null,
            'photo_url' => $carte->getPhoto() ? '/uploads/cartes/' . $carte->getPhoto() : null,
            'couleur1' => $carte->getCouleurPrincipale(),
            'couleur2' => $carte->getCouleurSecondaire(),
            'texte_accent' => $carte->getTexteSurAccent(),
            'page_url' => $this->urls->generate('app_carte_client', ['slug' => $carte->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL),
            'vcard_url' => $this->urls->generate('app_carte_client_vcard', ['slug' => $carte->getSlug()]),
            'description' => implode(' — ', array_filter([$carte->getNomComplet(), $carte->getTitre(), $carte->getEntreprise()]))
                . '. Ajoutez le contact en un geste.',
        ]);
    }

    /**
     * Fiche contact (vCard 3.0), photo intégrée : le visage s'affiche dans le
     * répertoire de la personne, sur iPhone comme sur Android.
     *
     * @param array{prenom: string, nom: string, entreprise: ?string, titre: ?string, telephone: ?string,
     *     email: ?string, site: ?string, rue: ?string, code_postal: ?string, ville: ?string,
     *     note: ?string, photo_chemin: ?string, nom_fichier: string} $d
     */
    public function vcard(array $d): Response
    {
        $lignes = [
            'BEGIN:VCARD',
            'VERSION:3.0',
            'N:' . self::echapper($d['nom']) . ';' . self::echapper($d['prenom']) . ';;;',
            'FN:' . self::echapper(trim($d['prenom'] . ' ' . $d['nom'])),
        ];
        if ($d['entreprise']) {
            $lignes[] = 'ORG:' . self::echapper($d['entreprise']);
        }
        if ($d['titre']) {
            $lignes[] = 'TITLE:' . self::echapper($d['titre']);
        }
        if ($d['telephone']) {
            $lignes[] = 'TEL;TYPE=CELL,VOICE:' . $d['telephone'];
        }
        if ($d['email']) {
            $lignes[] = 'EMAIL;TYPE=INTERNET,WORK:' . $d['email'];
        }
        if ($d['site']) {
            $lignes[] = 'URL:' . $d['site'];
        }
        if ($d['rue'] || $d['ville'] || $d['code_postal']) {
            $lignes[] = 'ADR;TYPE=WORK:;;' . self::echapper($d['rue'] ?? '') . ';' . self::echapper($d['ville'] ?? '')
                . ';;' . self::echapper($d['code_postal'] ?? '') . ';France';
        }
        if ($d['note']) {
            $lignes[] = 'NOTE:' . self::echapper($d['note']);
        }
        if ($d['photo_chemin'] && is_file($d['photo_chemin'])) {
            $type = str_ends_with(strtolower($d['photo_chemin']), '.png') ? 'PNG' : 'JPEG';
            $lignes[] = 'PHOTO;ENCODING=b;TYPE=' . $type . ':' . base64_encode((string) file_get_contents($d['photo_chemin']));
        }
        $lignes[] = 'END:VCARD';

        $contenu = implode("\r\n", array_map(self::replier(...), $lignes)) . "\r\n";

        $reponse = new Response($contenu);
        $reponse->headers->set('Content-Type', 'text/vcard; charset=utf-8');
        $reponse->headers->set('Content-Disposition', $reponse->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $d['nom_fichier'],
            // Repli ASCII exigé par l'en-tête : « Hélène » → « Helene ».
            (string) preg_replace('/[^A-Za-z0-9._-]/', '', iconv('UTF-8', 'ASCII//TRANSLIT', $d['nom_fichier']) ?: 'contact.vcf'),
        ));

        return $reponse;
    }

    /** Virgules, points-virgules et barres obliques inverses ont un sens en vCard : on les échappe. */
    private static function echapper(string $valeur): string
    {
        return str_replace(['\\', ',', ';', "\n"], ['\\\\', '\\,', '\\;', '\\n'], $valeur);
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

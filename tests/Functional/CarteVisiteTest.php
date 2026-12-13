<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\CarteScan;
use App\Entity\CarteVisite;
use App\Entity\User;
use App\Repository\CarteScanRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Cartes de visite : ma carte (/carte) ne doit pas bouger, celles des clients (/c/{slug})
 * se créent depuis l'admin. ⚠️ La base de test EST la base de dev : chaque test ne
 * touche que les cartes dont le slug commence par « zz-test- », et les supprime.
 *
 * ⚠️ À lancer en www-data : `docker exec -u www-data -e APP_ENV=test delnyx_app php bin/phpunit …`.
 * Lancé en root, le test crée public/uploads/cartes/ au nom de root, et le site ne peut
 * plus y enregistrer de photo (« Permission denied », 12/12/2026).
 */
final class CarteVisiteTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->nettoyer();
    }

    protected function tearDown(): void
    {
        $this->nettoyer();
        parent::tearDown();
    }

    public function testMaCarteResteIntacte(): void
    {
        $this->client->request('GET', '/carte');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Sylvain Schmitt');
        self::assertSelectorTextContains('.role b', 'Delnyx');
        self::assertSelectorExists('.bouton.avis');
        self::assertSelectorCount(4, '.raccourci');
        self::assertSelectorTextContains('footer', 'delnyx.fr');

        $this->client->request('GET', '/carte/contact.vcf');
        self::assertResponseIsSuccessful();
        $vcard = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString("FN:Sylvain Schmitt\r\n", $vcard);
        self::assertStringContainsString('TEL;TYPE=CELL,VOICE:+33678312684', $vcard);
    }

    public function testCreationDepuisLAdminAvecAdresseAutomatiqueEtPhoto(): void
    {
        $admin = $this->admin();
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/admin/cartes/new');
        self::assertResponseIsSuccessful();
        // Réduction dans le navigateur branchée, et filtre qui fait convertir le HEIC par l'iPhone
        self::assertSelectorExists('input[name="carte_visite[fichierPhoto]"][data-controller="photo-reduite"][accept="image/jpeg,image/png"]');

        $form = $crawler->selectButton('Créer la carte')->form([
            'carte_visite[prenom]' => 'Zz-test-Hélène',
            'carte_visite[nom]' => 'Dupré',
            'carte_visite[titre]' => 'Agent immobilier',
            'carte_visite[telephone]' => '06 12 34 56 78',
            'carte_visite[couleurPrincipale]' => '#f59e0b',
            'carte_visite[couleurSecondaire]' => '#facc15',
        ]);
        $form['carte_visite[fichierPhoto]']->upload($this->imageDeTest());
        $this->client->submit($form);
        self::assertResponseRedirects();

        $carte = $this->em->getRepository(CarteVisite::class)->findOneBy(['slug' => 'zz-test-helene-dupre']);
        self::assertNotNull($carte, 'Adresse tirée du prénom et du nom, accents retirés');
        self::assertNotNull($carte->getPhoto());
        $dossier = static::getContainer()->getParameter('kernel.project_dir') . '/public/uploads/cartes/';
        self::assertFileExists($dossier . $carte->getPhoto());
        self::assertFileExists($dossier . 'vcard-' . $carte->getPhoto());
        self::assertSame([400, 400], array_slice((array) getimagesize($dossier . $carte->getPhoto()), 0, 2));

        // Admin : liste, page de fabrication (adresses de la puce et du QR), QR téléchargeable
        $this->client->request('GET', '/admin/cartes/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Zz-test-Hélène Dupré');
        $this->client->request('GET', '/admin/cartes/' . $carte->getId() . '/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '/c/zz-test-helene-dupre?src=nfc');
        $this->client->request('GET', '/admin/cartes/' . $carte->getId() . '/qr.svg');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/svg+xml');
        self::assertStringStartsWith('<?xml', (string) $this->client->getResponse()->getContent());

        // Page publique : ce qui est rempli s'affiche, le reste disparaît
        $this->client->request('GET', '/c/zz-test-helene-dupre');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Zz-test-Hélène Dupré');
        self::assertSelectorNotExists('.bouton.avis');
        self::assertSelectorCount(1, '.raccourci');
        self::assertStringContainsString('--sur-accent: #0b1120', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/c/zz-test-helene-dupre/contact.vcf');
        $vcard = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('TEL;TYPE=CELL,VOICE:+33612345678', $vcard);
        self::assertStringContainsString('PHOTO;ENCODING=b;TYPE=JPEG:', $vcard);
    }

    /**
     * Photo d'iPhone 24 Mpx : sans relever la mémoire, GD faisait planter la page en prod.
     * ⚠️ N'a de valeur qu'avec la limite de la prod : lancer phpunit avec -d memory_limit=128M.
     */
    public function testPhotoDeTelephoneVingtQuatreMegapixels(): void
    {
        $this->client->loginUser($this->admin());
        $chemin = sys_get_temp_dir() . '/carte-test-iphone-' . uniqid() . '.jpg';
        // Fabriquée dans un AUTRE processus : la créer ici consommerait déjà la mémoire testée.
        shell_exec(sprintf(
            '%s -d memory_limit=512M -r %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg('$i = imagecreatetruecolor(5712, 4284); imagejpeg($i, ' . var_export($chemin, true) . ', 80);'),
        ));
        self::assertFileExists($chemin);

        $crawler = $this->client->request('GET', '/admin/cartes/new');
        $form = $crawler->selectButton('Créer la carte')->form([
            'carte_visite[prenom]' => 'Zz-test-Photo',
            'carte_visite[nom]' => 'Iphone',
        ]);
        $form['carte_visite[fichierPhoto]']->upload($chemin);
        $this->client->submit($form);
        @unlink($chemin);

        self::assertResponseRedirects();
        $carte = $this->em->getRepository(CarteVisite::class)->findOneBy(['slug' => 'zz-test-photo-iphone']);
        self::assertNotNull($carte?->getPhoto());
    }

    public function testAdresseUniqueEtFigeeApresLaCreation(): void
    {
        $this->client->loginUser($this->admin());
        $creer = function (): void {
            $crawler = $this->client->request('GET', '/admin/cartes/new');
            self::assertSelectorNotExists('input[name="carte_visite[slug]"]');
            $this->client->submit($crawler->selectButton('Créer la carte')->form([
                'carte_visite[prenom]' => 'Zz-test-Jean',
                'carte_visite[nom]' => 'Martin',
            ]));
            self::assertResponseRedirects();
        };
        $creer();
        $creer();

        $depot = $this->em->getRepository(CarteVisite::class);
        self::assertNotNull($depot->findOneBy(['slug' => 'zz-test-jean-martin']));
        $doublon = $depot->findOneBy(['slug' => 'zz-test-jean-martin-2']);
        self::assertNotNull($doublon, 'Même nom : suffixe -2, pas d\'erreur');

        // Corriger le nom ne déplace pas la carte : l'adresse est dans la puce
        $crawler = $this->client->request('GET', '/admin/cartes/' . $doublon->getId() . '/edit');
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['carte_visite[nom]' => 'Martinez']));
        self::assertResponseRedirects();
        $this->em->clear();
        self::assertSame('zz-test-jean-martin-2', $depot->find($doublon->getId())?->getSlug());
    }

    public function testOuverturesSepareesEntreMaCarteEtCellesDesClients(): void
    {
        $carte = (new CarteVisite())->setSlug('zz-test-compteur')->setPrenom('Zz')->setNom('Compteur');
        $this->em->persist($carte);
        $this->em->flush();

        /** @var CarteScanRepository $scans */
        $scans = $this->em->getRepository(CarteScan::class);
        $depuis = new \DateTimeImmutable('-1 minute');
        $avant = $scans->compterDepuis($depuis);

        $this->client->request('GET', '/c/zz-test-compteur?src=nfc');
        self::assertResponseRedirects('/c/zz-test-compteur');

        self::assertSame(1, $scans->compterDepuis($depuis, $carte)['nfc']);
        self::assertSame($avant, $scans->compterDepuis($depuis), 'Les ouvertures des clients ne s\'ajoutent pas aux miennes');
    }

    public function testAdressesCourtesDesQrImprimes(): void
    {
        $carte = (new CarteVisite())->setSlug('zz-test-court')->setPrenom('Zz')->setNom('Court');
        $this->em->persist($carte);
        $this->em->flush();

        /** @var CarteScanRepository $scans */
        $scans = $this->em->getRepository(CarteScan::class);
        $depuis = new \DateTimeImmutable('-1 minute');
        $avant = $scans->compterDepuis($depuis)['qr'];

        // Ma carte : HTTPS://DELNYX.FR/C → ouverture comptée en QR, puis adresse nue
        $this->client->request('GET', '/C');
        self::assertResponseRedirects('/carte?src=qr');
        $this->client->followRedirect();
        self::assertResponseRedirects('/carte');
        self::assertSame($avant + 1, $scans->compterDepuis($depuis)['qr']);

        // Carte d'un client : le code en majuscules retrouve le slug en minuscules
        $this->client->request('GET', '/C/ZZ-TEST-COURT');
        self::assertResponseRedirects('/c/zz-test-court?src=qr');
        $this->client->followRedirect();
        self::assertResponseRedirects('/c/zz-test-court');
        self::assertSame(1, $scans->compterDepuis($depuis, $carte)['qr']);

        // Les minuscules restent l'adresse des puces, pas un doublon de /C
        $this->client->request('GET', '/c/ZZ-TEST-COURT');
        self::assertResponseStatusCodeSame(404);
    }

    public function testMaCarteRappeleeDansLAdmin(): void
    {
        $this->client->loginUser($this->admin());
        $this->client->request('GET', '/admin/cartes/');
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('h3', 'Ma carte');
        self::assertAnySelectorTextContains('code', '/carte?src=nfc');
        self::assertAnySelectorTextContains('code', '/carte?src=qr');

        $this->client->request('GET', '/admin/cartes/ma-carte/qr.svg');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/svg+xml');
        self::assertStringContainsString('<svg', (string) $this->client->getResponse()->getContent());
    }

    public function testCarteDesactiveeOuInconnue(): void
    {
        $carte = (new CarteVisite())->setSlug('zz-test-inactive')->setPrenom('Zz')->setNom('Inactive')->setActive(false);
        $this->em->persist($carte);
        $this->em->flush();

        $this->client->request('GET', '/c/zz-test-inactive');
        self::assertResponseStatusCodeSame(410);
        self::assertSelectorTextContains('h1', 'plus disponible');

        $this->client->request('GET', '/c/zz-test-qui-nexiste-pas');
        self::assertResponseStatusCodeSame(404);
    }

    private function admin(): User
    {
        foreach ($this->em->getRepository(User::class)->findAll() as $user) {
            if (\in_array('ROLE_ADMIN', $user->getRoles(), true)) {
                return $user;
            }
        }
        self::markTestSkipped('Aucun compte administrateur en base.');
    }

    private function imageDeTest(): string
    {
        $chemin = sys_get_temp_dir() . '/carte-test-' . uniqid() . '.png';
        $image = imagecreatetruecolor(900, 600);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 80, 40));
        imagepng($image, $chemin);
        imagedestroy($image);

        return $chemin;
    }

    private function nettoyer(): void
    {
        $this->em->clear();
        $dossier = static::getContainer()->getParameter('kernel.project_dir') . '/public/uploads/cartes/';
        foreach ($this->em->getRepository(CarteVisite::class)->findAll() as $carte) {
            if (!str_starts_with((string) $carte->getSlug(), 'zz-test-')) {
                continue;
            }
            if ($carte->getPhoto()) {
                @unlink($dossier . $carte->getPhoto());
                @unlink($dossier . 'vcard-' . $carte->getPhoto());
            }
            $this->em->remove($carte);
        }
        $this->em->flush();
    }
}

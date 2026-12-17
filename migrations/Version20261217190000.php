<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Nouvelle grille tarifaire (17/12/2026), alignée sur la concurrence locale.
 *
 * Repère : une agence voisine affiche 360 € la page unique (logo compris) et 800 € le site de 3 à 5
 * pages. Les sites vitrine deviennent une porte d'entrée au prix du marché (les gabarits clients
 * réduisent le temps de production) ; la marge se fait sur la maintenance et les modules.
 *
 * ⚠️ Chaque ligne est ciblée par son NOM EXACT tel qu'il existe en prod. Aucune requête sans
 *    `WHERE nom = …` : le tarif « Aqualize Premium » (abonnement Stripe, catégorie maintenance)
 *    ne doit JAMAIS être touché, c'est lui qui porte la vente de l'abonnement Aqualize.
 * ⚠️ La base de dev n'a pas les mêmes lignes que la prod (pas de « Présence ») : une mise à jour
 *    qui ne trouve pas son nom ne fait rien, sans erreur.
 */
final class Version20261217190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Grille tarifaire 17/12/2026 : sites vitrine et réservation revus, création de logo ajoutée, 1er mois de maintenance offert';
    }

    /** @return list<array{nom:string, prix:string, ordre:int, description:string, caracteristiques:list<string>}> */
    private function tarifs(): array
    {
        return [
            [
                'nom' => 'Site vitrine Présence', 'prix' => '390.00', 'ordre' => 1,
                'description' => "Site d'une page conçu pour présenter votre activité : présentation, services, galerie et contact réunis dans un parcours unique. Idéal pour exister en ligne rapidement, avec la possibilité d'évoluer vers un site multi-pages par la suite.",
                'caracteristiques' => [
                    'Design responsive moderne', 'Page unique structurée en sections', 'Formulaire de contact',
                    'Optimisation SEO de base', 'Mentions légales et RGPD', '2 séries de retouches incluses',
                    'Premier mois de maintenance offert',
                ],
            ],
            [
                'nom' => 'Site vitrine Essentiel', 'prix' => '790.00', 'ordre' => 2,
                'description' => 'Site vitrine de 3 à 5 pages, design personnalisé à votre image, pensé pour être trouvé par les clients près de chez vous.',
                'caracteristiques' => [
                    'Design responsive moderne', '3 à 5 pages personnalisées', 'Formulaire de contact',
                    'Référencement local (Google)', 'Mentions légales et RGPD', '3 séries de retouches incluses',
                    'Premier mois de maintenance offert',
                ],
            ],
            [
                'nom' => 'Site vitrine Premium', 'prix' => '1290.00', 'ordre' => 3,
                'description' => 'Site vitrine complet de 6 à 10 pages, design sur-mesure avec animations, blog intégré et référencement avancé.',
                'caracteristiques' => [
                    'Design sur-mesure avec animations', '6 à 10 pages personnalisées', 'Blog intégré',
                    'Formulaires avancés', 'Référencement avancé et local', 'Intégration Google Analytics',
                    'Mentions légales et RGPD', '5 séries de retouches incluses', 'Hébergement 1ère année offert',
                ],
            ],
            [
                'nom' => 'Module Réservation Simple', 'prix' => '1490.00', 'ordre' => 10,
                'description' => 'Réservation en ligne avec calendrier, gestion de vos disponibilités et confirmations par email.',
                'caracteristiques' => [
                    'Calendrier de disponibilités', 'Réservation en ligne 24h/24',
                    'Confirmation par email au client et à vous', 'Tableau de bord des réservations',
                    'Export des réservations',
                ],
            ],
            [
                'nom' => 'Module Réservation Avancé', 'prix' => '2490.00', 'ordre' => 11,
                'description' => 'Réservation complète avec paiement en ligne, plusieurs prestations et rappels automatiques pour limiter les rendez-vous oubliés.',
                'caracteristiques' => [
                    'Tous les avantages du module Simple', 'Paiement en ligne (Stripe/PayPal)',
                    'Plusieurs prestations et intervenants', 'Rappels automatiques avant le rendez-vous',
                    'Gestion des annulations',
                ],
            ],
        ];
    }

    private const LOGO = [
        'nom' => 'Création de logo', 'prix' => '150.00', 'ordre' => 4,
        'description' => 'Logo conçu pour votre activité, livré dans tous les formats utiles.',
        'caracteristiques' => [
            '2 propositions de logo', '2 séries de retouches incluses',
            'Formats web, réseaux sociaux et impression', 'Fichiers sources fournis',
        ],
    ];

    private const MAINTENANCES = ['Maintenance Essentielle', 'Maintenance Premium'];
    private const MOIS_OFFERT = 'Premier mois offert avec tout site créé par Delnyx';

    public function up(Schema $schema): void
    {
        $q = fn (string $s): string => $this->connection->quote($s);

        foreach ($this->tarifs() as $t) {
            $this->addSql(sprintf(
                'UPDATE tariffs SET prix = %s, ordre = %d, description = %s, caracteristiques = %s, date_modification = NOW() WHERE nom = %s',
                $t['prix'], $t['ordre'], $q($t['description']), $q(implode("\n", $t['caracteristiques'])), $q($t['nom']),
            ));
        }

        $l = self::LOGO;
        $this->addSql(sprintf(
            "INSERT INTO tariffs (nom, categorie, description, prix, unite, actif, ordre, caracteristiques, has_recurrence, date_creation, date_modification)
             SELECT %s, 'site_vitrine', %s, %s, 'forfait', true, %d, %s, false, NOW(), NOW()
             WHERE NOT EXISTS (SELECT 1 FROM tariffs WHERE nom = %s)",
            $q($l['nom']), $q($l['description']), $l['prix'], $l['ordre'], $q(implode("\n", $l['caracteristiques'])), $q($l['nom']),
        ));

        // Maintenances : prix inchangés, on AJOUTE une ligne aux caractéristiques existantes (inconnues
        // d'ici, saisies dans l'admin) — jamais de remplacement, et pas deux fois.
        foreach (self::MAINTENANCES as $nom) {
            $this->addSql(sprintf(
                "UPDATE tariffs SET caracteristiques = COALESCE(NULLIF(TRIM(caracteristiques), '') || E'\\n', '') || %s, date_modification = NOW()
                 WHERE nom = %s AND COALESCE(caracteristiques, '') NOT LIKE %s",
                $q(self::MOIS_OFFERT), $q($nom), $q('%' . self::MOIS_OFFERT . '%'),
            ));
        }
    }

    /**
     * Rétablit les PRIX et DESCRIPTIONS de prod d'avant le 17/12/2026 (relevés sur l'admin) et retire
     * le logo. ⚠️ Les anciennes caractéristiques ne sont pas connues ici : elles restent celles de la
     * nouvelle grille.
     */
    public function down(Schema $schema): void
    {
        $q = fn (string $s): string => $this->connection->quote($s);
        $avant = [
            'Site vitrine Présence' => ['590.00', "Site vitrine d'une page, conçu sur-mesure pour présenter votre activité : présentation, services, galerie et contact réunis dans un parcours unique. Idéal pour exister en ligne rapidement, avec la possibilité d'évoluer vers un site multi-pages par la suite."],
            'Site vitrine Essentiel' => ['1100.00', 'Site vitrine responsive avec 3 à 5 pages, design personnalisé, formulaire de contact et optimisation SEO de base.'],
            'Site vitrine Premium' => ['1800.00', 'Site vitrine complet avec 6 à 10 pages, design sur-mesure, animations, blog intégré et référencement avancé.'],
            'Module Réservation Simple' => ['2500.00', 'Système de réservation en ligne avec calendrier, gestion des disponibilités et notifications email.'],
            'Module Réservation Avancé' => ['2800.00', 'Système complet avec paiement en ligne, gestion multi-services et rappels automatiques.'],
        ];
        foreach ($avant as $nom => [$prix, $description]) {
            $this->addSql(sprintf('UPDATE tariffs SET prix = %s, description = %s, date_modification = NOW() WHERE nom = %s', $prix, $q($description), $q($nom)));
        }
        $this->addSql(sprintf('DELETE FROM tariffs WHERE nom = %s', $q(self::LOGO['nom'])));
    }
}

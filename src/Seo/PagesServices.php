<?php

namespace App\Seo;

/**
 * Les pages de service, une par prestation (08/12/2026).
 *
 * ⚠️ POURQUOI UNE PAGE PAR SERVICE. Une seule page « Services » ne peut se placer que
 * sur une recherche à la fois ; « création site vitrine Haute-Saône » et « logiciel de
 * gestion sur-mesure » sont deux intentions qui ne se partagent pas un titre.
 *
 * ⚠️ RIEN N'EST INVENTÉ ICI. Chaque promesse vient d'un texte déjà publié sur le site
 * (page Services, processus, modalités) : support sous 24-48 h, synchronisation Google
 * Calendar, paiement en ligne en option, 3 pages dans l'offre de base, rendez-vous en
 * présentiel, visio ou téléphone, devis gratuit. Les questions-réponses sont publiées en
 * données structurées FAQPage : Google sanctionne une réponse qui contredit la page.
 * Aucun prix ici : il vit dans le simulateur, alimenté par la base.
 */
final class PagesServices
{
    public const PAGES = [
        'creation-site-vitrine' => [
            'nom'         => 'Création de site vitrine',
            'titre'       => 'Création de site vitrine en Haute-Saône et à Belfort | Delnyx, agence web',
            'description' => 'Création de sites vitrine professionnels pour artisans, commerçants, professions libérales et associations de Haute-Saône, Belfort et Montbéliard. Responsive, optimisé pour Google, devis gratuit.',
            'h1'          => 'Création de site vitrine',
            'accroche'    => 'Votre vitrine sur internet, ouverte 24 h/24, pour les entreprises de Haute-Saône, du Territoire de Belfort et du Doubs.',
            'icone'       => 'lucide:monitor',
            'couleur'     => 'blue',
            'intro'       => [
                "Un site vitrine présente votre activité, vos services et vos coordonnées, et donne à un client qui vous cherche sur Google une raison de vous appeler. C'est souvent le premier contact qu'il aura avec vous : il doit inspirer confiance dès la première seconde.",
                "Que vous soyez artisan, commerçant, profession libérale ou association, je conçois depuis Ronchamp des sites modernes, rapides et lisibles sur téléphone, qui reflètent votre savoir-faire et génèrent des demandes de contact.",
            ],
            'pour'        => ['Artisans', 'Commerçants', 'Professions libérales', 'Associations'],
            'inclus'      => [
                'Design responsive, adapté à tous les écrans',
                'Optimisation pour Google (référencement naturel)',
                'Formulaire de contact sécurisé',
                "3 pages incluses dans l'offre de base",
            ],
            'faq'         => [
                ["Combien coûte un site vitrine ?", "Chaque projet fait l'objet d'un devis gratuit et détaillé, avec un périmètre précis et sans frais cachés. Pour une première estimation immédiate, le simulateur de tarifs du site donne un ordre de grandeur en quelques clics."],
                ["Mon site sera-t-il visible sur Google ?", "Oui : l'optimisation pour Google fait partie de l'offre. Le site est rapide, lisible sur téléphone et structuré pour que Google comprenne votre activité et la zone où vous intervenez."],
                ["Combien de pages comprend l'offre ?", "L'offre de base comprend 3 pages, par exemple accueil, services et contact. Des pages supplémentaires peuvent être ajoutées selon vos besoins."],
                ["Travaillez-vous avec des entreprises hors de Haute-Saône ?", "Oui. Delnyx est installée à Ronchamp et accompagne des entreprises de Haute-Saône, du Territoire de Belfort, du Doubs et de toute la Bourgogne-Franche-Comté. Les échanges se font en présentiel, en visio ou par téléphone."],
            ],
        ],
        'prise-de-rendez-vous-en-ligne' => [
            'nom'         => 'Prise de rendez-vous en ligne',
            'titre'       => 'Prise de rendez-vous en ligne pour professionnels | Delnyx, agence web Haute-Saône',
            'description' => 'Système de réservation en ligne pour médecins, coiffeurs, esthéticiennes, coachs et consultants : vos clients réservent 24 h/24, confirmations automatiques, synchronisation Google Calendar.',
            'h1'          => 'Prise de rendez-vous en ligne',
            'accroche'    => 'Vos clients réservent 24 h/24, vous gagnez le temps passé au téléphone.',
            'icone'       => 'lucide:calendar-check',
            'couleur'     => 'cyan',
            'intro'       => [
                "Un système de réservation en ligne affiche vos disponibilités et laisse vos clients choisir leur créneau eux-mêmes, de jour comme de nuit. Chaque réservation déclenche une confirmation automatique par email, pour vous comme pour eux.",
                "Il s'intègre à votre site existant ou à un nouveau site, et se synchronise avec votre agenda Google : un créneau pris en ligne apparaît dans votre calendrier, sans double saisie.",
            ],
            'pour'        => ['Secteur médical (médecins, dentistes…)', 'Bien-être (coiffeurs, esthéticiennes…)', 'Services (coachs, consultants…)'],
            'inclus'      => [
                'Calendrier en ligne visible par vos clients',
                'Notifications email automatiques',
                'Synchronisation Google Calendar',
                'En option : paiement en ligne à la réservation',
            ],
            'faq'         => [
                ["Mes rendez-vous apparaîtront-ils dans mon agenda ?", "Oui, le système se synchronise avec Google Calendar : chaque réservation en ligne s'ajoute à votre agenda."],
                ["Mes clients sont-ils prévenus de leur rendez-vous ?", "Oui, une confirmation est envoyée automatiquement par email à chaque réservation."],
                ["Peut-on faire payer la réservation en ligne ?", "Oui, le paiement en ligne est disponible en option."],
                ["Combien coûte un système de réservation ?", "Le tarif dépend des fonctionnalités retenues. Le devis est gratuit, et le simulateur de tarifs du site donne une première estimation."],
            ],
        ],
        'application-web-sur-mesure' => [
            'nom'         => 'Application web sur-mesure',
            'titre'       => 'Application web et logiciel de gestion sur-mesure | Delnyx, agence web Haute-Saône',
            'description' => 'Développement d\'applications web sur-mesure pour TPE et PME : gestion de stock, CRM, commandes et livraisons, facturation avec tableaux de bord. Agence web à Ronchamp, Haute-Saône.',
            'h1'          => 'Application web sur-mesure',
            'accroche'    => 'Un outil de gestion qui s\'adapte à votre façon de travailler, et pas l\'inverse.',
            'icone'       => 'lucide:database',
            'couleur'     => 'purple',
            'intro'       => [
                "Quand un tableur ne suffit plus et qu'aucun logiciel du marché ne colle à votre façon de travailler, une application web sur-mesure reprend exactement vos processus : vos étapes, vos documents, vos règles.",
                "Elle s'utilise depuis un simple navigateur, au bureau comme sur le terrain, et peut être partagée entre plusieurs utilisateurs avec des droits différents.",
            ],
            'pour'        => ['Gestion de stock avec alertes', 'CRM simplifié pour le suivi clientèle', 'Gestion des commandes et livraisons', 'Facturation avec tableaux de bord'],
            'inclus'      => [
                'Tableur amélioré ou back-office complet',
                'Multi-utilisateurs',
                'Accessible depuis un navigateur, sur ordinateur, tablette ou téléphone',
                'Conçue avec vous à partir de vos processus',
            ],
            'faq'         => [
                ["Pourquoi une application sur-mesure plutôt qu'un logiciel du marché ?", "Un logiciel du marché vous oblige à adapter votre façon de travailler. Une application sur-mesure reprend vos processus tels qu'ils sont, sans fonctionnalités inutiles."],
                ["Plusieurs personnes peuvent-elles l'utiliser ?", "Oui, les applications sont multi-utilisateurs."],
                ["Comment se déroule un projet ?", "En quatre étapes : analyse de vos besoins, conception et validation avec vous, développement et tests, puis livraison avec une formation à l'outil."],
                ["Combien coûte une application sur-mesure ?", "Chaque projet fait l'objet d'un devis gratuit et détaillé, avec un périmètre précis. La première analyse de vos besoins est gratuite."],
            ],
        ],
        'maintenance-site-internet' => [
            'nom'         => 'Maintenance de site internet',
            'titre'       => 'Maintenance de site internet et support technique | Delnyx, agence web Haute-Saône',
            'description' => 'Contrat de maintenance de site internet : mises à jour de sécurité, sauvegardes automatiques, surveillance, modifications de contenu et support technique sous 24-48 h.',
            'h1'          => 'Maintenance de site internet',
            'accroche'    => 'Votre site à jour, sauvegardé et surveillé, pendant que vous vous occupez de votre métier.',
            'icone'       => 'lucide:shield-check',
            'couleur'     => 'emerald',
            'intro'       => [
                "Un site internet vieillit : les composants qu'il utilise reçoivent des correctifs de sécurité, les contenus changent, et une panne passe parfois inaperçue plusieurs jours. Un contrat de maintenance s'en charge pour vous.",
                "La fréquence et le niveau de service sont adaptés à votre activité : chaque contrat est établi sur-mesure.",
            ],
            'pour'        => ['Sites réalisés par Delnyx', 'Applications de gestion', 'Entreprises sans service informatique'],
            'inclus'      => [
                'Mises à jour de sécurité régulières',
                'Sauvegardes automatiques de vos données',
                'Surveillance du site',
                'Modifications mineures de contenu',
                'Support par email, téléphone ou message, sous 24 à 48 h',
                "Conseils d'évolution et d'amélioration",
            ],
            'faq'         => [
                ["Quel est le délai d'intervention ?", "L'assistance technique répond sous 24 à 48 h, par email, téléphone ou message."],
                ["Mes données sont-elles sauvegardées ?", "Oui, les sauvegardes sont automatiques."],
                ["Puis-je demander des modifications de contenu ?", "Oui, les modifications mineures de contenu font partie du contrat."],
                ["Le contrat est-il le même pour tout le monde ?", "Non : la fréquence et le niveau de service sont adaptés à vos besoins, et chaque contrat est personnalisé."],
            ],
        ],
    ];

    public static function existe(string $slug): bool
    {
        return isset(self::PAGES[$slug]);
    }
}

<?php

namespace App\Seo;

/**
 * Les villes de la page « Zone d'intervention » (08/12/2026).
 *
 * ⚠️ UNE PAGE, PAS UNE PAGE PAR VILLE. Des pages « site internet à Vesoul », « à
 * Belfort »… dont seul le nom change sont des pages satellites que Google déclasse. On en
 * fera une par ville le jour où il y aura un vrai contenu local à y mettre : un client,
 * une réalisation dans cette ville.
 *
 * Distances ROUTIÈRES approximatives depuis Ronchamp, arrondies : elles servent à dire
 * « près de chez vous », pas à facturer un déplacement.
 */
final class ZoneIntervention
{
    public const DEPARTEMENTS = [
        ['nom' => 'Haute-Saône', 'code' => '70', 'villes' => [
            ['nom' => 'Ronchamp', 'km' => 0],
            ['nom' => 'Lure', 'km' => 12],
            ['nom' => 'Luxeuil-les-Bains', 'km' => 30],
            ['nom' => 'Héricourt', 'km' => 25],
            ['nom' => 'Vesoul', 'km' => 45],
        ]],
        ['nom' => 'Territoire de Belfort', 'code' => '90', 'villes' => [
            ['nom' => 'Belfort', 'km' => 20],
            ['nom' => 'Giromagny', 'km' => 20],
            ['nom' => 'Delle', 'km' => 40],
        ]],
        ['nom' => 'Doubs', 'code' => '25', 'villes' => [
            ['nom' => 'Montbéliard', 'km' => 35],
            ['nom' => 'Audincourt', 'km' => 40],
            ['nom' => 'Besançon', 'km' => 95],
        ]],
    ];
}

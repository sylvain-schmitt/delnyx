<?php

declare(strict_types=1);

namespace App\Service;

use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;

/**
 * QR code des cartes de visite, en SVG.
 *
 * Correction d'erreur BASSE exprès : c'est le niveau qui donne le moins de carrés,
 * donc les plus gros à taille égale — décisif sur une carte imprimée en 3D, où un
 * carré de 1,2 mm bave déjà. L'écran d'un téléphone, lui, ne s'abîme pas.
 */
final class CarteQrCode
{
    /** SVG à insérer dans la page (sans déclaration XML). */
    public function svgEnLigne(string $adresse): string
    {
        return $this->ecrire($adresse, 280, 0, true);
    }

    /** Fichier SVG autonome, marge de 2 carrés incluse, pour préparer l'impression. */
    public function svgFichier(string $adresse): string
    {
        return $this->ecrire($adresse, 600, 24, false);
    }

    private function ecrire(string $adresse, int $taille, int $marge, bool $enLigne): string
    {
        $qr = new QrCode(data: $adresse, errorCorrectionLevel: ErrorCorrectionLevel::Low, size: $taille, margin: $marge);

        return (new SvgWriter())->write($qr, options: [
            SvgWriter::WRITER_OPTION_EXCLUDE_XML_DECLARATION => $enLigne,
            SvgWriter::WRITER_OPTION_EXCLUDE_SVG_WIDTH_AND_HEIGHT => $enLigne,
        ])->getString();
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Compteur anonyme des ouvertures de la carte de visite (/carte), par source :
 * puce NFC ou QR code. Aucune donnée personnelle.
 */
final class Version20261210070000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Table carte_scans : ouvertures de la carte de visite NFC / QR';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE carte_scans (id SERIAL NOT NULL, source VARCHAR(8) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE INDEX idx_carte_scans_created_at ON carte_scans (created_at)');
        $this->addSql("COMMENT ON COLUMN carte_scans.created_at IS '(DC2Type:datetime_immutable)'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE carte_scans');
    }
}

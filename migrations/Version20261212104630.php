<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261212104630 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cartes de visite connectées des clients (/c/{slug}) et rattachement des ouvertures à leur carte';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE cartes_visite (id SERIAL NOT NULL, client_id INT DEFAULT NULL, slug VARCHAR(40) NOT NULL, prenom VARCHAR(80) NOT NULL, nom VARCHAR(80) NOT NULL, titre VARCHAR(120) DEFAULT NULL, entreprise VARCHAR(120) DEFAULT NULL, accroche VARCHAR(160) DEFAULT NULL, telephone VARCHAR(30) DEFAULT NULL, email VARCHAR(180) DEFAULT NULL, site VARCHAR(255) DEFAULT NULL, rue VARCHAR(160) DEFAULT NULL, code_postal VARCHAR(10) DEFAULT NULL, ville VARCHAR(100) DEFAULT NULL, google_place_id VARCHAR(255) DEFAULT NULL, photo VARCHAR(255) DEFAULT NULL, couleur_principale VARCHAR(7) NOT NULL, couleur_secondaire VARCHAR(7) NOT NULL, active BOOLEAN NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_B6BEF87B989D9B62 ON cartes_visite (slug)');
        $this->addSql('CREATE INDEX IDX_B6BEF87B19EB6921 ON cartes_visite (client_id)');
        $this->addSql('COMMENT ON COLUMN cartes_visite.created_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN cartes_visite.updated_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('ALTER TABLE cartes_visite ADD CONSTRAINT FK_B6BEF87B19EB6921 FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE carte_scans ADD carte_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE carte_scans ADD CONSTRAINT FK_A20B8688C9C7CEB6 FOREIGN KEY (carte_id) REFERENCES cartes_visite (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX IDX_A20B8688C9C7CEB6 ON carte_scans (carte_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE SCHEMA public');
        $this->addSql('ALTER TABLE carte_scans DROP CONSTRAINT FK_A20B8688C9C7CEB6');
        $this->addSql('ALTER TABLE cartes_visite DROP CONSTRAINT FK_B6BEF87B19EB6921');
        $this->addSql('DROP TABLE cartes_visite');
        $this->addSql('DROP INDEX IDX_A20B8688C9C7CEB6');
        $this->addSql('ALTER TABLE carte_scans DROP carte_id');
    }
}

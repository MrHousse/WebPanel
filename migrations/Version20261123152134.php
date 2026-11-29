<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261123152134 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajout des comptes FTP des sites';
    }

    public function up(Schema $schema): void
    {
        // Ajout du hash du mot de passe FTP des sites (vide pour les sites sans compte FTP)
        $this->addSql('ALTER TABLE site ADD ftp_password_hash VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE site DROP ftp_password_hash');
    }
}

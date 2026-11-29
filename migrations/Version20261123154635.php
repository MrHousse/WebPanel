<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261123154635 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Creation du journal des actions';
    }

    public function up(Schema $schema): void
    {
        // Creation de la table du journal des actions du panel
        $this->addSql('CREATE TABLE action_log (id INT AUTO_INCREMENT NOT NULL, created_at DATETIME NOT NULL, username VARCHAR(180) NOT NULL, action VARCHAR(50) NOT NULL, site_name VARCHAR(30) DEFAULT NULL, success TINYINT NOT NULL, details LONGTEXT DEFAULT NULL, ip_address VARCHAR(45) DEFAULT NULL, INDEX IDX_B2C5F6858B8E8428 (created_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE action_log');
    }
}

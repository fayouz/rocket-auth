<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Groups allowed to sign in to an application (empty: every user)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE oauth_client ADD allowed_groups JSON DEFAULT '[]' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE oauth_client DROP allowed_groups');
    }
}

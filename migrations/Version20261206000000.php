<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Preserve campaign template selections and provenance independently of the reusable template editor.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // Copy the referenced revision bytes and IDs before replacing either foreign key.
        // The new constraints validate both reference sets before cleanup.
        $this->addSql('CREATE TABLE campaign_template_revision LIKE template_version');
        $this->addSql('ALTER TABLE campaign_template_revision ADD CONSTRAINT fk_retained_revision_template FOREIGN KEY (template_id) REFERENCES email_template (id) ON DELETE RESTRICT, ADD CONSTRAINT fk_retained_revision_actor FOREIGN KEY (created_by) REFERENCES app_user (id) ON DELETE SET NULL');
        $this->addSql(<<<'SQL'
INSERT INTO campaign_template_revision
SELECT v.* FROM template_version v
WHERE EXISTS (SELECT 1 FROM campaign c WHERE c.template_version_id = v.id)
   OR EXISTS (SELECT 1 FROM campaign_content_snapshot s WHERE s.template_version_id = v.id)
SQL);
        $this->addSql('ALTER TABLE campaign DROP FOREIGN KEY fk_campaign_template, ADD CONSTRAINT fk_campaign_template_revision FOREIGN KEY (template_version_id) REFERENCES campaign_template_revision (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE campaign_content_snapshot DROP FOREIGN KEY fk_campaign_content_version, ADD CONSTRAINT fk_campaign_content_revision FOREIGN KEY (template_version_id) REFERENCES campaign_template_revision (id) ON DELETE RESTRICT');
        $this->addSql(<<<'SQL'
DELETE v FROM template_version v
INNER JOIN email_template t ON t.id = v.template_id
INNER JOIN template_version newer ON newer.template_id = v.template_id AND newer.version_number > v.version_number
WHERE NOT (v.id <=> t.published_version_id)
SQL);
        if ($this->connection->createSchemaManager()->tablesExist(['product_identity'])) {
            $this->addSql("UPDATE product_identity SET schema_version = '20261206000000' WHERE singleton_key = '1'");
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restore the verified pre-update recovery set.');
    }
}

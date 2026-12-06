<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Make the latest saved template available and reconcile editable campaign selections.';
    }

    public function up(Schema $schema): void
    {
        // MariaDB temporary tables do not commit the migration transaction.
        $this->addSql('DROP TEMPORARY TABLE IF EXISTS saved_template_cutover_proof, saved_template_cutover');
        $fingerprint = $this->fingerprint('v');
        $this->addSql("CREATE TEMPORARY TABLE saved_template_cutover AS
            SELECT t.id AS template_id, t.status = 'archived' AS archived, v.id AS revision_id, $fingerprint AS fingerprint
            FROM email_template t LEFT JOIN template_version v ON v.template_id = t.id
                AND v.version_number = (SELECT MAX(w.version_number) FROM template_version w WHERE w.template_id = t.id)");
        $this->addSql(<<<'SQL'
UPDATE email_template t JOIN saved_template_cutover e ON e.template_id = t.id
SET t.published_version_id = e.revision_id, t.status = IF(e.archived, 'archived', 'published')
WHERE e.revision_id IS NOT NULL
SQL);
        $this->addSql(<<<'SQL'
INSERT INTO campaign_template_revision
SELECT v.* FROM template_version v JOIN saved_template_cutover e ON e.revision_id = v.id AND e.archived = 0
WHERE NOT EXISTS (SELECT 1 FROM campaign_template_revision saved WHERE saved.id = v.id)
  AND EXISTS (SELECT 1 FROM campaign c JOIN campaign_template_revision old ON old.id = c.template_version_id
              WHERE old.template_id = e.template_id AND old.id <> v.id AND c.state IN ('draft','review')
                AND c.approved_at IS NULL AND c.scheduled_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM campaign_content_snapshot s WHERE s.campaign_id = c.id))
SQL);
        $old = $this->fingerprint('previous_revision');
        $retained = $this->fingerprint('next_revision');
        $this->addSql(<<<SQL
UPDATE campaign c
JOIN campaign_template_revision previous_revision ON previous_revision.id = c.template_version_id
JOIN saved_template_cutover e ON e.template_id = previous_revision.template_id AND e.archived = 0
JOIN campaign_template_revision next_revision ON next_revision.id = e.revision_id AND $retained = e.fingerprint
SET c.template_version_id = e.revision_id,
    c.operation_version = c.operation_version + IF($old <> e.fingerprint, 1, 0),
    c.state = IF($old <> e.fingerprint, 'draft', c.state),
    c.updated_at = UTC_TIMESTAMP(6)
WHERE previous_revision.id <> e.revision_id AND c.state IN ('draft','review')
  AND c.approved_at IS NULL AND c.scheduled_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM campaign_content_snapshot s WHERE s.campaign_id = c.id)
SQL);
        // Check the surviving bytes, including image paths and attributes, and
        // the draft cutover before deleting any superseded reusable revisions.
        $this->addSql('CREATE TEMPORARY TABLE saved_template_cutover_proof (verified TINYINT NOT NULL CHECK (verified = 1))');
        $this->addSql(<<<SQL
INSERT INTO saved_template_cutover_proof
SELECT IF(COUNT(*) = 0, 1, 0)
FROM saved_template_cutover e
LEFT JOIN email_template t ON t.id = e.template_id
LEFT JOIN template_version v ON v.id = e.revision_id AND v.template_id = e.template_id
WHERE v.id IS NULL OR NOT (t.published_version_id <=> v.id) OR (t.status = 'archived') <> e.archived
   OR $fingerprint <> e.fingerprint
SQL);
        $this->addSql(<<<'SQL'
INSERT INTO saved_template_cutover_proof
SELECT IF(COUNT(*) = 0, 1, 0)
FROM campaign c
JOIN campaign_template_revision v ON v.id = c.template_version_id
JOIN saved_template_cutover e ON e.template_id = v.template_id AND e.archived = 0
WHERE c.state IN ('draft','review') AND c.approved_at IS NULL AND c.scheduled_at IS NULL
  AND v.id <> e.revision_id AND NOT EXISTS (SELECT 1 FROM campaign_content_snapshot s WHERE s.campaign_id = c.id)
SQL);
        $this->addSql(<<<SQL
DELETE old FROM template_version old
JOIN email_template t ON t.id = old.template_id
JOIN saved_template_cutover e ON e.template_id = t.id AND e.revision_id = t.published_version_id
JOIN template_version v ON v.id = e.revision_id AND $fingerprint = e.fingerprint
WHERE old.id <> v.id
SQL);
        $this->addSql(<<<'SQL'
INSERT INTO saved_template_cutover_proof
SELECT IF(COUNT(*) = 0, 1, 0)
FROM saved_template_cutover e JOIN template_version older ON older.template_id = e.template_id
WHERE older.id <> e.revision_id
SQL);
        $this->addSql('DROP TEMPORARY TABLE saved_template_cutover_proof, saved_template_cutover');
        if ($this->connection->createSchemaManager()->tablesExist(['product_identity'])) {
            $this->addSql("UPDATE product_identity SET schema_version = '20261206100000' WHERE singleton_key = '1'");
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restore the verified pre-update recovery set.');
    }

    private function fingerprint(string $alias): string
    {
        return "SHA2(JSON_ARRAY(HEX($alias.subject),HEX($alias.preheader),HEX($alias.html_body),HEX($alias.text_body),HEX($alias.merge_fields_json),HEX($alias.link_manifest_json)),256)";
    }
}

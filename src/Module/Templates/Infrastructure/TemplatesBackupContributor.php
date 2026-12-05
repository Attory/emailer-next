<?php

declare(strict_types=1);

namespace App\Module\Templates\Infrastructure;

use App\Module\Backup\Application\Contract\BackupContributor;
use Doctrine\DBAL\Connection;

final readonly class TemplatesBackupContributor implements BackupContributor
{
    public function __construct(private Connection $connection, private string $assetDirectory)
    {
    }

    public function tables(): array
    {
        $tables = ['email_template', 'template_version', 'template_asset'];
        if ($this->connection->createSchemaManager()->tablesExist(['campaign_template_revision'])) {
            $tables[] = 'campaign_template_revision';
        } elseif ('DoctrineMigrations\\Version20261025000000' !== $this->connection->fetchOne('SELECT version FROM doctrine_migration_versions ORDER BY version DESC LIMIT 1')) {
            // The signed updater first backs up its exact predecessor schema.
            // A migrated installation must never omit this campaign content.
            throw new \RuntimeException('Campaign template revision storage is missing.');
        }

        return $tables;
    }

    public function assetRoots(): array
    {
        return ['template-assets' => $this->assetDirectory];
    }
}

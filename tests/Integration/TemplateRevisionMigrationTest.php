<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Identity;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Version;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TemplateRevisionMigrationTest extends KernelTestCase
{
    public function testCampaignRowsAndReferencedContentSurviveCleanup(): void
    {
        self::bootKernel();
        $baseline = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $baseline);
        $params = $baseline->getParams();
        self::assertSame('database', $params['host']);
        $server = ['driver' => 'pdo_mysql', 'host' => 'database', 'user' => 'root', 'password' => 'local-root-only'];
        $admin = DriverManager::getConnection($server);
        $database = 'emailer_test_revisions_'.bin2hex(random_bytes(6));
        $admin->executeStatement('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
        $connection = DriverManager::getConnection([...$server, 'dbname' => $database]);
        try {
            $configuration = new Configuration();
            $configuration->addMigrationsDirectory('DoctrineMigrations', \dirname(__DIR__, 2).'/migrations');
            $factory = DependencyFactory::fromConnection(new ExistingConfiguration($configuration), new ExistingConnection($connection));
            $factory->getMetadataStorage()->ensureInitialized();
            $migrate = static function (string $version) use ($factory): void {
                $target = new Version('DoctrineMigrations\\Version'.$version);
                $factory->getMigrator()->migrate($factory->getMigrationPlanCalculator()->getPlanUntilVersion($target), new MigratorConfiguration());
            };
            $migrate('20261025000000');

            $now = Identity::now();
            $template = Identity::uuidV7();
            $connection->insert('email_template', ['id' => $template, 'name' => 'Migration fixture', 'status' => 'published', 'created_at' => $now, 'updated_at' => $now]);
            $versions = [];
            foreach ([1, 2, 3, 4, 5] as $number) {
                $id = Identity::uuidV7();
                $versions[$number] = $id;
                $connection->insert('template_version', [
                    'id' => $id, 'template_id' => $template, 'version_number' => $number, 'subject' => 'Subject '.$number,
                    'preheader' => 1 === $number ? null : 'Preview '.$number, 'html_body' => '<p>Body '.$number.'</p>',
                    'text_body' => 'Body '.$number, 'merge_fields_json' => '[]', 'link_manifest_json' => '[]',
                    'content_sha256' => hash('sha256', 'fixture '.$number), 'created_at' => $now, 'published_at' => 4 === $number ? $now : null,
                ]);
            }
            $connection->update('email_template', ['published_version_id' => $versions[4]], ['id' => $template]);
            foreach (['draft', 'review', 'approved', 'scheduled', 'sending', 'completed'] as $state) {
                $id = Identity::uuidV7();
                $approved = !\in_array($state, ['draft', 'review'], true);
                $connection->insert('campaign', [
                    'id' => $id, 'name' => 'Fixture '.$state, 'template_version_id' => $versions[1], 'state' => $state, 'operation_version' => 7,
                    'created_at' => $now, 'updated_at' => $now, 'approved_at' => $approved ? $now : null,
                    'scheduled_at' => 'scheduled' === $state ? '2099-01-01 00:00:00' : null,
                ]);
                if ($approved) {
                    $connection->insert('campaign_content_snapshot', [
                        'campaign_id' => $id, 'template_version_id' => $versions[2], 'subject' => 'Approved subject',
                        'html_body' => '<p>Approved source differs from template</p>', 'text_body' => 'Exact approved body',
                        'unsubscribe_footer' => 'Synthetic footer', 'merge_fields_json' => '[]', 'link_manifest_json' => '[]',
                        'rsvp_form_schema_json' => '{}', 'content_sha256' => hash('sha256', 'approved source body'),
                        'sender_address' => 'sender@example.test', 'sender_name' => 'Synthetic Sender', 'created_at' => $now,
                    ]);
                }
            }
            $contents = $connection->fetchAllAssociative('SELECT * FROM campaign_content_snapshot ORDER BY campaign_id');
            $campaigns = $connection->fetchAllAssociative('SELECT * FROM campaign ORDER BY id');
            $retained = $connection->fetchAllAssociative('SELECT * FROM template_version WHERE version_number IN (1, 2) ORDER BY version_number');

            $migrate('20261206000000');

            self::assertSame($contents, $connection->fetchAllAssociative('SELECT * FROM campaign_content_snapshot ORDER BY campaign_id'));
            self::assertSame($campaigns, $connection->fetchAllAssociative('SELECT * FROM campaign ORDER BY id'));
            self::assertSame($retained, $connection->fetchAllAssociative('SELECT * FROM campaign_template_revision ORDER BY version_number'));
            self::assertSame([$versions[4], $versions[5]], $connection->fetchFirstColumn('SELECT id FROM template_version ORDER BY version_number'));
        } finally {
            $connection->close();
            $admin->executeStatement('DROP DATABASE `'.$database.'`');
        }
    }
}

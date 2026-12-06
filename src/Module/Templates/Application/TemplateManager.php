<?php

declare(strict_types=1);

namespace App\Module\Templates\Application;

use App\Module\Audit\Application\Contract\AuditRecord;
use App\Module\Audit\Application\Contract\AuditSink;
use App\Module\Identity\Application\Contract\AdministrativeAccessLevel;
use App\Module\Identity\Application\Contract\AdministrativeActor;
use App\Module\Identity\Application\Contract\AdministrativeAuthorization;
use App\Module\Templates\Application\Contract\CampaignTemplatePreparation;
use App\Shared\DeliveryFooter;
use App\Shared\Identity;
use App\Shared\TemplateFields;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * @phpstan-import-type PreparedTemplate from TemplateContentPolicy
 * @phpstan-import-type FormattingNotice from TemplateContentPolicy
 */
final readonly class TemplateManager implements CampaignTemplatePreparation
{
    private const SYNTHETIC = [
        'contact.first_name' => 'Alex',
        'contact.display_name' => 'Alex Example',
        'recipient.first_name' => 'Alex',
        'recipient.greeting' => 'Hello, Alex!',
        'recipient.display_name' => 'Alex Example',
        'campaign.name' => 'Synthetic campaign',
        'unsubscribe_url' => 'https://example.test/r/synthetic/unsubscribe',
        'view_in_browser_url' => 'https://example.test/r/synthetic/view',
        'rsvp_url' => 'https://example.test/r/synthetic/rsvp',
    ];

    public function __construct(
        private Connection $connection,
        private AdministrativeAuthorization $authorization,
        private AuditSink $audit,
        private TemplateContentPolicy $content,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(AdministrativeActor $actor): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.list');

        return $this->connection->fetchAllAssociative('SELECT t.id, t.name, t.status, t.published_version_id, t.updated_at, (SELECT v.id FROM template_version v WHERE v.template_id = t.id ORDER BY v.version_number DESC LIMIT 1) AS latest_version_id FROM email_template t ORDER BY t.updated_at DESC');
    }

    public function create(AdministrativeActor $actor, string $name, string $subject, string $preheader, string $html, string $text): string
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.create');

        return $this->createPrepared($actor, $this->name($name), $subject, $preheader, $this->content->prepare($subject, $preheader, $html, $text))['id'];
    }

    /** @param PreparedTemplate $prepared
     * @return array{id: string, version: string}
     */
    private function createPrepared(AdministrativeActor $actor, string $name, string $subject, string $preheader, array $prepared): array
    {
        $templateId = Identity::uuidV7();

        return $this->connection->transactional(function () use ($actor, $name, $subject, $preheader, $prepared, $templateId): array {
            $now = Identity::now();
            $this->connection->insert('email_template', ['id' => $templateId, 'name' => $name, 'status' => 'draft', 'published_version_id' => null, 'created_at' => $now, 'updated_at' => $now, 'archived_at' => null]);
            $version = $this->insertVersion($actor, $templateId, 1, $subject, $preheader, $prepared);
            $this->audit->append(new AuditRecord($actor->id(), 'template.created', $templateId, 'success'));

            return ['id' => $templateId, 'version' => $version];
        });
    }

    /** @return list<array<string, mixed>> */
    public function versions(AdministrativeActor $actor, string $templateId): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.versions.list');
        $this->assertUuid($templateId);

        return $this->connection->fetchAllAssociative('SELECT id, version_number, subject, preheader, content_sha256, created_at, published_at FROM template_version WHERE template_id = ? ORDER BY version_number DESC', [$templateId]);
    }

    public function addVersion(AdministrativeActor $actor, string $templateId, string $subject, string $preheader, string $html, string $text): string
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.version.create');
        $this->assertUuid($templateId);

        return $this->addPreparedVersion($actor, $templateId, $subject, $preheader, $this->content->prepare($subject, $preheader, $html, $text));
    }

    /** @param PreparedTemplate $prepared */
    private function addPreparedVersion(AdministrativeActor $actor, string $templateId, string $subject, string $preheader, array $prepared): string
    {
        $versionId = '';
        $this->connection->transactional(function () use ($actor, $templateId, $subject, $preheader, $prepared, &$versionId): void {
            $template = $this->connection->fetchAssociative('SELECT status, published_version_id FROM email_template WHERE id = ? FOR UPDATE', [$templateId]);
            if (false === $template || 'archived' === $template['status']) {
                throw new \InvalidArgumentException('Template is unavailable.');
            }
            $storedNumber = $this->connection->fetchOne('SELECT COALESCE(MAX(version_number), 0) FROM template_version WHERE template_id = ?', [$templateId]);
            if (!\is_int($storedNumber) && !(\is_string($storedNumber) && ctype_digit($storedNumber))) {
                throw new \UnexpectedValueException('Template version number is invalid.');
            }
            $number = 1 + (int) $storedNumber;
            $versionId = $this->insertVersion($actor, $templateId, $number, $subject, $preheader, $prepared);
            $this->pruneSuperseded($templateId, $versionId, $template['published_version_id']);
            $this->connection->update('email_template', ['updated_at' => Identity::now()], ['id' => $templateId]);
            $this->audit->append(new AuditRecord($actor->id(), 'template.version.created', $versionId, 'success', ['version_number' => $number]));
        });

        return $versionId;
    }

    public function publish(AdministrativeActor $actor, string $templateId, string $versionId): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.publish');
        $this->assertUuid($templateId);
        $this->assertUuid($versionId);
        $this->connection->transactional(function () use ($actor, $templateId, $versionId): void {
            $template = $this->connection->fetchAssociative('SELECT status FROM email_template WHERE id = ? FOR UPDATE', [$templateId]);
            $version = $this->connection->fetchAssociative('SELECT id, published_at FROM template_version WHERE template_id = ? ORDER BY version_number DESC LIMIT 1 FOR UPDATE', [$templateId]);
            if (false === $template || false === $version || $version['id'] !== $versionId || 'archived' === $template['status']) {
                throw new \InvalidArgumentException('Choose the current template draft to publish.');
            }
            if (null === $version['published_at']) {
                $now = Identity::now();
                $this->connection->update('template_version', ['published_at' => $now], ['id' => $versionId]);
                $this->connection->update('campaign_template_revision', ['published_at' => $now], ['id' => $versionId]);
            }
            $this->connection->update('email_template', ['status' => 'published', 'published_version_id' => $versionId, 'updated_at' => Identity::now()], ['id' => $templateId]);
            $this->pruneSuperseded($templateId, $versionId, $versionId);
            $this->audit->append(new AuditRecord($actor->id(), 'template.published', $templateId, 'success', ['version_id' => $versionId]));
        });
    }

    /** @return array<string, mixed> */
    public function draftInfo(AdministrativeActor $actor, string $id): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.edit.view');
        $this->assertUuid($id);
        $row = $this->connection->fetchAssociative("SELECT t.id, t.name, t.status, v.id AS version_id, v.published_at, v.subject, v.preheader, v.html_body, v.text_body FROM email_template t INNER JOIN template_version v ON v.template_id = t.id WHERE t.id = ? AND t.status <> 'archived' ORDER BY v.version_number DESC LIMIT 1", [$id]);
        if (false === $row) {
            throw new \InvalidArgumentException('Template is unavailable.');
        }

        return $row;
    }

    /** @return array{id: string, version: string, formatting: list<FormattingNotice>, saved_html: string} */
    public function saveDraft(AdministrativeActor $actor, ?string $id, string $name, string $subject, string $preheader, string $html, string $text): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.edit');
        $name = $this->name($name);
        $prepared = $this->content->prepare($subject, $preheader, $html, $text);
        $details = ['formatting' => $prepared['formatting'], 'saved_html' => $prepared['html']];

        return $this->connection->transactional(function () use ($actor, $id, $name, $subject, $preheader, $prepared, $details): array {
            if (null !== $id) {
                $this->assertUuid($id);
                $template = $this->connection->fetchAssociative('SELECT status, name = ? AS same_name FROM email_template WHERE id = ? FOR UPDATE', [$name, $id]);
                if (false === $template || 'archived' === $template['status']) {
                    throw new \InvalidArgumentException('Template is unavailable.');
                }
                if (1 === $template['same_name'] || '1' === $template['same_name']) {
                    $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.version.create');
                    $version = $this->addPreparedVersion($actor, $id, $subject, $preheader, $prepared);
                    $this->audit->append(new AuditRecord($actor->id(), 'template.edited', $id, 'success'));

                    return ['id' => $id, 'version' => $version] + $details;
                }
            }
            $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.create');

            return $this->createPrepared($actor, $name, $subject, $preheader, $prepared) + $details;
        });
    }

    public function duplicate(AdministrativeActor $actor, string $id, string $name): string
    {
        $source = $this->draftInfo($actor, $id);

        return $this->connection->transactional(function () use ($actor, $id, $name, $source): string {
            $newId = $this->create($actor, $name, $this->stringValue($source['subject']), \is_string($source['preheader']) ? $source['preheader'] : '', $this->stringValue($source['html_body']), $this->stringValue($source['text_body']));
            $this->audit->append(new AuditRecord($actor->id(), 'template.duplicated', $newId, 'success', ['source_template' => $id]));

            return $newId;
        });
    }

    /** @return list<array<string, mixed>> */
    public function campaignOptions(AdministrativeActor $actor): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.campaign.options');

        return $this->connection->fetchAllAssociative("SELECT v.id, t.name, v.version_number, t.status, v.published_at FROM email_template t INNER JOIN template_version v ON v.template_id = t.id WHERE t.status <> 'archived' AND v.version_number = (SELECT MAX(v2.version_number) FROM template_version v2 WHERE v2.template_id = t.id) ORDER BY t.name, v.version_number DESC");
    }

    public function prepareContent(AdministrativeActor $actor, string $name, string $subject, string $preheader, string $html): string
    {
        $id = $this->create($actor, $name, $subject, $preheader, $html, '');

        return $this->stringValue($this->versions($actor, $id)[0]['id']);
    }

    public function publishForDraft(AdministrativeActor $actor, string $versionId): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.campaign.publish');
        $this->assertUuid($versionId);
        $id = $this->connection->fetchOne('SELECT template_id FROM template_version WHERE id = ?', [$versionId]);
        if (!\is_string($id)) {
            throw new \InvalidArgumentException('Template is unavailable.');
        }
        $this->publish($actor, $id, $versionId);
    }

    public function retainForCampaign(string $versionId): void
    {
        $this->assertUuid($versionId);
        $revision = $this->connection->fetchAssociative('SELECT * FROM template_version WHERE id = ? LOCK IN SHARE MODE', [$versionId]);
        if (false === $revision) {
            throw new \InvalidArgumentException('That template is no longer selectable. Refresh the template choices.');
        }
        try {
            $this->connection->insert('campaign_template_revision', $revision);
        } catch (UniqueConstraintViolationException $exception) {
            if ($revision['content_sha256'] !== $this->connection->fetchOne('SELECT content_sha256 FROM campaign_template_revision WHERE id = ? LOCK IN SHARE MODE', [$versionId])) {
                throw $exception;
            }
        }
    }

    private function pruneSuperseded(string $templateId, string $currentId, mixed $publishedId): void
    {
        $this->connection->executeStatement('DELETE FROM template_version WHERE template_id = ? AND id <> ? AND NOT (id <=> ?)', [$templateId, $currentId, $publishedId]);
    }

    public function archive(AdministrativeActor $actor, string $templateId): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.archive');
        $this->assertUuid($templateId);
        $this->connection->transactional(function () use ($actor, $templateId): void {
            if (1 !== $this->connection->update('email_template', ['status' => 'archived', 'archived_at' => Identity::now(), 'updated_at' => Identity::now()], ['id' => $templateId])) {
                throw new \InvalidArgumentException('Template is unavailable.');
            }
            $this->audit->append(new AuditRecord($actor->id(), 'template.archived', $templateId, 'success'));
        });
    }

    /** @return array<string, mixed> */
    public function preview(AdministrativeActor $actor, string $versionId): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.preview');
        $this->assertUuid($versionId);
        $version = $this->connection->fetchAssociative('SELECT id, subject, preheader, html_body, text_body FROM template_version WHERE id = ?', [$versionId]);
        if (false === $version) {
            throw new \InvalidArgumentException('Template version is unavailable.');
        }

        return $this->renderPreview($version);
    }

    /** @return array<string, mixed> */
    public function previewDraft(AdministrativeActor $actor, string $subject, string $preheader, string $html, string $text): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.preview');
        $subject = '' === trim($subject) ? 'Untitled template' : $subject;
        $prepared = $this->content->prepare($subject, $preheader, $html, $text);

        return $this->renderPreview(['subject' => $subject, 'preheader' => $preheader, 'html_body' => $prepared['html'], 'text_body' => $prepared['text'], 'formatting' => $prepared['formatting'], 'prepared_html' => $prepared['html']]);
    }

    /**
     * @param array<string, mixed> $version
     *
     * @return array<string, mixed>
     */
    private function renderPreview(array $version): array
    {
        $version['subject'] = $this->renderText($this->stringValue($version['subject']));
        $version['preheader'] = $this->renderText(null === $version['preheader'] ? '' : $this->stringValue($version['preheader']));
        $source = $this->stringValue($version['html_body']);
        [$version['html_body'], $version['text_body']] = DeliveryFooter::append(
            $source,
            $this->stringValue($version['text_body']),
            $this->content->renderHtml($source, self::SYNTHETIC),
            $this->renderText($this->stringValue($version['text_body'])),
            '',
            self::SYNTHETIC['unsubscribe_url'],
        );

        return $version;
    }

    public function fakeTest(AdministrativeActor $actor, string $versionId): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'templates.test.fake');
        $this->preview($actor, $versionId);
        $this->audit->append(new AuditRecord($actor->id(), 'template.test.validated', $versionId, 'success', ['transport' => 'fake_only']));
    }

    /** @param PreparedTemplate $prepared */
    private function insertVersion(AdministrativeActor $actor, string $templateId, int $number, string $subject, string $preheader, array $prepared): string
    {
        $id = Identity::uuidV7();
        $digest = hash('sha256', implode("\0", [$subject, $preheader, $prepared['html'], $prepared['text'], json_encode($prepared['fields'], JSON_THROW_ON_ERROR), json_encode($prepared['links'], JSON_THROW_ON_ERROR)]));
        $this->connection->insert('template_version', [
            'id' => $id,
            'template_id' => $templateId,
            'version_number' => $number,
            'subject' => $subject,
            'preheader' => '' === trim($preheader) ? null : $preheader,
            'html_body' => $prepared['html'],
            'text_body' => $prepared['text'],
            'merge_fields_json' => json_encode($prepared['fields'], JSON_THROW_ON_ERROR),
            'link_manifest_json' => json_encode($prepared['links'], JSON_THROW_ON_ERROR),
            'content_sha256' => $digest,
            'created_by' => $actor->id(),
            'created_at' => Identity::now(),
            'published_at' => null,
        ]);

        return $id;
    }

    private function renderText(string $value): string
    {
        return TemplateFields::render($value, self::SYNTHETIC, false);
    }

    private function name(string $name): string
    {
        $name = trim($name);
        if ('' === $name || 160 < mb_strlen($name, 'UTF-8') || 1 === preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new \InvalidArgumentException('Template name is invalid.');
        }

        return $name;
    }

    private function assertUuid(string $id): void
    {
        if (1 !== preg_match('/^[0-9a-f-]{36}$/', $id)) {
            throw new \InvalidArgumentException('Identifier is invalid.');
        }
    }

    private function stringValue(mixed $value): string
    {
        if (!\is_string($value)) {
            throw new \UnexpectedValueException('Database text value is invalid.');
        }

        return $value;
    }
}

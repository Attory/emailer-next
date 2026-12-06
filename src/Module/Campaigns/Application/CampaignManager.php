<?php

declare(strict_types=1);

namespace App\Module\Campaigns\Application;

use App\Module\Audit\Application\Contract\AuditRecord;
use App\Module\Audit\Application\Contract\AuditSink;
use App\Module\Campaigns\Application\Contract\SendingGate;
use App\Module\Configuration\Application\Contract\DeliveryConfiguration;
use App\Module\Contacts\Application\Contract\AudienceProvider;
use App\Module\Contacts\Application\Contract\CampaignAudiencePreparation;
use App\Module\Delivery\Application\Contract\CampaignDeliveryGateway;
use App\Module\Identity\Application\Contract\AdministrativeAccessLevel;
use App\Module\Identity\Application\Contract\AdministrativeActor;
use App\Module\Identity\Application\Contract\AdministrativeAuthorization;
use App\Module\Templates\Application\Contract\CampaignTemplatePreparation;
use App\Module\Templates\Application\Contract\PublishedTemplateProvider;
use App\Shared\EmailAddress;
use App\Shared\Identity;
use Doctrine\DBAL\Connection;

final readonly class CampaignManager implements Contract\CampaignUpdateStatus
{
    public function __construct(
        private Connection $connection,
        private AdministrativeAuthorization $authorization,
        private AuditSink $audit,
        private AudienceProvider $audiences,
        private CampaignAudiencePreparation $uploads,
        private PublishedTemplateProvider $templates,
        private CampaignTemplatePreparation $preparation,
        private DeliveryConfiguration $configuration,
        private CampaignDeliveryGateway $delivery,
        private SendingGate $sendingGate,
        private CampaignRecipientCsv $recipientCsv,
        private ?\App\Shared\UpdateDeliveryState $updateState = null,
        private ?\App\Shared\MaintenanceOperationLock $maintenance = null,
    ) {
    }

    /** @param list<string> $ids
     * @return list<string>
     */
    public function stillSending(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        if (1000 < \count($ids)) {
            throw new \InvalidArgumentException('Update campaign status exceeds its bounded scope.');
        }
        $placeholders = implode(',', array_fill(0, \count($ids), '?'));
        $rows = $this->connection->fetchFirstColumn("SELECT id FROM campaign WHERE state='sending' AND id IN ($placeholders)", $ids);
        $result = [];
        foreach ($rows as $id) {
            if (!\is_string($id)) {
                throw new \UnexpectedValueException('Campaign update identity is unavailable.');
            }
            $result[] = $id;
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    public function list(AdministrativeActor $actor): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Auditor, 'campaign.list');

        return $this->connection->fetchAllAssociative("SELECT c.id, c.name, c.state, c.scheduled_at, c.approved_at, c.updated_at, COALESCE(a.recipient_count, (SELECT COUNT(*) FROM campaign_audience_recipient ar WHERE ar.campaign_id = c.id)) recipient_count, SUM(r.state = 'accepted') accepted_count, SUM(r.state IN ('permanent_failure', 'ambiguous')) failure_count FROM campaign c LEFT JOIN campaign_audience_snapshot a ON a.campaign_id = c.id LEFT JOIN campaign_recipient r ON r.campaign_id = c.id GROUP BY c.id, c.name, c.state, c.scheduled_at, c.approved_at, c.updated_at, a.recipient_count ORDER BY c.updated_at DESC");
    }

    /** @return array{templates: list<array<string, mixed>>, lists: list<array<string, mixed>>} */
    public function options(AdministrativeActor $actor): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.options');

        return [
            'templates' => $this->connection->fetchAllAssociative("SELECT v.id, t.name, v.version_number FROM email_template t INNER JOIN template_version v ON v.id = t.published_version_id WHERE t.status = 'published' ORDER BY t.name"),
            'lists' => $this->connection->fetchAllAssociative('SELECT l.id, l.name, COUNT(m.contact_id) member_count FROM contact_list l LEFT JOIN list_membership m ON m.list_id = l.id WHERE l.archived_at IS NULL GROUP BY l.id, l.name ORDER BY l.name'),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(AdministrativeActor $actor, string $id): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Auditor, 'campaign.view');
        $this->uuid($id);
        $row = $this->connection->fetchAssociative('SELECT c.*, COALESCE(a.recipient_count, (SELECT COUNT(*) FROM campaign_audience_recipient ar WHERE ar.campaign_id = c.id)) recipient_count, a.audience_sha256, t.name template_name, v.version_number template_version, v.published_at template_published_at, t.status template_status, s.open_tracking snapshot_open_tracking, s.click_tracking snapshot_click_tracking, s.rsvp_enabled snapshot_rsvp_enabled, s.rsvp_repeat_policy snapshot_rsvp_repeat_policy, s.subject snapshot_subject, s.sender_name snapshot_sender_name, s.sender_address snapshot_sender_address, s.reply_to_address snapshot_reply_to_address, s.one_click_dkim_confirmed snapshot_one_click_dkim_confirmed, a.recipient_count snapshot_recipient_count FROM campaign c LEFT JOIN campaign_template_revision v ON v.id = c.template_version_id LEFT JOIN email_template t ON t.id = v.template_id LEFT JOIN campaign_audience_snapshot a ON a.campaign_id = c.id LEFT JOIN campaign_content_snapshot s ON s.campaign_id = c.id WHERE c.id = ?', [$id]);
        if (false === $row) {
            throw new \InvalidArgumentException('Campaign is unavailable.');
        }
        $approved = null !== $row['approved_at'];
        $row['approved_summary'] = null;
        if ($approved) {
            if (!\is_string($row['snapshot_subject']) || !\is_string($row['snapshot_sender_name'])
                || !\is_string($row['snapshot_sender_address']) || !is_numeric($row['snapshot_recipient_count'])
                || (null !== $row['snapshot_reply_to_address'] && !\is_string($row['snapshot_reply_to_address']))
            ) {
                throw new \UnexpectedValueException('Approved campaign snapshot is unavailable.');
            }
            $row['approved_summary'] = [
                'subject' => $row['snapshot_subject'],
                'sender_name' => $row['snapshot_sender_name'],
                'sender_address' => $row['snapshot_sender_address'],
                'reply_to_address' => $row['snapshot_reply_to_address'],
                'recipient_count' => $this->intValue($row['snapshot_recipient_count']),
            ];
        }
        $row['delivery_counts'] = $this->connection->fetchAllAssociative('SELECT state, COUNT(*) count FROM campaign_recipient WHERE campaign_id = ? GROUP BY state ORDER BY state', [$id]);
        $row['latest_test'] = $this->connection->fetchAssociative('SELECT state, failure_class, requested_at, accepted_at, draft_version FROM campaign_test_delivery WHERE campaign_id = ? ORDER BY requested_at DESC LIMIT 1', [$id]);
        if (\is_array($row['latest_test'])) {
            $row['latest_test']['current_revision'] = !\in_array($row['state'], ['draft', 'review'], true) || $this->intValue($row['latest_test']['draft_version']) === $this->intValue($row['operation_version']);
        }
        // After approval, list membership and current contact details are no longer the audience.
        if ($approved || 'campaign_owned' === $row['audience_model']) {
            $audience = $this->connection->fetchAssociative('SELECT COUNT(*) selected_count, COUNT(s.suppression_id) suppressed_count FROM campaign_audience_recipient a LEFT JOIN suppression_match s ON s.email_match_key = LOWER(a.email_canonical) WHERE a.campaign_id = ?', [$id]);
        } else {
            $audience = $this->connection->fetchAssociative("SELECT COUNT(DISTINCT c.id) selected_count, COUNT(DISTINCT CASE WHEN s.suppression_id IS NOT NULL THEN c.id END) suppressed_count FROM campaign_list_selection x INNER JOIN contact_list l ON l.id = x.list_id AND l.archived_at IS NULL INNER JOIN list_membership m ON m.list_id = l.id INNER JOIN contact c ON c.id = m.contact_id AND c.status = 'active' AND c.archived_at IS NULL LEFT JOIN suppression_match s ON s.email_match_key = LOWER(c.email_canonical) WHERE x.campaign_id = ?", [$id]);
        }
        $selected = $approved ? $this->intValue($row['snapshot_recipient_count']) : (false === $audience ? 0 : $this->intValue($audience['selected_count']));
        $suppressed = false === $audience ? 0 : $this->intValue($audience['suppressed_count']);
        $configuration = $this->configuration->current();
        $row['selected_lists'] = $this->connection->fetchFirstColumn('SELECT list_id FROM campaign_list_selection WHERE campaign_id = ?', [$id]);
        $row['delivery_limits'] = $this->deliveryLimits();
        $row['effective_rate'] = min($configuration['messages_per_minute'], null === $row['messages_per_minute'] ? $configuration['messages_per_minute'] : $this->intValue($row['messages_per_minute']));
        $row['progress'] = $this->progress($actor, $id);
        $openTracking = is_numeric($row['snapshot_open_tracking']) ? 1 === $this->intValue($row['snapshot_open_tracking']) : $configuration['open_tracking'];
        $clickTracking = is_numeric($row['snapshot_click_tracking']) ? 1 === $this->intValue($row['snapshot_click_tracking']) : $configuration['click_tracking'];
        $timeZone = $this->connection->fetchOne("SELECT time_zone FROM organisation_settings WHERE singleton_key = '1'");
        $row['review'] = [
            'selected_count' => $selected,
            'suppressed_count' => $suppressed,
            'eligible_count' => max(0, $selected - $suppressed),
            'sender_address' => $approved ? $row['snapshot_sender_address'] : $configuration['sender_address'],
            'sender_name' => $approved ? $row['snapshot_sender_name'] : $configuration['sender_name'],
            'one_click' => ($approved ? 1 === $this->intValue($row['snapshot_one_click_dkim_confirmed']) : $configuration['one_click_dkim_confirmed']) ? 'Enabled by provider DKIM attestation' : 'Disabled',
            'tracking' => $openTracking || $clickTracking ? \sprintf('Open: %s; click: %s', $openTracking ? 'on' : 'off', $clickTracking ? 'on' : 'off') : 'Off',
            'rsvp' => (is_numeric($row['snapshot_rsvp_enabled']) ? 1 === $this->intValue($row['snapshot_rsvp_enabled']) : 1 === $this->intValue($row['rsvp_enabled'])) ? 'Enabled; repeat policy: '.(\is_string($row['snapshot_rsvp_repeat_policy']) ? $row['snapshot_rsvp_repeat_policy'] : $configuration['rsvp_repeat_policy']) : 'Off',
            'time_zone' => \is_string($timeZone) && '' !== $timeZone ? $timeZone : 'UTC',
        ];

        $row['can_test'] = null !== $row['template_published_at'] && 'published' === $row['template_status'];
        $missing = [];
        if (!\is_string($row['name']) || '' === trim($row['name'])) {
            $missing[] = 'Add a campaign name.';
        }
        if (!$row['can_test']) {
            $missing[] = 'Choose a published template. Create and explicitly publish it in Templates first.';
        }
        if ($selected - $suppressed < 1) {
            $missing[] = 'Add at least one eligible recipient.';
        }
        $row['missing_for_review'] = $missing;
        $row['can_review'] = [] === $missing;

        return $row;
    }

    /** @return array{messages_per_minute: int, concurrency: int, retry_limit: int, max_campaign_size: int, domain_rate: int} */
    public function deliveryLimits(): array
    {
        $configuration = $this->configuration->current();

        return ['messages_per_minute' => $configuration['messages_per_minute'], 'concurrency' => $configuration['concurrency'], 'retry_limit' => $configuration['retry_limit'], 'max_campaign_size' => $configuration['max_campaign_size'], 'domain_rate' => max(1, (int) ceil($configuration['messages_per_minute'] / 2))];
    }

    /** @return array{state: string, total: int, processed: int, percent: int, counts: array<string, int>, test_state: string, refreshed_at: string} */
    public function progress(AdministrativeActor $actor, string $id): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Auditor, 'campaign.progress');
        $this->uuid($id);
        $state = $this->connection->fetchOne('SELECT state FROM campaign WHERE id = ?', [$id]);
        if (!\is_string($state)) {
            throw new \InvalidArgumentException('Campaign is unavailable.');
        }
        $counts = array_fill_keys(['pending', 'processing', 'retry', 'accepted', 'permanent_failure', 'ambiguous', 'suppressed', 'cancelled'], 0);
        foreach ($this->connection->fetchAllAssociative('SELECT state, COUNT(*) count FROM campaign_recipient WHERE campaign_id = ? GROUP BY state', [$id]) as $row) {
            if (\is_string($row['state']) && \array_key_exists($row['state'], $counts)) {
                $counts[$row['state']] = $this->intValue($row['count']);
            }
        }
        $total = array_sum($counts);
        $processed = $counts['accepted'] + $counts['permanent_failure'] + $counts['ambiguous'] + $counts['suppressed'] + $counts['cancelled'];

        $test = $this->connection->fetchAssociative('SELECT t.state, t.draft_version, c.operation_version FROM campaign_test_delivery t INNER JOIN campaign c ON c.id = t.campaign_id WHERE t.campaign_id = ? ORDER BY t.requested_at DESC LIMIT 1', [$id]);
        $testState = false !== $test && \is_string($test['state']) ? $test['state'] : 'Not run';
        if (false !== $test && \in_array($state, ['draft', 'review'], true) && $this->intValue($test['draft_version']) !== $this->intValue($test['operation_version'])) {
            $testState .= ' (previous revision; send a fresh test)';
        }

        return ['state' => $state, 'total' => $total, 'processed' => $processed, 'percent' => 0 === $total ? 0 : (int) floor(100 * $processed / $total), 'counts' => $counts, 'test_state' => $testState, 'refreshed_at' => Identity::now()];
    }

    public function configureRate(AdministrativeActor $actor, string $id, ?int $rate): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.rate.configure');
        $this->uuid($id);
        $this->validateRate($rate);
        $this->connection->transactional(function () use ($actor, $id, $rate): void {
            $row = $this->connection->fetchAssociative('SELECT state FROM campaign WHERE id = ? FOR UPDATE', [$id]);
            if (false === $row || !\in_array($row['state'], ['draft', 'paused'], true)) {
                throw new \DomainException('Change the sending rate while the campaign is a draft or paused.');
            }
            // Keep the current window count; changing a limit cannot grant another burst.
            $this->connection->update('campaign', ['messages_per_minute' => $rate, 'updated_at' => Identity::now()], ['id' => $id]);
            $this->audit->append(new AuditRecord($actor->id(), 'campaign.rate.configured', $id, 'success', ['messages_per_minute' => $rate]));
        });
    }

    /** @param list<string> $listIds */
    public function updateDraft(AdministrativeActor $actor, string $id, string $name, string $versionId, array $listIds, ?int $rate): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.draft.update');
        $this->uuid($id);
        $this->validateRate($rate);
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > 160 || 1 === preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new \InvalidArgumentException('Enter a campaign name of 1–160 characters.');
        }
        $listIds = array_values(array_unique($listIds));
        $this->connection->transactional(function () use ($actor, $id, $name, $versionId, $listIds, $rate): void {
            $draft = $this->connection->fetchAssociative('SELECT state, template_version_id, audience_model FROM campaign WHERE id = ? FOR UPDATE', [$id]);
            if (false === $draft || !\in_array($draft['state'], ['draft', 'review'], true)) {
                throw new \DomainException('Only unapproved drafts can be edited.');
            }
            if ($versionId !== $draft['template_version_id']) {
                $this->preparation->publishForDraft($actor, $versionId);
                $this->preparation->retainForCampaign($versionId);
            } else {
                $this->templates->get($versionId, retained: true);
            }
            if ('campaign_owned' === $draft['audience_model']) {
                if ([] !== $listIds) {
                    throw new \DomainException('Campaign-owned recipients cannot be replaced with reusable lists.');
                }
            } else {
                $this->audiences->snapshot($listIds);
            }
            $this->connection->delete('campaign_list_selection', ['campaign_id' => $id]);
            foreach ($listIds as $listId) {
                $this->connection->insert('campaign_list_selection', ['campaign_id' => $id, 'list_id' => $listId]);
            }
            $this->connection->update('campaign', ['name' => $name, 'template_version_id' => $versionId, 'messages_per_minute' => $rate, 'state' => 'draft', 'updated_at' => Identity::now()], ['id' => $id]);
            $this->connection->executeStatement('UPDATE campaign SET operation_version = operation_version + 1 WHERE id = ?', [$id]);
            $this->audit->append(new AuditRecord($actor->id(), 'campaign.draft.updated', $id, 'success', ['list_count' => \count($listIds), 'test_invalidated' => true]));
        });
    }

    private function validateRate(?int $rate): void
    {
        if (null !== $rate && ($rate < 1 || $rate > 600)) {
            throw new \InvalidArgumentException('Use 1–600 messages per minute, or leave blank to use the installation limit.');
        }
    }

    /** @param list<string> $listIds */
    public function create(AdministrativeActor $actor, string $name, string $templateVersionId, array $listIds): string
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.create');
        $name = trim($name);
        if ('' === $name || 160 < mb_strlen($name) || 1 === preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new \InvalidArgumentException('Campaign name is invalid.');
        }
        $listIds = array_values(array_unique($listIds));
        $this->audiences->snapshot($listIds);
        $id = Identity::uuidV7();
        $this->connection->transactional(function () use ($actor, $id, $name, $templateVersionId, $listIds): void {
            $this->templates->get($templateVersionId);
            $this->preparation->retainForCampaign($templateVersionId);
            $now = Identity::now();
            $this->connection->insert('campaign', ['id' => $id, 'name' => $name, 'template_version_id' => $templateVersionId, 'state' => 'draft', 'scheduled_at' => null, 'approved_at' => null, 'approved_by' => null, 'approval_waived_test' => 0, 'rsvp_enabled' => 0, 'operation_version' => 1, 'created_by' => $actor->id(), 'created_at' => $now, 'updated_at' => $now]);
            foreach ($listIds as $listId) {
                $this->connection->insert('campaign_list_selection', ['campaign_id' => $id, 'list_id' => $listId]);
            }
            $this->audit->append(new AuditRecord($actor->id(), 'campaign.created', $id, 'success', ['list_count' => \count($listIds)]));
        });

        return $id;
    }

    /** @param list<string> $listIds
     * @param array{name: string, subject: string, preheader: string, html: string}|null          $content
     * @param array{name: string, source: string, mode: string, mapping: array<string, int>}|null $audience
     *
     * @return array{id: string, import_id: ?string}
     */
    public function prepareDraft(AdministrativeActor $actor, string $name, string $version, array $listIds, ?array $content = null, ?array $audience = null, ?int $rate = null): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.prepare');

        $this->validateRate($rate);

        return $this->connection->transactional(function () use ($actor, $name, $version, $listIds, $content, $audience, $rate): array {
            $importId = null;
            try {
                if (null !== $content) {
                    $version = $this->preparation->prepareContent($actor, $content['name'], $content['subject'], $content['preheader'], $content['html']);
                }
                $this->preparation->publishForDraft($actor, $version);
                if (null !== $audience) {
                    $import = $this->uploads->prepareImport($actor, $audience['name'], $audience['source'], $audience['mode'], $audience['mapping']);
                    if (!\is_string($import['id']) || !\is_string($import['list_id'])) {
                        throw new \UnexpectedValueException('Prepared audience is invalid.');
                    }
                    $importId = $import['id'];
                    $listIds = [$import['list_id']];
                }

                $id = $this->create($actor, $name, $version, $listIds);
                $this->configureRate($actor, $id, $rate);

                return ['id' => $id, 'import_id' => $importId];
            } catch (\Throwable $exception) {
                if (null !== $importId) {
                    $this->uploads->discardPreparedFiles($actor, $importId);
                }
                throw $exception;
            }
        });
    }

    /** Save incomplete business state without publishing content, taking approval snapshots or dispatching work.
     * @param list<string>       $listIds
     * @param array<string, int> $csvMapping
     *
     * @return array{id: string, csv_counts: array{total: int, imported: int, duplicate: int, invalid: int, suppressed: int}|null}
     */
    public function saveDraft(AdministrativeActor $actor, ?string $id, string $name, string $version, ?int $rate, ?string $csvPath = null, array $listIds = [], bool $campaignOwned = false, string $csvMode = 'headered', array $csvMapping = []): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.draft.save');
        $name = trim($name);
        if (mb_strlen($name) > 160 || 1 === preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new \InvalidArgumentException('Enter a campaign name of up to 160 characters without control characters.');
        }
        $this->validateRate($rate);
        if ('' !== $version && !\in_array($version, array_column($this->preparation->campaignOptions($actor), 'id'), true)) {
            // Keep a previously selected immutable version, even if it is no longer the newest.
            if (null === $id || $version !== $this->connection->fetchOne('SELECT template_version_id FROM campaign WHERE id = ?', [$id])) {
                throw new \InvalidArgumentException('That template is no longer selectable. Refresh the template choices and select an available version.');
            }
        }
        $listIds = array_values(array_unique($listIds));
        if ($campaignOwned && [] !== $listIds) {
            throw new \InvalidArgumentException('Choose campaign CSV recipients or reusable lists, not both.');
        }
        if ([] !== $listIds) {
            $this->audiences->snapshot($listIds);
        }

        return $this->connection->transactional(function () use ($actor, $id, $name, $version, $rate, $csvPath, $listIds, $campaignOwned, $csvMode, $csvMapping): array {
            $now = Identity::now();
            if (null === $id) {
                if ('' !== $version) {
                    $this->preparation->retainForCampaign($version);
                }
                $id = Identity::uuidV7();
                $row = ['id' => $id, 'name' => $name, 'template_version_id' => '' === $version ? null : $version, 'state' => 'draft', 'operation_version' => 1, 'created_by' => $actor->id(), 'created_at' => $now, 'updated_at' => $now, 'messages_per_minute' => $rate];
                $row['audience_model'] = $campaignOwned ? 'campaign_owned' : 'list';
                $this->connection->insert('campaign', $row);
            } else {
                $this->uuid($id);
                $current = $this->connection->fetchAssociative('SELECT state, template_version_id FROM campaign WHERE id = ? FOR UPDATE', [$id]);
                if (false === $current || !\in_array($current['state'], ['draft', 'review'], true) || false !== $this->connection->fetchOne('SELECT 1 FROM campaign_content_snapshot WHERE campaign_id = ?', [$id])) {
                    throw new \DomainException('Only unapproved campaign drafts can be changed. The saved campaign is unchanged.');
                }
                $storedModel = $this->connection->fetchOne('SELECT audience_model FROM campaign WHERE id = ?', [$id]);
                if (($campaignOwned ? 'campaign_owned' : 'list') !== $storedModel) {
                    throw new \DomainException('Keep this campaign’s existing recipient type. Its audience provenance cannot be changed.');
                }
                if ('' !== $version && $version !== $current['template_version_id']) {
                    $this->preparation->retainForCampaign($version);
                }
                $this->connection->update('campaign', ['name' => $name, 'template_version_id' => '' === $version ? null : $version, 'messages_per_minute' => $rate, 'state' => 'draft', 'updated_at' => $now], ['id' => $id]);
                $this->connection->executeStatement('UPDATE campaign SET operation_version = operation_version + 1 WHERE id = ?', [$id]);
            }
            if (!$campaignOwned) {
                $this->connection->delete('campaign_list_selection', ['campaign_id' => $id]);
                foreach ($listIds as $listId) {
                    $this->connection->insert('campaign_list_selection', ['campaign_id' => $id, 'list_id' => $listId]);
                }
            }
            $csvCounts = null;
            if (null !== $csvPath) {
                $csvCounts = $this->recipientCsv->replace($actor, $id, $csvPath, $csvMode, $csvMapping);
            }
            $this->audit->append(new AuditRecord($actor->id(), 'campaign.draft.saved', $id, 'success', ['incomplete' => '' === $version || '' === $name]));

            return ['id' => $id, 'csv_counts' => $csvCounts];
        });
    }

    public function configureRsvp(AdministrativeActor $actor, string $id, bool $enabled): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.rsvp.configure');
        $this->uuid($id);
        $this->connection->transactional(function () use ($actor, $id, $enabled): void {
            $updated = $this->connection->executeStatement("UPDATE campaign SET rsvp_enabled = ?, operation_version = operation_version + 1, updated_at = ? WHERE id = ? AND state = 'draft'", [$enabled ? 1 : 0, Identity::now(), $id]);
            if (1 !== $updated) {
                throw new \DomainException('Campaign RSVP can only be configured while draft.');
            }
            $this->audit->append(new AuditRecord($actor->id(), 'campaign.rsvp.configured', $id, 'success', ['enabled' => $enabled]));
        });
    }

    public function submitForReview(AdministrativeActor $actor, string $id): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.review.submit');
        $this->uuid($id);
        $this->connection->transactional(function () use ($actor, $id): void {
            $draft = $this->connection->fetchAssociative('SELECT name, template_version_id FROM campaign WHERE id = ? FOR UPDATE', [$id]);
            if (false === $draft || '' === trim(\is_string($draft['name']) ? $draft['name'] : '') || !\is_string($draft['template_version_id'])) {
                throw new \DomainException('Add a campaign name and select a published template before review.');
            }
            $this->templates->get($draft['template_version_id'], retained: true);
            $detail = $this->detail($actor, $id);
            $review = $detail['review'];
            if (!\is_array($review) || !is_numeric($review['eligible_count'] ?? null) || (int) $review['eligible_count'] < 1) {
                throw new \DomainException('Add at least one eligible campaign recipient before review.');
            }
            $this->transition($actor, $id, ['draft'], 'review', 'campaign.review.submitted');
        });
    }

    public function commitAudienceUpload(AdministrativeActor $actor, string $campaignId, string $importId): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.audience.import');
        $this->uuid($campaignId);
        $this->connection->transactional(function () use ($actor, $campaignId, $importId): void {
            $state = $this->connection->fetchOne('SELECT state FROM campaign WHERE id = ? FOR UPDATE', [$campaignId]);
            $import = $this->uploads->importSummary($actor, $importId);
            if ('draft' !== $state || !\is_string($import['list_id']) || false === $this->connection->fetchOne('SELECT 1 FROM campaign_list_selection WHERE campaign_id = ? AND list_id = ?', [$campaignId, $import['list_id']])) {
                throw new \DomainException('Campaign upload does not match this draft.');
            }
            $this->uploads->commitImport($actor, $importId);
        });
    }

    public function requestTest(AdministrativeActor $actor, string $campaignId, ?string $requestId = null): string
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.test.request');
        $this->maintenance?->acquire();
        try {
            return $this->requestTestWithMaintenance($actor, $campaignId, $requestId);
        } finally {
            $this->maintenance?->release();
        }
    }

    private function requestTestWithMaintenance(AdministrativeActor $actor, string $campaignId, ?string $requestId): string
    {
        $this->uuid($campaignId);
        $id = $requestId ?? Identity::uuidV7();
        $this->uuid($id);
        $address = new EmailAddress($actor->loginIdentifier());
        $created = false;
        $id = $this->connection->transactional(function () use ($actor, $campaignId, $address, $id, &$created): string {
            $campaign = $this->connection->fetchAssociative('SELECT state, operation_version, template_version_id FROM campaign WHERE id = ? FOR UPDATE', [$campaignId]);
            $existing = $this->connection->fetchAssociative('SELECT campaign_id, requested_by FROM campaign_test_delivery WHERE id = ?', [$id]);
            if (false !== $existing) {
                if ($existing['campaign_id'] !== $campaignId || $existing['requested_by'] !== $actor->id()) {
                    throw new \DomainException('This test request is unavailable. Refresh the campaign before requesting another test.');
                }

                return $id; // Replayed request: inspect the original outcome, never dispatch again.
            }
            if (false === $campaign || !\in_array($campaign['state'], ['draft', 'review'], true)) {
                throw new \DomainException('Campaign test is not available in this state.');
            }
            $pending = $this->connection->fetchOne("SELECT id FROM campaign_test_delivery WHERE campaign_id = ? AND requested_by = ? AND state IN ('pending', 'processing') ORDER BY requested_at DESC LIMIT 1", [$campaignId, $actor->id()]);
            if (\is_string($pending)) {
                return $pending; // Campaign lock serializes concurrent clicks, including other browser tabs.
            }
            $this->updateState?->assertSendingAllowed();
            if (!\is_string($campaign['template_version_id'])) {
                throw new \DomainException('Select a published template before sending a test.');
            }
            $this->templates->get($campaign['template_version_id'], retained: true);
            $this->connection->insert('campaign_test_delivery', ['id' => $id, 'campaign_id' => $campaignId, 'draft_version' => $this->intValue($campaign['operation_version']), 'requested_by' => $actor->id(), 'recipient_address' => $address->canonical, 'state' => 'pending', 'failure_class' => null, 'requested_at' => Identity::now(), 'accepted_at' => null]);
            $this->audit->append(new AuditRecord($actor->id(), 'campaign.test.queued', $campaignId, 'success'));
            $created = true;

            return $id;
        });
        if ($created) {
            try {
                $this->delivery->dispatchTest($id);
            } catch (\Throwable) {
                // A partially dispatched queue write must not cause a second send or overwrite an active result.
                $this->connection->update('campaign_test_delivery', ['state' => 'failed', 'failure_class' => 'queue'], ['id' => $id, 'state' => 'pending']);
            }
        }

        return $id;
    }

    /** @phpstan-impure
     * @return array{id: string, state: string, destination: string, message: string, terminal: bool}
     */
    public function testResult(AdministrativeActor $actor, string $campaignId, string $testId, bool $explainDelay = true): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.test.result');
        $this->uuid($campaignId);
        $this->uuid($testId);
        $row = $this->connection->fetchAssociative('SELECT id, state, recipient_address, failure_class FROM campaign_test_delivery WHERE id = ? AND campaign_id = ? AND requested_by = ?', [$testId, $campaignId, $actor->id()]);
        if (false === $row) {
            throw new \InvalidArgumentException('This test request is not recorded for your account.');
        }
        $delay = null;
        if ($explainDelay && 'pending' === $row['state']) {
            $update = $this->updateState?->status();
            if (true === ($update['blocked'] ?? false)) {
                $delay = $update['message'];
            } elseif (0 === $this->intValue($this->connection->fetchOne("SELECT accepting_work FROM delivery_runtime WHERE singleton_key = '1'"))) {
                $delay = 'Delivery is paused. Ask an Owner to check delivery controls; this test has not been submitted to SMTP.';
            } else {
                try {
                    $this->sendingGate->assertReady();
                } catch (\DomainException) {
                    $delay = 'Sending prerequisites are not ready. Open Doctor to resolve the reported requirement; the worker will check again automatically.';
                }
                if (null === $delay) {
                    $heartbeat = $this->connection->fetchOne("SELECT heartbeat_at FROM worker_heartbeat WHERE worker_kind = 'worker' ORDER BY heartbeat_at DESC LIMIT 1");
                    if (!\is_string($heartbeat) || strtotime($heartbeat.' UTC') < time() - 120) {
                        $delay = 'The delivery worker has no recent heartbeat. Ask the server operator to check the worker service; do not submit another test.';
                    } elseif (\in_array($row['failure_class'], ['waiting_ready', 'waiting_hold'], true)) {
                        $delay = 'The worker deferred this test while sending was blocked. It checks again automatically, normally within 30 seconds.';
                    }
                }
            }
        }

        return CampaignTestFeedback::describe($row, $delay);
    }

    /**
     * @return array{
     *     own_test: array{id: string, state: string, destination: string, message: string, terminal: bool}|null,
     *     test_actor_id: string,
     *     test_request_id: string,
     *     test_destination: string
     * }
     */
    public function testFormState(AdministrativeActor $actor, string $campaignId): array
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.test.result');
        $this->uuid($campaignId);
        $id = $this->connection->fetchOne('SELECT id FROM campaign_test_delivery WHERE campaign_id = ? AND requested_by = ? ORDER BY requested_at DESC LIMIT 1', [$campaignId, $actor->id()]);
        $ownTest = \is_string($id) ? $this->testResult($actor, $campaignId, $id) : null;

        return [
            'own_test' => $ownTest,
            'test_actor_id' => $actor->id(),
            'test_request_id' => null !== $ownTest && !$ownTest['terminal'] ? $ownTest['id'] : Identity::uuidV7(),
            'test_destination' => (new EmailAddress($actor->loginIdentifier()))->canonical,
        ];
    }

    public function approve(AdministrativeActor $actor, string $id, int $reviewedRevision, bool $waiveTest = false): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Administrator, 'campaign.approve');
        $this->uuid($id);
        $this->connection->transactional(function () use ($actor, $id, $reviewedRevision, $waiveTest): void {
            $campaign = $this->connection->fetchAssociative('SELECT state, template_version_id, rsvp_enabled, operation_version, audience_model FROM campaign WHERE id = ? FOR UPDATE', [$id]);
            if (false === $campaign || $reviewedRevision !== $this->intValue($campaign['operation_version']) || 'review' !== $campaign['state'] || !\is_string($campaign['template_version_id'])) {
                throw new \DomainException('Campaign is not awaiting approval.');
            }
            if (!$waiveTest && false === $this->connection->fetchOne("SELECT 1 FROM campaign_test_delivery WHERE campaign_id = ? AND state = 'accepted' AND draft_version = ?", [$id, $campaign['operation_version']])) {
                throw new \DomainException('An accepted campaign test is required before approval.');
            }
            $template = $this->templates->get($campaign['template_version_id'], retained: true);
            $storedListIds = $this->connection->fetchFirstColumn('SELECT list_id FROM campaign_list_selection WHERE campaign_id = ? ORDER BY list_id', [$id]);
            $listIds = [];
            foreach ($storedListIds as $storedListId) {
                if (\is_string($storedListId)) {
                    $listIds[] = $storedListId;
                }
            }
            $ownedAudience = 'campaign_owned' === $campaign['audience_model'];
            $ownedRows = $ownedAudience ? $this->connection->fetchAllAssociative('SELECT recipient_id, email_canonical, profile_json FROM campaign_audience_recipient WHERE campaign_id = ? ORDER BY email_canonical', [$id]) : [];
            $recipients = $ownedAudience ? [] : $this->audiences->snapshot($listIds);
            $configuration = $this->configuration->current();
            $rsvpEnabled = 1 === $this->intValue($campaign['rsvp_enabled']);
            $templateUsesRsvp = \in_array('rsvp_url', $template['merge_fields'], true);
            if ($rsvpEnabled && !$configuration['rsvp_enabled']) {
                throw new \DomainException('RSVP is disabled by the installation privacy policy.');
            }
            if ($rsvpEnabled !== $templateUsesRsvp) {
                throw new \DomainException('Campaign RSVP selection and template must agree.');
            }
            if (($ownedAudience && ([] === $ownedRows || \count($ownedRows) > $configuration['max_campaign_size'])) || (!$ownedAudience && ([] === $recipients || \count($recipients) > $configuration['max_campaign_size']))) {
                throw new \DomainException('Campaign audience size is outside the configured limit.');
            }
            $now = Identity::now();
            $this->connection->insert('campaign_content_snapshot', ['campaign_id' => $id, 'template_version_id' => $template['id'], 'subject' => $template['subject'], 'preheader' => $template['preheader'], 'html_body' => $template['html'], 'text_body' => $template['text'], 'unsubscribe_footer' => $configuration['unsubscribe_footer'], 'one_click_dkim_confirmed' => $configuration['one_click_dkim_confirmed'] ? 1 : 0, 'merge_fields_json' => json_encode($template['merge_fields'], JSON_THROW_ON_ERROR), 'link_manifest_json' => json_encode($template['links'], JSON_THROW_ON_ERROR), 'open_tracking' => $configuration['open_tracking'] ? 1 : 0, 'click_tracking' => $configuration['click_tracking'] ? 1 : 0, 'rsvp_enabled' => $rsvpEnabled ? 1 : 0, 'rsvp_repeat_policy' => $configuration['rsvp_repeat_policy'], 'rsvp_form_schema_json' => json_encode(['fields' => ['response', 'guests', 'note'], 'choices' => ['yes', 'no', 'maybe'], 'max_guests' => 20, 'max_note_length' => 500], JSON_THROW_ON_ERROR), 'content_sha256' => $template['content_sha256'], 'sender_address' => $configuration['sender_address'], 'sender_name' => $configuration['sender_name'], 'reply_to_address' => $configuration['reply_to'], 'created_at' => $now]);
            $digestParts = [];
            foreach ($recipients as $recipient) {
                $digestParts[] = $recipient['contact_id'].'\0'.$recipient['email'];
                $this->connection->insert('campaign_audience_recipient', ['campaign_id' => $id, 'contact_id' => $recipient['contact_id'], 'email_canonical' => $recipient['email'], 'profile_json' => json_encode($recipient['profile'], JSON_THROW_ON_ERROR)]);
            }
            foreach ($ownedRows as $recipient) {
                $digestParts[] = $this->stringValue($recipient['recipient_id'])."\0".$this->stringValue($recipient['email_canonical'])."\0".$this->stringValue($recipient['profile_json']);
            }
            $recipientCount = $ownedAudience ? \count($ownedRows) : \count($recipients);
            $this->connection->insert('campaign_audience_snapshot', ['campaign_id' => $id, 'recipient_count' => $recipientCount, 'audience_sha256' => hash('sha256', implode("\n", $digestParts)), 'created_at' => $now]);
            $this->connection->update('campaign', ['state' => 'approved', 'approved_at' => $now, 'approved_by' => $actor->id(), 'approval_waived_test' => $waiveTest ? 1 : 0, 'operation_version' => 1 + $this->intValue($campaign['operation_version']), 'updated_at' => $now], ['id' => $id]);
            $this->audit->append(new AuditRecord($actor->id(), 'campaign.approved', $id, 'success', ['recipient_count' => $recipientCount, 'test_waived' => $waiveTest, 'reviewed_revision' => $reviewedRevision]));
        });
    }

    public function scheduleTime(string $localTime): \DateTimeImmutable
    {
        $zone = $this->connection->fetchOne("SELECT time_zone FROM organisation_settings WHERE singleton_key = '1'");
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $localTime, new \DateTimeZone(\is_string($zone) ? $zone : 'UTC'));
        if (false === $time || $time->format('Y-m-d\TH:i') !== $localTime) {
            throw new \InvalidArgumentException('Choose a valid local date and time.');
        }

        // A datetime-local field cannot distinguish the two occurrences of a repeated hour.
        $transitions = $time->getTimezone()->getTransitions($time->getTimestamp() - 86400, $time->getTimestamp() + 86400);
        foreach (\array_slice($transitions, 1) as $index => $transition) {
            $previousOffset = $transitions[$index]['offset'];
            $repeatedSeconds = $previousOffset - $transition['offset'];
            if ($repeatedSeconds > 0 && $time->getTimestamp() >= $transition['ts'] - $repeatedSeconds && $time->getTimestamp() < $transition['ts'] + $repeatedSeconds) {
                throw new \InvalidArgumentException('Choose a time outside the repeated daylight-saving hour.');
            }
        }

        return $time;
    }

    public function schedule(AdministrativeActor $actor, string $id, \DateTimeImmutable $at): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.schedule');
        $this->sendingGate->assertReady();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if ($at <= $now || $at > $now->modify('+1 year')) {
            throw new \InvalidArgumentException('Campaign schedule is invalid.');
        }
        $this->uuid($id);
        $this->connection->transactional(function () use ($actor, $id, $at): void {
            $count = $this->connection->executeStatement("UPDATE campaign SET state = 'scheduled', scheduled_at = ?, operation_version = operation_version + 1, updated_at = ? WHERE id = ? AND state = 'approved'", [$at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'), Identity::now(), $id]);
            if (1 !== $count) {
                throw new \DomainException('Campaign cannot be scheduled.');
            }
            $this->audit->append(new AuditRecord($actor->id(), 'campaign.scheduled', $id, 'success'));
        });
    }

    public function queue(AdministrativeActor $actor, string $id): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.queue');
        $this->sendingGate->assertReady();
        $this->uuid($id);
        $version = 0;
        $this->connection->transactional(function () use ($actor, $id, &$version): void {
            $row = $this->connection->fetchAssociative('SELECT state, operation_version, template_version_id FROM campaign WHERE id = ? FOR UPDATE', [$id]);
            if (false === $row || !\in_array($row['state'], ['approved', 'scheduled'], true)) {
                throw new \DomainException('Campaign cannot be queued.');
            }
            $version = 1 + $this->intValue($row['operation_version']);
            $this->connection->update('campaign', ['state' => 'queueing', 'scheduled_at' => null, 'operation_version' => $version, 'updated_at' => Identity::now()], ['id' => $id]);
            $this->audit->append(new AuditRecord($actor->id(), 'campaign.queued', $id, 'success'));
        });
        $this->delivery->materializeAndDispatch($id, $version);
    }

    public function pause(AdministrativeActor $actor, string $id): void
    {
        $this->transition($actor, $id, ['queueing', 'sending'], 'paused', 'campaign.paused');
    }

    public function resume(AdministrativeActor $actor, string $id): void
    {
        $this->sendingGate->assertReady();
        $this->transition($actor, $id, ['paused'], 'sending', 'campaign.resumed');
        $this->delivery->dispatchDue($id);
    }

    public function cancel(AdministrativeActor $actor, string $id): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, 'campaign.cancel');
        $this->uuid($id);
        $this->connection->transactional(function () use ($actor, $id): void {
            $updated = $this->connection->executeStatement("UPDATE campaign SET state = 'cancelled', operation_version = operation_version + 1, updated_at = ? WHERE id = ? AND state IN ('approved', 'scheduled', 'queueing', 'sending', 'paused')", [Identity::now(), $id]);
            if (1 !== $updated) {
                throw new \DomainException('Campaign cannot be cancelled.');
            }
            $this->connection->executeStatement("UPDATE campaign_recipient SET state = 'cancelled', terminal_at = ?, updated_at = ? WHERE campaign_id = ? AND state IN ('pending', 'retry')", [Identity::now(), Identity::now(), $id]);
            $this->audit->append(new AuditRecord($actor->id(), 'campaign.cancelled', $id, 'success'));
        });
    }

    /** @param list<string> $from */
    private function transition(AdministrativeActor $actor, string $id, array $from, string $to, string $action): void
    {
        $this->authorization->assertAtLeastRank($actor, AdministrativeAccessLevel::Operator, $action);
        $this->uuid($id);
        $this->connection->transactional(function () use ($actor, $id, $from, $to, $action): void {
            $placeholders = implode(', ', array_fill(0, \count($from), '?'));
            $revisionIncrement = 'review' === $to ? 0 : 1;
            $updated = $this->connection->executeStatement("UPDATE campaign SET state = ?, operation_version = operation_version + ?, updated_at = ? WHERE id = ? AND state IN ($placeholders)", [$to, $revisionIncrement, Identity::now(), $id, ...$from]);
            if (1 !== $updated) {
                throw new \DomainException('Campaign state transition is not available.');
            }
            $this->audit->append(new AuditRecord($actor->id(), $action, $id, 'success'));
        });
    }

    private function uuid(string $id): void
    {
        if (1 !== preg_match('/^[0-9a-f-]{36}$/', $id)) {
            throw new \InvalidArgumentException('Campaign identity is invalid.');
        }
    }

    private function intValue(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException('Campaign numeric state is invalid.');
        }

        return (int) $value;
    }

    private function stringValue(mixed $value): string
    {
        if (!\is_string($value)) {
            throw new \UnexpectedValueException('Campaign audience value is invalid.');
        }

        return $value;
    }
}

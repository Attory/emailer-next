<?php

declare(strict_types=1);

$targetVersion = require __DIR__.'/rehearsal-target.php';

if ('1' !== getenv('EMAILER_ISOLATED_REHEARSAL') || 2 !== $argc || !in_array($argv[1], ['before', 'after', 'restored'], true)) {
    throw new RuntimeException('Explicit isolated native observation phase is required.');
}
$sourceVersion = getenv('EMAILER_REHEARSAL_NATIVE_SOURCE') ?: '1.0.6';
$sourceName = getenv('EMAILER_REHEARSAL_NATIVE_SOURCE_ROOT') ?: $sourceVersion;
$converted = '1' === getenv('EMAILER_REHEARSAL_NATIVE_CONVERTED');
if (!in_array($sourceVersion, ['1.0.5', '1.0.6', '1.1.0', '1.2.1', '1.2.2', '1.3.0', '1.3.1', '1.3.2', '1.3.3', '1.3.4', '1.3.5', '1.3.12', '1.3.13', '1.3.14', '1.3.15', '1.3.16', '1.3.17'], true) || !in_array($sourceName, [$sourceVersion, 'ripe-'.$sourceVersion], true)) {
    throw new RuntimeException('Unsupported isolated native source.');
}
require '/tools/vendor/autoload.php';
$p = (new Doctrine\DBAL\Tools\DsnParser(['mysql' => 'pdo_mysql']))->parse((string) getenv('DATABASE_URL'));
if ('database' !== ($p['host'] ?? null) || !str_starts_with($p['dbname'] ?? '', 'ripe106_')) {
    throw new RuntimeException('Native observer refuses non-harness access.');
}
$c = Doctrine\DBAL\DriverManager::getConnection($p);
$mail = json_decode((string) file_get_contents('http://mailpit:8025/api/v1/messages'), true, 512, JSON_THROW_ON_ERROR);
$file = '/rehearsal/native-before.json';
if ('before' === $argv[1]) {
    if (realpath('/rehearsal/source-releases/current') !== '/rehearsal/source-releases/'.$sourceName) {
        throw new RuntimeException('Native source root does not match its real installation.');
    }
    if ($converted && (!$c->createSchemaManager()->tablesExist(['ripe_edition_transition', 'product_identity']) || 0 === (int) $c->fetchOne("SELECT COUNT(*) FROM campaign WHERE audience_model='campaign_owned'") || 0 !== (int) $c->fetchOne('SELECT COUNT(*) FROM contact') || 0 !== (int) $c->fetchOne('SELECT COUNT(*) FROM list_membership'))) {
        throw new RuntimeException('Converted-source fixture must preserve genuine campaign-owned recipients without manufactured contacts.');
    }
    $e = ['tables' => [], 'messages' => $mail['total'], 'source_version' => $sourceVersion, 'source_root' => $sourceName, 'converted' => $converted];
    foreach ($c->createSchemaManager()->listTableNames() as $table) {
        $primary = $c->createSchemaManager()->introspectTable($table)->getPrimaryKey();
        if (null === $primary) {
            throw new RuntimeException('Native fixture table has no stable row identity.');
        }
        $rows = [];
        foreach ($c->fetchAllAssociative('SELECT * FROM '.$c->quoteSingleIdentifier($table)) as $row) {
            $encoded = [];
            foreach ($row as $key => $value) {
                $encoded[$key] = null === $value ? null : base64_encode((string) $value);
            }
            $rows[] = $encoded;
        }
        $e['tables'][$table] = ['primary' => $primary->getColumns(), 'rows' => $rows];
    }
    $e['master_key_sha256'] = hash_file('sha256', '/rehearsal/keys/master.key');
    $e['schema'] = [];
    foreach ($c->createSchemaManager()->listTableNames() as $table) {
        $ddl = $c->fetchAssociative('SHOW CREATE TABLE '.$c->quoteSingleIdentifier($table));
        $e['schema'][$table] = preg_replace('/ AUTO_INCREMENT=[0-9]+/', '', array_values($ddl)[1]);
    }
    file_put_contents($file, json_encode($e, JSON_THROW_ON_ERROR));
    chmod($file, 0o600);
    echo "Protected native business, audit, recovery and crypto baseline captured.\n";
    exit;
}
$e = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
if ($e['source_version'] !== $sourceVersion || $e['source_root'] !== $sourceName || $e['converted'] !== $converted) {
    throw new RuntimeException('Native preservation evidence belongs to another fixture.');
}
$liveActors = null;
$expectedAccepting = 0;
if ('1' === getenv('EMAILER_REHEARSAL_NATIVE_LIVE_EVIDENCE')) {
    $path = '/rehearsal/native-live-actors.json';
    $metadata = lstat($path);
    if (!is_array($metadata) || 0o100000 !== ($metadata['mode'] & 0o170000) || 0 !== $metadata['uid'] || 0o600 !== ($metadata['mode'] & 0o777) || 1 !== $metadata['nlink'] || $metadata['size'] > 4096) {
        throw new RuntimeException('Live native actor receipt is unsafe.');
    }
    $liveActors = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($liveActors) || 'emailer-native-live-actors-v1' !== ($liveActors['format'] ?? null) || !is_int($liveActors['started'] ?? null) || (time() - 90 > $liveActors['started'] || time() + 1 < $liveActors['started']) || !is_array($liveActors['actors'] ?? null) || 2 !== count($liveActors['actors'])) {
        throw new RuntimeException('Live native actor receipt does not identify this bounded acceptance.');
    }
    $kinds = array_values($liveActors['actors']);
    sort($kinds);
    if (['scheduler', 'worker'] !== $kinds) {
        throw new RuntimeException('Both actual native actor kinds are required.');
    }
    foreach ($liveActors['actors'] as $id => $kind) {
        $row = $c->fetchAssociative('SELECT * FROM worker_heartbeat WHERE worker_id=?', [$id]);
        if (false === $row || $kind !== $row['worker_kind'] || 1 !== (int) $row['schema_version'] || null !== $row['stopped_at'] || strtotime($row['started_at'].' UTC') < $liveActors['started'] - 1 || strtotime($row['heartbeat_at'].' UTC') < $liveActors['started'] - 1) {
            throw new RuntimeException('Actual held worker/scheduler heartbeat is not verified.');
        }
    }
    // Only the exact completed standalone Finish may project enabled intent.
    // Before Finish and after source recovery, the unconditional hold remains.
    $latest = $c->fetchAssociative("SELECT id,status FROM release_operation WHERE operation='update' ORDER BY started_at DESC,id DESC LIMIT 1");
    $installation = $c->fetchOne("SELECT installation_uuid FROM installation_state WHERE singleton_key='1'");
    if (!is_array($latest) || 'succeeded' !== $latest['status'] || !is_string($installation) || !is_string($latest['id'])) {
        throw new RuntimeException('Native Finish lacks its exact successful operation.');
    }
    $path = '/rehearsal/native-update-recovery/'.$latest['id'].'/native-operation.json';
    $proof = App\Module\Release\Application\EditionData::read($path);
    $controls = new App\Shared\DeliveryControlFiles('/rehearsal/private', $installation);
    $hold = $controls->operationState($latest['id']);
    if ('completed' !== ($proof['phase'] ?? null) || true !== ($proof['fence_restored'] ?? null) || $latest['id'] !== ($proof['operation_id'] ?? null) || $installation !== ($proof['installation_uuid'] ?? null) || $sourceVersion !== ($proof['source_version'] ?? null) || $targetVersion !== ($proof['target_version'] ?? null) || '/rehearsal/private' !== ($proof['private_directory'] ?? null) || hash_file('sha256', '/native-source/emailer-next-'.$sourceVersion.'.zip') !== ($proof['source_archive_sha256'] ?? null) || hash_file('sha256', '/package/emailer-next-'.$targetVersion.'.zip') !== ($proof['target_archive_sha256'] ?? null) || 'native' !== $hold['kind'] || 'released' !== $hold['phase'] || ['proof_path' => $path, 'parent_operation' => ''] !== $hold['evidence']) {
        throw new RuntimeException('Native Finish release provenance is not verified.');
    }
    $state = $controls->status();
    if (is_file('/rehearsal/recovered-source-pause.json')) {
        $pause = App\Module\Release\Application\EditionData::read('/rehearsal/recovered-source-pause.json');
        if ('emailer-recovered-source-pause-v1' !== ($pause['format'] ?? null) || ($proof['previous_operation_id'] ?? null) !== ($pause['operation'] ?? null) || (in_array($sourceVersion, ['1.3.5', '1.3.12', '1.3.13', '1.3.14', '1.3.15', '1.3.16', '1.3.17'], true) ? 'paused' : 'unknown') !== $state['owner']) {
            throw new RuntimeException('A legacy source Pause after recovery lost its independent intent.');
        }
    }
    if ('1' === getenv('EMAILER_REHEARSAL_NATIVE_POSTCORE_PAUSE') && ('unknown' !== $state['owner'] || [] !== $state['holds'])) {
        throw new RuntimeException('A legacy Pause acknowledged after core completion was lost at Finish.');
    }
    if ('1.3.5' === $sourceVersion && (['01900000-0000-7000-8000-000000000135'] !== array_column($state['holds'], 'operation_id') || ('paused' === $state['owner'] && 0 >= $state['generation']))) {
        throw new RuntimeException('Published135 repair lost an independent hold or acknowledged owner generation.');
    }
    $expectedAccepting = 'enabled' === $state['owner'] && [] === $state['holds'] ? 1 : 0;
}
$verified = 0;
foreach ($e['tables'] as $table => $evidence) {
    $count = (int) $c->fetchOne('SELECT COUNT(*) FROM '.$c->quoteSingleIdentifier($table));
    $appendOnly = in_array($table, ['release_operation', 'backup_record', 'audit_event'], true) || ('after' === $argv[1] && 'doctrine_migration_versions' === $table);
    if ('worker_heartbeat' === $table && null !== $liveActors) {
        if ($count !== count($evidence['rows']) + 2) {
            throw new RuntimeException('Native live check changed unrelated actor rows.');
        }
        $appendOnly = true; // Only the two exact process IDs verified above may be new.
    }
    if (($appendOnly && $count < count($evidence['rows'])) || (!$appendOnly && $count !== count($evidence['rows']))) {
        throw new RuntimeException('Native historical row count changed in '.$table.'.');
    }
    foreach ($evidence['rows'] as $original) {
        $where = [];
        $values = [];
        foreach ($evidence['primary'] as $key) {
            $where[] = $c->quoteSingleIdentifier($key).' = ?';
            $values[] = base64_decode($original[$key], true);
        }
        $actual = $c->fetchAssociative('SELECT * FROM '.$c->quoteSingleIdentifier($table).' WHERE '.implode(' AND ', $where), $values);
        if (false === $actual) {
            throw new RuntimeException('Native historical identity disappeared.');
        }
        foreach ($original as $key => $encoded) {
            $value = null === $encoded ? null : base64_decode($encoded, true);
            if ('delivery_runtime' === $table && 'accepting_work' === $key) {
                if ((string) $expectedAccepting !== (string) $actual[$key]) {
                    throw new RuntimeException('Native delivery projection differs from its verified operation and owner intent.');
                }
                continue;
            }
            if ('delivery_runtime' === $table && 'updated_at' === $key) {
                if ((string) $actual[$key] < $value) {
                    throw new RuntimeException('Native delivery metadata time moved backward.');
                }
                continue;
            }
            if ('product_identity' === $table && 'schema_version' === $key) {
                if (('after' === $argv[1] ? ('1.3.18' === $targetVersion ? '20261206100000' : (in_array($targetVersion, ['1.3.14', '1.3.15', '1.3.16', '1.3.17'], true) ? '20261206000000' : '20261025000000')) : $value) !== $actual[$key]) {
                    throw new RuntimeException('Native product identity schema is inconsistent.');
                }
                continue;
            }
            if ('product_identity' === $table && 'product_version' === $key) {
                if (('after' === $argv[1] ? $targetVersion : $sourceVersion) !== $actual[$key]) {
                    throw new RuntimeException('Native product identity version is inconsistent.');
                }
                continue;
            }
            if ((null === $value) !== (null === $actual[$key]) || (null !== $value && (string) $value !== (string) $actual[$key])) {
                throw new RuntimeException('Native field changed in '.$table.'.'.$key.'.');
            }
        }
        ++$verified;
    }
}
$targetTables = array_keys($e['schema']);
$templateRevisionMigration = '1.3.14' === $targetVersion && 'after' === $argv[1];
if ($templateRevisionMigration) {
    $targetTables[] = 'campaign_template_revision';
    $references = $c->fetchAllAssociative('SELECT DISTINCT v.* FROM template_version v WHERE EXISTS (SELECT 1 FROM campaign c WHERE c.template_version_id=v.id) OR EXISTS (SELECT 1 FROM campaign_content_snapshot s WHERE s.template_version_id=v.id) ORDER BY v.id');
    if ($references !== $c->fetchAllAssociative('SELECT * FROM campaign_template_revision ORDER BY id')) {
        throw new RuntimeException('Exact campaign revision bytes were not retained in the native fixture.');
    }
}
$actualTables = $c->createSchemaManager()->listTableNames();
sort($targetTables);
sort($actualTables);
if (!('1.0.5' === $sourceVersion && 'after' === $argv[1]) && $targetTables !== $actualTables) {
    throw new RuntimeException('Native table inventory changed.');
}
if ('1.0.5' === $sourceVersion && 'after' === $argv[1]) {
    $expected = json_decode((string) file_get_contents('/tools/config/upgrade/ripe-native-schema-1.3.3.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($expected['tables'] as $table => $sql) {
        $expected['tables'][$table] = App\Module\Release\Application\EditionSchemaProof::baselineTable($table, $sql);
    }
    foreach ($expected['triggers'] as $name => $sql) {
        $expected['triggers'][$name] = App\Module\Release\Application\EditionSchemaProof::baselineTable('', $sql);
    }
    if ($expected !== App\Module\Release\Application\EditionSchemaProof::capture($c, true)) {
        throw new RuntimeException('One-time repair target differs from its complete reviewed schema proof.');
    }
}
foreach (('1.0.5' === $sourceVersion && 'after' === $argv[1] ? [] : $e['schema']) as $table => $expected) {
    $ddl = $c->fetchAssociative('SHOW CREATE TABLE '.$c->quoteSingleIdentifier($table));
    if ('after' === $argv[1] && 'campaign' === $table && !in_array($sourceVersion, ['1.3.3', '1.3.4', '1.3.5', '1.3.12', '1.3.13', '1.3.14', '1.3.15', '1.3.16', '1.3.17'], true)) {
        $expected = str_replace('`template_version_id` char(36) NOT NULL,', '`template_version_id` char(36) DEFAULT NULL,', $expected, $changes);
        if (1 !== $changes) {
            throw new RuntimeException('Source campaign nullable migration proof is not exact.');
        }
    }
    if ($templateRevisionMigration && 'campaign' === $table) {
        $expected = str_replace('  KEY `fk_campaign_template` (`template_version_id`),'.chr(10), '', $expected);
        $expected = str_replace('  CONSTRAINT `fk_campaign_approver`', '  KEY `fk_campaign_template_revision` (`template_version_id`),'.chr(10).'  CONSTRAINT `fk_campaign_approver`', $expected);
        $expected = str_replace('CONSTRAINT `fk_campaign_template` FOREIGN KEY (`template_version_id`) REFERENCES `template_version`', 'CONSTRAINT `fk_campaign_template_revision` FOREIGN KEY (`template_version_id`) REFERENCES `campaign_template_revision`', $expected);
    }
    if ($templateRevisionMigration && 'campaign_content_snapshot' === $table) {
        $expected = str_replace('KEY `fk_campaign_content_version`', 'KEY `fk_campaign_content_revision`', $expected);
        $expected = str_replace('CONSTRAINT `fk_campaign_content_version` FOREIGN KEY (`template_version_id`) REFERENCES `template_version`', 'CONSTRAINT `fk_campaign_content_revision` FOREIGN KEY (`template_version_id`) REFERENCES `campaign_template_revision`', $expected);
    }
    if ($expected !== preg_replace('/ AUTO_INCREMENT=[0-9]+/', '', array_values($ddl)[1])) {
        throw new RuntimeException('Native schema changed in '.$table.'.');
    }
}
if ($e['messages'] !== $mail['total'] || !hash_equals($e['master_key_sha256'], (string) hash_file('sha256', '/rehearsal/keys/master.key')) || $expectedAccepting !== (int) $c->fetchOne("SELECT accepting_work FROM delivery_runtime WHERE singleton_key='1'")) {
    throw new RuntimeException('Native zero-send, key preservation or delivery hold proof failed.');
}
if ('restored' === $argv[1]) {
    if ('/rehearsal/source-releases/'.$sourceName !== realpath('/rehearsal/source-releases/current')) {
        throw new RuntimeException('Native recovery did not retain its actual original root.');
    }
    echo json_encode(['native_post_activation_recovery' => true, 'exact_source_schema_restored' => true, 'original_rows_verified' => $verified, 'source_root' => $sourceName, 'delivery_quiesced' => true, 'new_emitted_messages' => 0], JSON_THROW_ON_ERROR)."\n";
    exit;
}
if ($converted) {
    if (0 !== (int) $c->fetchOne('SELECT COUNT(*) FROM contact') || 0 !== (int) $c->fetchOne('SELECT COUNT(*) FROM list_membership') || 0 === (int) $c->fetchOne("SELECT COUNT(*) FROM campaign WHERE audience_model='campaign_owned'")) {
        throw new RuntimeException('Converted native update manufactured reusable contacts or lost its audience model.');
    }
} else {
    foreach (['campaign_audience_recipient', 'campaign_recipient', 'recipient_token'] as $table) {
        if (false !== $c->fetchOne('SELECT 1 FROM '.$table.' WHERE contact_id IS NULL OR recipient_id <> contact_id LIMIT 1')) {
            throw new RuntimeException('Native contact provenance changed.');
        }
    }
    if (false !== $c->fetchOne("SELECT 1 FROM campaign WHERE audience_model <> 'list'")) {
        throw new RuntimeException('Native list workflow changed.');
    }
}
if (('1.3.18' === $targetVersion ? 19 : (in_array($targetVersion, ['1.3.14', '1.3.15', '1.3.16', '1.3.17'], true) ? 18 : 17)) !== (int) $c->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions') || ('/rehearsal/source-releases/'.$targetVersion) !== realpath('/rehearsal/source-releases/current')) {
    throw new RuntimeException('Native target schema or active root is inconsistent.');
}
echo json_encode(['actual_native_update' => true, 'source_version' => $sourceVersion, 'target_version' => $targetVersion, 'converted_source' => $converted, 'original_business_audit_and_backup_rows_verified' => $verified, 'original_crypto_unchanged' => true, 'new_emitted_messages' => 0], JSON_THROW_ON_ERROR)."\n";

<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Module\Backup\Application\BackupEngine;
use App\Module\Backup\Application\Contract\AutomatedBackupOperations;
use App\Module\Backup\Application\Contract\ExternalBackupDestination;
use App\Module\Backup\Infrastructure\BackupReadinessProbe;
use App\Module\Health\Application\Contract\ScheduledHealthOperations;
use App\Module\Health\Application\Doctor;
use App\Module\Housekeeping\Application\Contract\RetentionOperations;
use App\Module\Housekeeping\Application\Housekeeper;
use App\Module\Operations\Application\Contract\OperationsPolicyReader;
use App\Module\Operations\Application\OperationsRunner;
use App\Shared\Identity;
use App\Tests\Support\Phase4State;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

final class Phase8OperationsTest extends KernelTestCase
{
    use Phase4State;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        if (null !== self::$kernel) {
            $this->removePhase4Files();
        }
        parent::tearDown();
    }

    public function testEncryptedBackupRejectsCorruptionAndRestorePreservesSuppression(): void
    {
        self::bootKernel();
        $connection = $this->phase4Service(Connection::class);
        $this->preparePhase4State($connection);
        $connection->executeStatement('DELETE FROM housekeeping_run');
        $connection->executeStatement('DELETE FROM health_check_run');
        $connection->executeStatement("UPDATE delivery_runtime SET accepting_work = 1, active_claims = 0, circuit_state = 'closed' WHERE singleton_key = '1'");
        $suppressionId = Identity::uuidV7();
        $connection->insert('suppression', ['id' => $suppressionId, 'email_canonical' => 'phase8-recipient@example.test', 'reason' => 'manual', 'source' => 'phase8-test', 'created_at' => Identity::now()]);
        $backups = $this->phase4Service(BackupEngine::class);
        $backup = $backups->create();
        $this->files[] = $backup['path'];
        self::assertSame('emailer-next-backup-v1', $backups->verify($backup['path'])['format']);
        $corrupt = $backup['path'].'.corrupt';
        copy($backup['path'], $corrupt);
        chmod($corrupt, 0o600);
        $this->files[] = $corrupt;
        $handle = fopen($corrupt, 'r+b');
        self::assertIsResource($handle);
        fseek($handle, -1, SEEK_END);
        fwrite($handle, 'X');
        fclose($handle);
        try {
            $backups->verify($corrupt);
            self::fail('Corrupted backup was accepted.');
        } catch (\RuntimeException) {
        }
        $newMigration = $connection->fetchAssociative('SELECT * FROM doctrine_migration_versions WHERE version = ?', ['DoctrineMigrations\\Version20261206100000']);
        self::assertIsArray($newMigration);
        $connection->delete('doctrine_migration_versions', ['version' => 'DoctrineMigrations\\Version20261206100000']);
        try {
            $oldSchemaBackup = $backups->create();
        } finally {
            $connection->insert('doctrine_migration_versions', $newMigration);
        }
        $this->files[] = $oldSchemaBackup['path'];
        $connection->executeStatement("UPDATE delivery_runtime SET accepting_work=0, active_claims=0 WHERE singleton_key='1'");
        $runtimeBefore = $connection->fetchAllAssociative('SELECT * FROM delivery_runtime');
        $recordsBefore = $connection->fetchAllAssociative('SELECT * FROM backup_record ORDER BY id');
        try {
            $backups->restore($oldSchemaBackup['path']);
            self::fail('Cross-schema row-only restore was accepted.');
        } catch (\RuntimeException $failure) {
            self::assertStringContainsString('different database schema', $failure->getMessage());
        }
        self::assertSame($runtimeBefore, $connection->fetchAllAssociative('SELECT * FROM delivery_runtime'));
        self::assertSame($recordsBefore, $connection->fetchAllAssociative('SELECT * FROM backup_record ORDER BY id'));
        self::assertSame('20261206000000', $backups->verify($oldSchemaBackup['path'])['schema_version']);
        $connection->delete('suppression', ['id' => $suppressionId]);
        $connection->executeStatement("UPDATE delivery_runtime SET accepting_work = 0, active_claims = 0 WHERE singleton_key = '1'");
        $backups->restore($backup['path']);
        self::assertSame(1, $this->phase4Int($connection->fetchOne('SELECT COUNT(*) FROM suppression WHERE id = ?', [$suppressionId])));
        self::assertSame(0, $this->phase4Int($connection->fetchOne("SELECT accepting_work FROM delivery_runtime WHERE singleton_key = '1'")));
    }

    public function testDoctorAndHousekeepingEvidenceAreBoundedAndRerunnable(): void
    {
        self::bootKernel();
        $connection = $this->phase4Service(Connection::class);
        $this->preparePhase4State($connection);
        $connection->executeStatement('DELETE FROM housekeeping_run');
        $connection->executeStatement('DELETE FROM health_check_run');
        $connection->executeStatement("UPDATE delivery_runtime SET accepting_work = 1, active_claims = 0, circuit_state = 'closed' WHERE singleton_key = '1'");
        $doctor = $this->phase4Service(Doctor::class);
        $report = $doctor->run();
        self::assertSame('healthy', $report['status'], json_encode(array_column($report['findings'], 'code'), JSON_THROW_ON_ERROR));
        self::assertSame('healthy', $doctor->run()['status']);
        $housekeeper = $this->phase4Service(Housekeeper::class);
        self::assertSame(['imports' => 0, 'sessions' => 0, 'queue' => 0, 'dead_letter' => 0, 'delivery_attempts' => 0, 'health' => 0, 'analytics' => 0, 'rsvp' => 0, 'backups' => 0], $housekeeper->run(true));
        self::assertSame(1, $this->phase4Int($connection->fetchOne('SELECT COUNT(*) FROM housekeeping_run')));
    }

    public function testScheduledBackupTimingStillReportsMissingAndFailedCopies(): void
    {
        self::bootKernel();
        $connection = $this->phase4Service(Connection::class);
        $this->preparePhase4State($connection);
        $connection->executeStatement('DELETE FROM backup_transfer');
        $connection->executeStatement('DELETE FROM backup_record');
        $connection->executeStatement('DELETE FROM operations_run');
        $backup = $this->phase4Service(BackupEngine::class)->create();
        $this->files[] = $backup['path'];
        $verified = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-24 hours -5 minutes')->format('Y-m-d H:i:s.u');
        $connection->update('backup_record', ['verified_at' => $verified], ['id' => $backup['id']]);
        $transfer = Identity::uuidV7();
        $connection->insert('backup_transfer', [
            'id' => $transfer, 'backup_id' => $backup['id'], 'destination_type' => 'filesystem',
            'object_name' => basename($backup['path']), 'ciphertext_sha256' => $backup['sha256'], 'byte_size' => $backup['bytes'],
            'status' => 'succeeded', 'detail_code' => 'verified_copy', 'attempted_at' => $verified, 'completed_at' => $verified,
        ]);
        $policy = self::createStub(OperationsPolicyReader::class);
        $policy->method('current')->willReturn(['backup_automation_enabled' => 1, 'backup_destination_type' => 'filesystem', 'backup_interval_hours' => 24, 'restore_drill_interval_days' => 90]);
        $destination = self::createStub(ExternalBackupDestination::class);
        $destination->method('available')->willReturn(true);
        $destination->method('hasCopy')->willReturnOnConsecutiveCalls(true, false, true, true);
        $probe = new BackupReadinessProbe($connection, $destination, $policy, \dirname($backup['path']), '', 'prod');
        $codes = static fn (): array => array_column($probe->findings(), 'code');

        $routine = $codes();
        self::assertNotContains('backup_recency', $routine);
        self::assertNotContains('backup_external_recency', $routine);
        self::assertContains('backup_external_recency', $codes());
        $connection->insert('operations_run', [
            'id' => Identity::uuidV7(), 'operation' => 'backup', 'status' => 'failed', 'detail_code' => 'backup_failed',
            'started_at' => Identity::now(), 'finished_at' => Identity::now(),
        ]);
        self::assertContains('backup_automation_failed', $codes());
        self::assertTrue(unlink($backup['path']));
        self::assertContains('backup_recency', $codes());
        $connection->delete('backup_transfer', ['id' => $transfer]);
        self::assertContains('backup_external_recency', $codes());
        $connection->executeStatement('DELETE FROM operations_run');
    }

    public function testDueBackupCompletesBeforeTheScheduledDoctorObservation(): void
    {
        self::bootKernel();
        $connection = $this->phase4Service(Connection::class);
        $this->preparePhase4State($connection);
        $connection->executeStatement('DELETE FROM operations_run');
        $policy = self::createStub(OperationsPolicyReader::class);
        $policy->method('current')->willReturn([
            'doctor_interval_hours' => 24, 'backup_interval_hours' => 24,
            'backup_automation_enabled' => 1, 'backup_destination_type' => 'filesystem', 'retention_automation_enabled' => 0,
        ]);
        $backup = self::createMock(AutomatedBackupOperations::class);
        $backup->expects(self::once())->method('createAndTransfer')->with('filesystem')->willReturn(['id' => 'synthetic', 'path' => '/unused', 'sha256' => str_repeat('0', 64), 'bytes' => 1]);
        $doctor = self::createMock(ScheduledHealthOperations::class);
        $doctor->expects(self::once())->method('runScheduled')->willReturnCallback(static function () use ($connection): array {
            self::assertSame('verified_external_copy', $connection->fetchOne("SELECT detail_code FROM operations_run WHERE operation = 'backup' AND status = 'succeeded'"));

            return ['status' => 'healthy'];
        });
        $runner = new OperationsRunner($policy, $doctor, self::createStub(RetentionOperations::class), $backup, $connection, new LockFactory(new FlockStore()));
        self::assertSame(['backup' => 'succeeded:verified_external_copy', 'doctor' => 'succeeded:doctor_healthy'], $runner->runDue());
        self::assertSame(['scheduler' => 'nothing_due'], $runner->runDue());
        $connection->executeStatement('DELETE FROM operations_run');
    }

    public function testScheduledDoctorRefreshesEvidenceRecordedBeforeInstallationCompleted(): void
    {
        self::bootKernel();
        $connection = $this->phase4Service(Connection::class);
        $this->preparePhase4State($connection);
        $connection->executeStatement('DELETE FROM operations_run');
        $completed = $this->phase4String($connection->fetchOne("SELECT completed_at FROM installation_state WHERE singleton_key = '1'"));
        $beforeCompletion = (new \DateTimeImmutable($completed, new \DateTimeZone('UTC')))->modify('-1 second')->format('Y-m-d H:i:s.u');
        $connection->insert('operations_run', [
            'id' => Identity::uuidV7(),
            'operation' => 'doctor',
            'status' => 'succeeded',
            'detail_code' => 'doctor_critical',
            'started_at' => $beforeCompletion,
            'finished_at' => $beforeCompletion,
        ]);

        $result = $this->phase4Service(OperationsRunner::class)->runDue();
        self::assertArrayHasKey('doctor', $result);
        self::assertStringStartsWith('succeeded:doctor_', $result['doctor']);
        self::assertSame(['scheduler' => 'nothing_due'], $this->phase4Service(OperationsRunner::class)->runDue());
    }
}

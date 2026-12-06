<?php

declare(strict_types=1);

namespace App\Module\Backup\Infrastructure;

use App\Module\Backup\Application\Contract\ExternalBackupDestination;
use App\Module\Health\Application\Contract\LightweightReadinessProbe;
use App\Module\Operations\Application\Contract\OperationsPolicyReader;
use Doctrine\DBAL\Connection;

final readonly class BackupReadinessProbe implements LightweightReadinessProbe
{
    // Covers the deployed 15-minute timer, systemd coalescing and bounded
    // operational jitter. Absent evidence and failed operations get no grace.
    private const AUTOMATION_GRACE_MINUTES = 20;

    public function __construct(private Connection $connection, private ExternalBackupDestination $destination, private OperationsPolicyReader $policy, private string $backupDirectory, private string $recoveryKeyFile, private string $environment)
    {
    }

    public function findings(): array
    {
        if ('test' === $this->environment) {
            return [];
        }
        $findings = [];
        $policy = $this->policy->current();
        $automated = 1 === $policy['backup_automation_enabled'];
        $intervalHours = (int) $policy['backup_interval_hours'];
        $localMinutes = 24 * 60 + ($automated && 24 === $intervalHours ? self::AUTOMATION_GRACE_MINUTES : 0);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $localCutoff = $now->modify('-'.$localMinutes.' minutes')->format('Y-m-d H:i:s.u');
        $recent = $this->connection->fetchAssociative("SELECT filename, byte_size FROM backup_record WHERE status = 'verified' AND verified_at >= ? ORDER BY verified_at DESC LIMIT 1", [$localCutoff]);
        if (false === $recent || !$this->hasLocalCopy($recent['filename'], $recent['byte_size'])) {
            $findings[] = ['code' => 'backup_recency', 'severity' => 'critical', 'summary' => 'No verified local backup is available within the expected interval.', 'remediation' => 'Create and verify an encrypted backup.'];
        }
        if (!$this->safeRecoveryPackage()) {
            $findings[] = ['code' => 'recovery_key_package', 'severity' => 'critical', 'summary' => 'A separate recovery-key package is not configured.', 'remediation' => 'Export the passphrase-encrypted recovery-key package and store it separately.'];
        }
        if (!is_dir($this->backupDirectory) || !is_writable($this->backupDirectory)) {
            $findings[] = ['code' => 'backup_storage', 'severity' => 'critical', 'summary' => 'Private backup storage is unavailable.', 'remediation' => 'Provide writable restrictive backup storage outside the release and public roots.'];
        }
        if ($automated) {
            $available = 'filesystem' === $policy['backup_destination_type'] && $this->destination->available();
            if (!$available) {
                $findings[] = ['code' => 'backup_destination', 'severity' => 'critical', 'summary' => 'The approved external backup destination is unavailable.', 'remediation' => 'Restore the provisioned destination and verify the next backup.'];
            }
            $externalMinutes = $intervalHours * 60 + self::AUTOMATION_GRACE_MINUTES;
            $externalCutoff = $now->modify('-'.$externalMinutes.' minutes')->format('Y-m-d H:i:s.u');
            $transfer = $this->connection->fetchAssociative("SELECT object_name, byte_size FROM backup_transfer WHERE status = 'succeeded' AND destination_type = 'filesystem' AND completed_at >= ? ORDER BY completed_at DESC LIMIT 1", [$externalCutoff]);
            if (false === $transfer || ($available && (!\is_string($transfer['object_name']) || !is_numeric($transfer['byte_size']) || !$this->destination->hasCopy($transfer['object_name'], (int) $transfer['byte_size'])))) {
                $findings[] = ['code' => 'backup_external_recency', 'severity' => 'critical', 'summary' => 'No recent verified external backup copy is available.', 'remediation' => 'Run the operations scheduler and verify the approved destination.'];
            }
            if ('failed' === $this->connection->fetchOne("SELECT status FROM operations_run WHERE operation = 'backup' ORDER BY finished_at DESC LIMIT 1")) {
                $findings[] = ['code' => 'backup_automation_failed', 'severity' => 'critical', 'summary' => 'The most recent scheduled backup did not complete.', 'remediation' => 'Inspect the backup operation and verify a successful scheduled run.'];
            }
        }
        $lastRestore = $this->connection->fetchOne('SELECT MAX(restored_at) FROM backup_record');
        $restoreCutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-'.(int) $policy['restore_drill_interval_days'].' days');
        if (!\is_string($lastRestore) || new \DateTimeImmutable($lastRestore, new \DateTimeZone('UTC')) < $restoreCutoff) {
            $findings[] = ['code' => 'restore_drill_overdue', 'severity' => 'warning', 'summary' => 'No restore verification is recorded within the configured cadence.', 'remediation' => 'Perform a supervised restore drill in an isolated environment and preserve the evidence.'];
        }

        return $findings;
    }

    private function hasLocalCopy(mixed $name, mixed $bytes): bool
    {
        if (!\is_string($name) || !is_numeric($bytes) || 1 > (int) $bytes || 1 !== preg_match('/^backup-[0-9a-f-]{36}\.enxbackup$/D', $name)) {
            return false;
        }
        $path = $this->backupDirectory.'/'.$name;
        clearstatcache(true, $path);
        $stat = @lstat($path);

        return \is_array($stat) && 0o100000 === ($stat['mode'] & 0o170000) && 1 === $stat['nlink'] && (int) $bytes === $stat['size'] && is_readable($path);
    }

    private function safeRecoveryPackage(): bool
    {
        $stat = @lstat($this->recoveryKeyFile);
        if ('' === $this->recoveryKeyFile || !\is_array($stat) || 0o100000 !== ($stat['mode'] & 0o170000) || 1 !== $stat['nlink'] || 0 !== ($stat['mode'] & 0o077) || $stat['size'] < 1 || $stat['size'] > 4096) {
            return false;
        }
        try {
            $contents = file_get_contents($this->recoveryKeyFile);
            $envelope = false === $contents ? null : json_decode($contents, true, 8, JSON_THROW_ON_ERROR);

            if (!\is_array($envelope)
                || 'emailer-next-recovery-key-v1' !== ($envelope['format'] ?? null)
                || 'argon2id13' !== ($envelope['kdf'] ?? null)
                || 3 !== ($envelope['opslimit'] ?? null)
                || 67108864 !== ($envelope['memlimit'] ?? null)
                || !\is_string($envelope['salt'] ?? null)
                || !\is_string($envelope['nonce'] ?? null)
                || !\is_string($envelope['ciphertext'] ?? null)) {
                return false;
            }
            $salt = sodium_base642bin($envelope['salt'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING, '');
            $nonce = sodium_base642bin($envelope['nonce'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING, '');
            $ciphertext = sodium_base642bin($envelope['ciphertext'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING, '');

            return SODIUM_CRYPTO_PWHASH_SALTBYTES === \strlen($salt)
                && SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES === \strlen($nonce)
                && 48 === \strlen($ciphertext);
        } catch (\Throwable) {
            return false;
        }
    }
}

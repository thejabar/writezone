<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;

/**
 * WZ-41 Stage 1: community governance.
 *
 * The WZ-36 community platform modelled membership, roles and visibility, but not
 * the three things a community needs to be governed: rules a prospective member
 * sees before joining, role changes, and the resolution of a membership request
 * other than approval. Membership status already had 'declined', but nothing
 * distinguished a withdrawal from a refusal.
 *
 * The design decision worth recording: a refusal is NOT a new ENUM value. An
 * earlier draft of this migration extended community_members.status with
 * 'rejected', and the migration DDL auditor classified the result as
 * `non-idempotent`, correctly: an ENUM MODIFY assembled from a runtime-discovered
 * column definition cannot be verified statically, and the auditor's rule is that
 * anything it cannot parse is never treated as safe. The fix is not a weaker
 * check, it is a different shape.
 *
 * So the membership *state* stays 'declined' (the status the Requester or the
 * moderator produces by resolving the row) and the reason moves to its own
 * column: `decline_reason`. This records why a membership ended, which is more
 * useful than another status value, and it is a plain additive ALTER the auditor
 * can verify.
 *
 * RE-RUNNABLE BY CONSTRUCTION: every ALTER is guarded by an information_schema
 * check, so a re-run is a no-op.
 */
final class CommunityGovernance implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        // Rules a prospective member agrees to. NULL means none are set, which is
        // different from empty rules a manager chose to save.
        if (! $this->columnExists($pdo, 'communities', 'rules')) {
            $pdo->exec("ALTER TABLE communities ADD COLUMN rules TEXT NULL DEFAULT NULL");
        }

        // Why a membership is no longer active. NULL for a withdrawal, which the
        // user themselves produced; 'request_rejected' when a manager refused it.
        // A recorded decision is not the absence of one.
        if (! $this->columnExists($pdo, 'community_members', 'decline_reason')) {
            $pdo->exec("ALTER TABLE community_members ADD COLUMN decline_reason VARCHAR(40) NULL DEFAULT NULL");
        }
    }

    private function columnExists(PDO $pdo, string $table, string $column): bool
    {
        $present = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
        );
        $present->execute([':t' => $table, ':c' => $column]);
        return (int) $present->fetchColumn() > 0;
    }

    private function addColumn(PDO $pdo, string $table, string $column, string $ddl): void
    {
        $present = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
        );
        $present->execute([':t' => $table, ':c' => $column]);
        if ((int) $present->fetchColumn() === 0) {
            $pdo->exec($ddl);
        }
    }
}

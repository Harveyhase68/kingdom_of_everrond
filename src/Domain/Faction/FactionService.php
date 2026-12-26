<?php

declare(strict_types=1);

namespace Everrond\Domain\Faction;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;

/**
 * Manages Factions ("Fraktionen") with full governance rules:
 * - Founding requires 5 consenting members (status transitions forming -> active at 5 members)
 * - Leaving imposes a 7-day rejoin/join cooldown
 * - Leaving imposes a 14-day one-way non-aggression period against former faction members
 *   (former faction members may attack the departed player immediately)
 * - Founder leaving transfers leadership to the oldest active member
 * - Founder offline >= 7 days allows members to nominate & elect a new founder with >50% vote
 * - Majority (>50%) vote dissolves the faction; 0 members auto-deletes the faction
 */
final readonly class FactionService
{
    public function __construct(
        private Connection $db,
        private GameRules $rules,
    ) {}

    /**
     * Proposes a new faction (starts in 'forming' status until 5 players join).
     *
     * @return array<string, mixed>
     */
    public function proposeFaction(int $founderUserId, string $name, string $tag, ?int $now = null): array
    {
        $now ??= time();
        $name = trim($name);
        $tag = strtoupper(trim($tag));
        if (strlen($name) < 3 || strlen($tag) < 2 || strlen($tag) > 10) {
            throw new DomainException('Faction name (min 3 chars) and tag (2-10 chars) required.', 'invalid_faction_details', 400);
        }

        return $this->db->transaction(function () use ($founderUserId, $name, $tag, $now): array {
            $this->assertCanJoinFaction($founderUserId, $now);

            $this->db->execute(
                "INSERT INTO faction (fact_name, fact_tag, fact_founder_user_id, fact_status, fact_created_at)
                 VALUES (:name, :tag, :founder, 'forming', :now)",
                [':name' => $name, ':tag' => $tag, ':founder' => $founderUserId, ':now' => $now],
            );
            $factionId = $this->db->lastInsertId();

            $this->db->execute(
                "INSERT INTO faction_member (fcmb_faction_id, fcmb_user_id, fcmb_role, fcmb_status, fcmb_joined_at)
                 VALUES (:fid, :uid, 'founder', 'active', :now)",
                [':fid' => $factionId, ':uid' => $founderUserId, ':now' => $now],
            );

            return [
                'faction_id' => $factionId,
                'name' => $name,
                'tag' => $tag,
                'status' => 'forming',
                'member_count' => 1,
                'required_members' => $this->requiredFoundingMembers(),
            ];
        });
    }

    /**
     * Joins a forming or active faction. Activates a forming faction once 5 members are signed up.
     *
     * @return array{faction_id: int, status: string, member_count: int}
     */
    public function joinFaction(int $userId, int $factionId, ?int $now = null): array
    {
        $now ??= time();

        return $this->db->transaction(function () use ($userId, $factionId, $now): array {
            $this->assertCanJoinFaction($userId, $now);

            $faction = $this->db->fetchOne(
                'SELECT * FROM faction WHERE fact_id = :fid' . $this->db->forUpdateSuffix(),
                [':fid' => $factionId],
            );
            if ($faction === null || (string) $faction['fact_status'] === 'dissolved') {
                throw new DomainException('Faction not found or dissolved.', 'faction_not_found', 404);
            }

            $this->db->execute(
                "INSERT INTO faction_member (fcmb_faction_id, fcmb_user_id, fcmb_role, fcmb_status, fcmb_joined_at)
                 VALUES (:fid, :uid, 'member', 'active', :now)",
                [':fid' => $factionId, ':uid' => $userId, ':now' => $now],
            );

            $countRow = $this->db->fetchOne(
                "SELECT COUNT(*) AS cnt FROM faction_member WHERE fcmb_faction_id = :fid AND fcmb_status = 'active'",
                [':fid' => $factionId],
            );
            $count = $countRow !== null ? (int) $countRow['cnt'] : 1;
            $status = (string) $faction['fact_status'];

            if ($status === 'forming' && $count >= $this->requiredFoundingMembers()) {
                $status = 'active';
                $this->db->execute("UPDATE faction SET fact_status = 'active' WHERE fact_id = :fid", [':fid' => $factionId]);
            }

            return [
                'faction_id' => $factionId,
                'status' => $status,
                'member_count' => $count,
            ];
        });
    }

    /**
     * Leaves a faction: applies 7-day rejoin cooldown & 14-day ex-member non-aggression timer,
     * transfers founder title to the oldest remaining member, or auto-deletes if last member leaves.
     *
     * @return array{left: bool, new_founder_user_id: ?int, faction_deleted: bool}
     */
    public function leaveFaction(int $userId, ?int $now = null): array
    {
        $now ??= time();
        $facCfg = $this->rules->section('faction');
        $cooldownDays = is_int($facCfg['leave_cooldown_days'] ?? null) ? $facCfg['leave_cooldown_days'] : 7;
        $napDays = is_int($facCfg['former_member_non_aggression_days'] ?? null) ? $facCfg['former_member_non_aggression_days'] : 14;

        return $this->db->transaction(function () use ($userId, $now, $cooldownDays, $napDays): array {
            $member = $this->db->fetchOne(
                "SELECT * FROM faction_member WHERE fcmb_user_id = :uid AND fcmb_status = 'active'" . $this->db->forUpdateSuffix(),
                [':uid' => $userId],
            );
            if ($member === null) {
                throw new DomainException('You are not currently in a faction.', 'not_in_faction', 400);
            }

            $factionId = (int) $member['fcmb_faction_id'];
            $wasFounder = (string) $member['fcmb_role'] === 'founder';

            $this->db->execute(
                "UPDATE faction_member
                 SET fcmb_status = 'left',
                     fcmb_left_at = :now,
                     fcmb_rejoin_cooldown_until = :cd,
                     fcmb_non_aggression_until = :nap
                 WHERE fcmb_id = :id",
                [
                    ':now' => $now,
                    ':cd' => $now + ($cooldownDays * 86400),
                    ':nap' => $now + ($napDays * 86400),
                    ':id' => (int) $member['fcmb_id'],
                ],
            );

            $remaining = $this->db->fetchAll(
                "SELECT * FROM faction_member WHERE fcmb_faction_id = :fid AND fcmb_status = 'active' ORDER BY fcmb_joined_at ASC, fcmb_id ASC",
                [':fid' => $factionId],
            );

            if ($remaining === []) {
                $this->db->execute('DELETE FROM faction WHERE fact_id = :fid', [':fid' => $factionId]);
                return ['left' => true, 'new_founder_user_id' => null, 'faction_deleted' => true];
            }

            $newFounderId = null;
            if ($wasFounder) {
                $oldest = $remaining[0];
                $newFounderId = (int) $oldest['fcmb_user_id'];
                $this->db->execute(
                    "UPDATE faction_member SET fcmb_role = 'founder' WHERE fcmb_id = :id",
                    [':id' => (int) $oldest['fcmb_id']],
                );
                $this->db->execute(
                    'UPDATE faction SET fact_founder_user_id = :uid WHERE fact_id = :fid',
                    [':uid' => $newFounderId, ':fid' => $factionId],
                );
            }

            return ['left' => true, 'new_founder_user_id' => $newFounderId, 'faction_deleted' => false];
        });
    }

    /**
     * Votes to replace an inactive founder (>= 7 days offline) with a candidate member (>50% majority wins).
     *
     * @return array{votes: int, required: int, elected: bool}
     */
    public function voteNewFounder(int $voterUserId, int $candidateUserId, ?int $now = null): array
    {
        $now ??= time();
        $facCfg = $this->rules->section('faction');
        $offlineDays = is_int($facCfg['founder_offline_days_for_vote'] ?? null) ? $facCfg['founder_offline_days_for_vote'] : 7;

        return $this->db->transaction(function () use ($voterUserId, $candidateUserId, $now, $offlineDays): array {
            $voter = $this->requireActiveMember($voterUserId);
            $factionId = (int) $voter['fcmb_faction_id'];
            $faction = $this->db->fetchOne('SELECT * FROM faction WHERE fact_id = :fid', [':fid' => $factionId]);
            if ($faction === null) {
                throw new DomainException('Faction not found.', 'faction_not_found', 404);
            }

            $founderAcc = $this->db->fetchOne('SELECT usac_last_active_at FROM user_account WHERE usac_id = :uid', [':uid' => (int) $faction['fact_founder_user_id']]);
            if ($founderAcc === null || ($now - (int) $founderAcc['usac_last_active_at']) < ($offlineDays * 86400)) {
                throw new DomainException('Founder must be offline for at least 7 days before a succession vote.', 'founder_not_offline', 400);
            }

            $candidate = $this->db->fetchOne(
                "SELECT fcmb_id FROM faction_member WHERE fcmb_faction_id = :fid AND fcmb_user_id = :cid AND fcmb_status = 'active'",
                [':fid' => $factionId, ':cid' => $candidateUserId],
            );
            if ($candidate === null) {
                throw new DomainException('Candidate must be an active faction member.', 'invalid_candidate', 400);
            }

            $this->db->execute(
                "DELETE FROM faction_vote WHERE fcvt_faction_id = :fid AND fcvt_vote_type = 'new_founder' AND fcvt_voter_user_id = :vid",
                [':fid' => $factionId, ':vid' => $voterUserId],
            );
            $this->db->execute(
                "INSERT INTO faction_vote (fcvt_faction_id, fcvt_vote_type, fcvt_candidate_user_id, fcvt_voter_user_id, fcvt_created_at)
                 VALUES (:fid, 'new_founder', :cid, :vid, :now)",
                [':fid' => $factionId, ':cid' => $candidateUserId, ':vid' => $voterUserId, ':now' => $now],
            );

            $activeMembers = $this->countActiveMembers($factionId);
            $required = (int) floor($activeMembers / 2) + 1;

            $votesRow = $this->db->fetchOne(
                "SELECT COUNT(*) AS cnt FROM faction_vote WHERE fcvt_faction_id = :fid AND fcvt_vote_type = 'new_founder' AND fcvt_candidate_user_id = :cid",
                [':fid' => $factionId, ':cid' => $candidateUserId],
            );
            $votes = $votesRow !== null ? (int) $votesRow['cnt'] : 0;
            $elected = $votes >= $required;

            if ($elected) {
                $this->db->execute(
                    "UPDATE faction_member SET fcmb_role = 'member' WHERE fcmb_faction_id = :fid AND fcmb_role = 'founder'",
                    [':fid' => $factionId],
                );
                $this->db->execute(
                    "UPDATE faction_member SET fcmb_role = 'founder' WHERE fcmb_faction_id = :fid AND fcmb_user_id = :cid AND fcmb_status = 'active'",
                    [':fid' => $factionId, ':cid' => $candidateUserId],
                );
                $this->db->execute('UPDATE faction SET fact_founder_user_id = :cid WHERE fact_id = :fid', [':cid' => $candidateUserId, ':fid' => $factionId]);
                $this->db->execute("DELETE FROM faction_vote WHERE fcvt_faction_id = :fid AND fcvt_vote_type = 'new_founder'", [':fid' => $factionId]);
            }

            return ['votes' => $votes, 'required' => $required, 'elected' => $elected];
        });
    }

    /**
     * Votes to dissolve the faction (>50% majority immediately dissolves it).
     *
     * @return array{votes: int, required: int, dissolved: bool}
     */
    public function voteDissolve(int $voterUserId, ?int $now = null): array
    {
        $now ??= time();

        return $this->db->transaction(function () use ($voterUserId, $now): array {
            $voter = $this->requireActiveMember($voterUserId);
            $factionId = (int) $voter['fcmb_faction_id'];

            $this->db->execute(
                "DELETE FROM faction_vote WHERE fcvt_faction_id = :fid AND fcvt_vote_type = 'dissolve' AND fcvt_voter_user_id = :vid",
                [':fid' => $factionId, ':vid' => $voterUserId],
            );
            $this->db->execute(
                "INSERT INTO faction_vote (fcvt_faction_id, fcvt_vote_type, fcvt_candidate_user_id, fcvt_voter_user_id, fcvt_created_at)
                 VALUES (:fid, 'dissolve', NULL, :vid, :now)",
                [':fid' => $factionId, ':vid' => $voterUserId, ':now' => $now],
            );

            $activeMembers = $this->countActiveMembers($factionId);
            $required = (int) floor($activeMembers / 2) + 1;
            $votesRow = $this->db->fetchOne(
                "SELECT COUNT(*) AS cnt FROM faction_vote WHERE fcvt_faction_id = :fid AND fcvt_vote_type = 'dissolve'",
                [':fid' => $factionId],
            );
            $votes = $votesRow !== null ? (int) $votesRow['cnt'] : 0;
            $dissolved = $votes >= $required;

            if ($dissolved) {
                $this->db->execute('DELETE FROM faction WHERE fact_id = :fid', [':fid' => $factionId]);
            }

            return ['votes' => $votes, 'required' => $required, 'dissolved' => $dissolved];
        });
    }

    private function assertCanJoinFaction(int $userId, int $now): void
    {
        $active = $this->db->fetchOne(
            "SELECT fcmb_id FROM faction_member WHERE fcmb_user_id = :uid AND fcmb_status = 'active'",
            [':uid' => $userId],
        );
        if ($active !== null) {
            throw new DomainException('You are already a member of a faction.', 'already_in_faction', 400);
        }

        $cooldown = $this->db->fetchOne(
            "SELECT fcmb_rejoin_cooldown_until FROM faction_member
             WHERE fcmb_user_id = :uid AND fcmb_status = 'left' AND fcmb_rejoin_cooldown_until > :now
             ORDER BY fcmb_rejoin_cooldown_until DESC LIMIT 1",
            [':uid' => $userId, ':now' => $now],
        );
        if ($cooldown !== null) {
            throw new DomainException('You must wait 7 days after leaving a faction before joining or founding another.', 'faction_leave_cooldown', 403);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requireActiveMember(int $userId): array
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM faction_member WHERE fcmb_user_id = :uid AND fcmb_status = 'active'",
            [':uid' => $userId],
        );
        if ($row === null) {
            throw new DomainException('You are not an active faction member.', 'not_in_faction', 403);
        }
        return $row;
    }

    private function countActiveMembers(int $factionId): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM faction_member WHERE fcmb_faction_id = :fid AND fcmb_status = 'active'",
            [':fid' => $factionId],
        );
        return $row !== null ? (int) $row['cnt'] : 0;
    }

    private function requiredFoundingMembers(): int
    {
        $facCfg = $this->rules->section('faction');
        return is_int($facCfg['founding_required_members'] ?? null) ? $facCfg['founding_required_members'] : 5;
    }
}

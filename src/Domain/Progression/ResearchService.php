<?php

declare(strict_types=1);

namespace Everrond\Domain\Progression;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;
use Everrond\Domain\Economy\ResourceLedger;

/**
 * Manages the Research Skill Tree (including Expansion Charter tile limits)
 * and Tier C Voluntary Long-Term Megaprojects (Cathedrals, Wonders, Irrigation, Trade Roads, Harbors, Expeditions).
 */
final readonly class ResearchService
{
    public function __construct(
        private Connection $db,
        private GameRules $rules,
        private ResourceLedger $ledger,
    ) {}

    /**
     * Starts upgrading a research technology (e.g. Expansion Charter Level 2 = 100 Gold + 2 days -> 3 expansion tiles).
     *
     * @return array{tech_key: string, target_level: int, cost_gold: float, finish_at: int}
     */
    public function startResearch(int $userId, int $settlementId, string $techKey, ?int $now = null): array
    {
        $now ??= time();
        $techs = $this->rules->mapSection('research');
        $def = $techs[$techKey] ?? null;
        if ($def === null) {
            throw new DomainException('Unknown research technology: ' . $techKey, 'unknown_tech', 400);
        }

        return $this->db->transaction(function () use ($userId, $settlementId, $techKey, $def, $now): array {
            $row = $this->db->fetchOne(
                'SELECT * FROM research_progress WHERE rspr_user_id = :uid AND rspr_tech_key = :tk' . $this->db->forUpdateSuffix(),
                [':uid' => $userId, ':tk' => $techKey],
            );

            $currentLevel = $row !== null ? (int) $row['rspr_level'] : 1;
            if ($row !== null && $row['rspr_finish_at'] !== null) {
                if ((int) $row['rspr_finish_at'] <= $now) {
                    $currentLevel = (int) $row['rspr_upgrading_to'];
                    $this->db->execute(
                        'UPDATE research_progress SET rspr_level = :lvl, rspr_upgrading_to = NULL, rspr_finish_at = NULL WHERE rspr_id = :id',
                        [':lvl' => $currentLevel, ':id' => (int) $row['rspr_id']],
                    );
                } else {
                    throw new DomainException('Research is already in progress for this technology.', 'research_in_progress', 409);
                }
            }

            $targetLevel = $currentLevel + 1;
            $baseGold = is_numeric($def['base_gold'] ?? null) ? (float) $def['base_gold'] : 100.0;
            $goldGrowth = is_numeric($def['gold_growth'] ?? null) ? (float) $def['gold_growth'] : 2.0;
            $baseSec = is_numeric($def['base_seconds'] ?? null) ? (float) $def['base_seconds'] : 86400.0;
            $timeGrowth = is_numeric($def['time_growth'] ?? null) ? (float) $def['time_growth'] : 1.5;

            $costGold = round($baseGold * ($goldGrowth ** max(0, $targetLevel - 2)), 2);
            $durationSec = (int) round($baseSec * ($timeGrowth ** max(0, $targetLevel - 2)));
            $finishAt = $now + $durationSec;

            $this->ledger->deductCosts($settlementId, ['gold' => $costGold]);

            if ($row === null) {
                $this->db->execute(
                    'INSERT INTO research_progress (rspr_user_id, rspr_tech_key, rspr_level, rspr_upgrading_to, rspr_finish_at)
                     VALUES (:uid, :tk, 1, :to, :fin)',
                    [':uid' => $userId, ':tk' => $techKey, ':to' => $targetLevel, ':fin' => $finishAt],
                );
            } else {
                $this->db->execute(
                    'UPDATE research_progress SET rspr_upgrading_to = :to, rspr_finish_at = :fin WHERE rspr_id = :id',
                    [':to' => $targetLevel, ':fin' => $finishAt, ':id' => (int) $row['rspr_id']],
                );
            }

            return [
                'tech_key' => $techKey,
                'target_level' => $targetLevel,
                'cost_gold' => $costGold,
                'finish_at' => $finishAt,
            ];
        });
    }

    public function completeDueResearch(?int $upTo = null): int
    {
        $now = $upTo ?? time();
        $due = $this->db->fetchAll(
            'SELECT rspr_id, rspr_upgrading_to FROM research_progress WHERE rspr_finish_at IS NOT NULL AND rspr_finish_at <= :ts',
            [':ts' => $now],
        );
        foreach ($due as $row) {
            $this->db->execute(
                'UPDATE research_progress SET rspr_level = :lvl, rspr_upgrading_to = NULL, rspr_finish_at = NULL WHERE rspr_id = :id',
                [':lvl' => (int) $row['rspr_upgrading_to'], ':id' => (int) $row['rspr_id']],
            );
        }
        return count($due);
    }

    /**
     * Contributes resources into a Tier C Voluntary Megaproject (Cathedral, World Wonder, Trade Road, Harbor, Great Irrigation, Expedition).
     *
     * @param array<string, float> $contribution
     * @return array{project_id: int, project_key: string, completed: bool, contributed: array<string, float>}
     */
    public function contributeToMegaproject(
        int $userId,
        int $settlementId,
        string $projectKey,
        array $contribution,
        ?int $now = null,
    ): array {
        $now ??= time();
        $projects = $this->rules->mapSection('megaprojects');
        $def = $projects[$projectKey] ?? null;
        if ($def === null) {
            throw new DomainException('Unknown megaproject: ' . $projectKey, 'unknown_megaproject', 400);
        }

        $requiredCost = is_array($def['cost'] ?? null) ? $def['cost'] : [];
        $scope = is_string($def['scope'] ?? null) ? $def['scope'] : 'player';

        return $this->db->transaction(function () use ($userId, $settlementId, $projectKey, $contribution, $def, $requiredCost, $scope, $now): array {
            $factionId = null;
            if ($scope === 'faction') {
                $fm = $this->db->fetchOne(
                    "SELECT fcmb_faction_id FROM faction_member WHERE fcmb_user_id = :uid AND fcmb_status = 'active' LIMIT 1",
                    [':uid' => $userId],
                );
                if ($fm === null) {
                    throw new DomainException('Active faction membership required for faction megaprojects.', 'faction_required', 403);
                }
                $factionId = (int) $fm['fcmb_faction_id'];
            }

            if ($scope === 'faction') {
                $existing = $this->db->fetchOne(
                    'SELECT * FROM megaproject WHERE mgpr_project_key = :pk AND mgpr_faction_id = :fid AND mgpr_is_completed = 0 LIMIT 1',
                    [':pk' => $projectKey, ':fid' => $factionId],
                );
            } else {
                $existing = $this->db->fetchOne(
                    'SELECT * FROM megaproject WHERE mgpr_project_key = :pk AND mgpr_owner_user_id = :uid AND mgpr_is_completed = 0 LIMIT 1',
                    [':pk' => $projectKey, ':uid' => $userId],
                );
            }

            if ($existing === null) {
                $this->db->execute(
                    'INSERT INTO megaproject (mgpr_project_key, mgpr_owner_user_id, mgpr_faction_id, mgpr_contributed_json, mgpr_is_completed, mgpr_created_at)
                     VALUES (:pk, :uid, :fid, :json, 0, :now)',
                    [
                        ':pk' => $projectKey,
                        ':uid' => $scope === 'player' ? $userId : null,
                        ':fid' => $factionId,
                        ':json' => '{}',
                        ':now' => $now,
                    ],
                );
                $projectId = $this->db->lastInsertId();
                $contributed = [];
            } else {
                $projectId = (int) $existing['mgpr_id'];
                $decoded = json_decode((string) $existing['mgpr_contributed_json'], true);
                $contributed = is_array($decoded) ? $decoded : [];
            }

            $actualDeduct = [];
            foreach ($contribution as $res => $amt) {
                if (!isset($requiredCost[$res]) || !is_numeric($requiredCost[$res]) || $amt <= 0.0) {
                    continue;
                }
                $already = is_numeric($contributed[$res] ?? null) ? (float) $contributed[$res] : 0.0;
                $remaining = max(0.0, (float) $requiredCost[$res] - $already);
                $apply = min($remaining, $amt);
                if ($apply > 0.0) {
                    $actualDeduct[$res] = $apply;
                    $contributed[$res] = round($already + $apply, 2);
                }
            }

            if ($actualDeduct === []) {
                throw new DomainException('No valid contribution resources remaining for this megaproject.', 'invalid_contribution', 400);
            }

            $this->ledger->deductCosts($settlementId, $actualDeduct);

            $completed = true;
            foreach ($requiredCost as $res => $reqAmt) {
                if (!is_string($res) || !is_numeric($reqAmt)) {
                    continue;
                }
                $cur = is_numeric($contributed[$res] ?? null) ? (float) $contributed[$res] : 0.0;
                if ($cur + 0.01 < (float) $reqAmt) {
                    $completed = false;
                    break;
                }
            }

            $this->db->execute(
                'UPDATE megaproject SET mgpr_contributed_json = :json, mgpr_is_completed = :done, mgpr_completed_at = :cat WHERE mgpr_id = :id',
                [
                    ':json' => json_encode($contributed, JSON_THROW_ON_ERROR),
                    ':done' => $completed ? 1 : 0,
                    ':cat' => $completed ? $now : null,
                    ':id' => $projectId,
                ],
            );

            if ($completed) {
                $prestige = is_int($def['prestige'] ?? null) ? $def['prestige'] : 500;
                $this->db->execute(
                    'UPDATE user_profile SET uspr_prestige = uspr_prestige + :p, uspr_score = uspr_score + :s WHERE uspr_user_id = :uid',
                    [':p' => $prestige, ':s' => $prestige, ':uid' => $userId],
                );
            }

            /** @var array<string, float> $typedContributed */
            $typedContributed = [];
            foreach ($contributed as $k => $v) {
                if (is_string($k) && is_numeric($v)) {
                    $typedContributed[$k] = (float) $v;
                }
            }

            return [
                'project_id' => $projectId,
                'project_key' => $projectKey,
                'completed' => $completed,
                'contributed' => $typedContributed,
            ];
        });
    }
}

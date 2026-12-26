<?php

declare(strict_types=1);

namespace Everrond\Domain\Building;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;
use Everrond\Domain\Economy\ResourceLedger;
use Everrond\Domain\Time\TickBankService;
use Everrond\Domain\Time\WorldClock;

/**
 * Manages unlimited-level building upgrades, the 10-slot construction queue,
 * partial cancellation refunds (60%), wage % sliders, per-building recipes,
 * and Tick-Bank construction acceleration.
 */
final readonly class BuildingQueueService
{
    public function __construct(
        private Connection $db,
        private GameRules $rules,
        private ResourceLedger $ledger,
        private TickBankService $tickBank,
    ) {}

    /**
     * Computes scaled-free unit cost for upgrading $buildingKey to $targetLevel (no hard max level!).
     *
     * @return array<string, float>
     */
    public function upgradeCost(string $buildingKey, int $targetLevel): array
    {
        $buildings = $this->rules->mapSection('buildings');
        $def = $buildings[$buildingKey] ?? null;
        if ($def === null) {
            throw new DomainException('Unknown building type: ' . $buildingKey, 'unknown_building', 400);
        }

        $growth = is_numeric($def['cost_growth'] ?? null) ? (float) $def['cost_growth'] : 1.40;
        $baseCost = is_array($def['base_cost'] ?? null) ? $def['base_cost'] : [];
        $factor = $growth ** max(0, $targetLevel - 1);

        $costs = [];
        foreach ($baseCost as $res => $amt) {
            if (is_string($res) && is_numeric($amt)) {
                $costs[$res] = round(((float) $amt) * $factor, 2);
            }
        }
        return $costs;
    }

    public function upgradeDurationSeconds(string $buildingKey, int $targetLevel, float $buildSpeedMult = 1.0): int
    {
        $buildings = $this->rules->mapSection('buildings');
        $def = $buildings[$buildingKey] ?? null;
        if ($def === null) {
            throw new DomainException('Unknown building type: ' . $buildingKey, 'unknown_building', 400);
        }

        $baseSec = is_numeric($def['base_time_seconds'] ?? null) ? (float) $def['base_time_seconds'] : 300.0;
        $growth = is_numeric($def['time_growth'] ?? null) ? (float) $def['time_growth'] : 1.32;
        $raw = $baseSec * ($growth ** max(0, $targetLevel - 1));
        return max(30, (int) round($raw / max(0.25, $buildSpeedMult)));
    }

    /**
     * Queues a building construction or level upgrade (up to 10 queued slots per settlement).
     *
     * @return array<string, mixed>
     */
    public function enqueueUpgrade(int $userId, int $settlementId, string $buildingKey, WorldClock $clock, ?int $now = null): array
    {
        $now ??= time();
        $queueCfg = $this->rules->section('building_queue');
        $maxSlots = is_int($queueCfg['max_slots'] ?? null) ? $queueCfg['max_slots'] : 10;

        return $this->db->transaction(function () use ($userId, $settlementId, $buildingKey, $clock, $now, $maxSlots): array {
            $settlement = $this->db->fetchOne(
                'SELECT * FROM settlement WHERE setl_id = :sid AND setl_user_id = :uid' . $this->db->forUpdateSuffix(),
                [':sid' => $settlementId, ':uid' => $userId],
            );
            if ($settlement === null) {
                throw new DomainException('Settlement not found.', 'settlement_not_found', 404);
            }

            $activeQueue = $this->db->fetchAll(
                "SELECT * FROM building_queue WHERE bdqu_settlement_id = :sid AND bdqu_status = 'queued' ORDER BY bdqu_finish_at ASC, bdqu_id ASC",
                [':sid' => $settlementId],
            );
            if (count($activeQueue) >= $maxSlots) {
                throw new DomainException('Construction queue is full (maximum 10 upgrades).', 'queue_full', 400);
            }

            $existing = $this->db->fetchOne(
                'SELECT sbdg_level FROM settlement_building WHERE sbdg_settlement_id = :sid AND sbdg_building_key = :bkey',
                [':sid' => $settlementId, ':bkey' => $buildingKey],
            );
            $currentLevel = $existing !== null ? (int) $existing['sbdg_level'] : 0;

            // Count already-queued upgrades for the same building to compute sequential target level
            $queuedForSame = 0;
            $lastFinish = $now;
            foreach ($activeQueue as $qItem) {
                if ((string) $qItem['bdqu_building_key'] === $buildingKey) {
                    $queuedForSame++;
                }
                $lastFinish = max($lastFinish, (int) $qItem['bdqu_finish_at']);
            }

            $targetLevel = $currentLevel + $queuedForSame + 1;
            $costs = $this->upgradeCost($buildingKey, $targetLevel);
            $this->ledger->deductCosts($settlementId, $costs);

            $mods = $clock->modifiersAt($now);
            $duration = $this->upgradeDurationSeconds($buildingKey, $targetLevel, $mods['build_mult']);
            $startedAt = $lastFinish;
            $finishAt = $startedAt + $duration;

            $this->db->execute(
                "INSERT INTO building_queue (bdqu_settlement_id, bdqu_building_key, bdqu_target_level, bdqu_cost_json, bdqu_started_at, bdqu_finish_at, bdqu_status)
                 VALUES (:sid, :bkey, :tlvl, :cost, :start, :finish, 'queued')",
                [
                    ':sid' => $settlementId,
                    ':bkey' => $buildingKey,
                    ':tlvl' => $targetLevel,
                    ':cost' => json_encode($costs, JSON_THROW_ON_ERROR),
                    ':start' => $startedAt,
                    ':finish' => $finishAt,
                ],
            );

            $queueId = $this->db->lastInsertId();

            return [
                'id' => $queueId,
                'building_key' => $buildingKey,
                'target_level' => $targetLevel,
                'costs' => $costs,
                'started_at' => $startedAt,
                'finish_at' => $finishAt,
            ];
        });
    }

    /**
     * Cancels a queued construction item, refunding a reduced ratio (60%) to prevent free gold/resource saving.
     *
     * @return array<string, float>
     */
    public function cancelQueuedItem(int $userId, int $settlementId, int $queueId): array
    {
        $queueCfg = $this->rules->section('building_queue');
        $refundRatio = is_numeric($queueCfg['cancel_refund_ratio'] ?? null) ? (float) $queueCfg['cancel_refund_ratio'] : 0.60;

        return $this->db->transaction(function () use ($userId, $settlementId, $queueId, $refundRatio): array {
            $item = $this->db->fetchOne(
                "SELECT q.*
                 FROM building_queue q
                 INNER JOIN settlement s ON s.setl_id = q.bdqu_settlement_id
                 WHERE q.bdqu_id = :qid AND q.bdqu_settlement_id = :sid AND s.setl_user_id = :uid AND q.bdqu_status = 'queued'" . $this->db->forUpdateSuffix(),
                [':qid' => $queueId, ':sid' => $settlementId, ':uid' => $userId],
            );
            if ($item === null) {
                throw new DomainException('Queued construction not found.', 'queue_item_not_found', 404);
            }

            $this->db->execute(
                "UPDATE building_queue SET bdqu_status = 'cancelled' WHERE bdqu_id = :qid",
                [':qid' => $queueId],
            );

            $decoded = json_decode((string) $item['bdqu_cost_json'], true);
            $refund = [];
            if (is_array($decoded)) {
                foreach ($decoded as $res => $amt) {
                    if (is_string($res) && is_numeric($amt)) {
                        $refund[$res] = round(((float) $amt) * $refundRatio, 2);
                    }
                }
            }

            $this->ledger->creditResources($settlementId, $refund, true);
            return $refund;
        });
    }

    /**
     * Spends Tick-Bank minutes to accelerate the active construction queue.
     *
     * @return array{effective_minutes: int, completed_count: int}
     */
    public function accelerateQueueWithTicks(int $userId, int $settlementId, int $minutesToSpend, ?int $now = null): array
    {
        $now ??= time();
        $effectiveMinutes = $this->tickBank->consumeMinutes($userId, $minutesToSpend, $now);
        $shiftSeconds = $effectiveMinutes * 60;

        $this->db->execute(
            "UPDATE building_queue
             SET bdqu_started_at = bdqu_started_at - :s1,
                 bdqu_finish_at = bdqu_finish_at - :s2
             WHERE bdqu_settlement_id = :sid AND bdqu_status = 'queued'",
            [':s1' => $shiftSeconds, ':s2' => $shiftSeconds, ':sid' => $settlementId],
        );

        $completed = $this->completeDueConstructions($settlementId, $now);
        return [
            'effective_minutes' => $effectiveMinutes,
            'completed_count' => $completed,
        ];
    }

    /**
     * Completes all construction queue entries whose finish timestamp <= $upToTimestamp.
     */
    public function completeDueConstructions(int $settlementId, int $upToTimestamp): int
    {
        $due = $this->db->fetchAll(
            "SELECT * FROM building_queue
             WHERE bdqu_settlement_id = :sid AND bdqu_status = 'queued' AND bdqu_finish_at <= :ts
             ORDER BY bdqu_finish_at ASC, bdqu_id ASC",
            [':sid' => $settlementId, ':ts' => $upToTimestamp],
        );

        $count = 0;
        foreach ($due as $item) {
            $bKey = (string) $item['bdqu_building_key'];
            $targetLevel = (int) $item['bdqu_target_level'];

            $existing = $this->db->fetchOne(
                'SELECT sbdg_id, sbdg_level FROM settlement_building WHERE sbdg_settlement_id = :sid AND sbdg_building_key = :bkey',
                [':sid' => $settlementId, ':bkey' => $bKey],
            );

            if ($existing === null) {
                $defaultRecipe = $this->defaultRecipeFor($bKey);
                $this->db->execute(
                    'INSERT INTO settlement_building (sbdg_settlement_id, sbdg_building_key, sbdg_level, sbdg_wage_percent, sbdg_active_recipe, sbdg_active_workers)
                     VALUES (:sid, :bkey, :lvl, 100, :recipe, 0)',
                    [':sid' => $settlementId, ':bkey' => $bKey, ':lvl' => $targetLevel, ':recipe' => $defaultRecipe],
                );
            } else {
                $newLvl = max((int) $existing['sbdg_level'] + 1, $targetLevel);
                $this->db->execute(
                    'UPDATE settlement_building SET sbdg_level = :lvl WHERE sbdg_id = :id',
                    [':lvl' => $newLvl, ':id' => (int) $existing['sbdg_id']],
                );
            }

            $this->db->execute(
                "UPDATE building_queue SET bdqu_status = 'completed' WHERE bdqu_id = :qid",
                [':qid' => (int) $item['bdqu_id']],
            );

            if ($bKey === 'warehouse') {
                $wh = $this->db->fetchOne(
                    "SELECT sbdg_level FROM settlement_building WHERE sbdg_settlement_id = :sid AND sbdg_building_key = 'warehouse'",
                    [':sid' => $settlementId],
                );
                $this->ledger->refreshStorageCaps($settlementId, $wh !== null ? (int) $wh['sbdg_level'] : 1);
            }

            $count++;
        }

        return $count;
    }

    /**
     * Sets wage % (0..150) for an extraction building (farm, mine, forestry, quarry, fishery, stables).
     */
    public function setBuildingWage(int $userId, int $settlementId, string $buildingKey, int $wagePercent): void
    {
        if ($wagePercent < 0 || $wagePercent > 150) {
            throw new DomainException('Wage percentage must be between 0 and 150.', 'invalid_wage_percent', 400);
        }
        $buildings = $this->rules->mapSection('buildings');
        $def = $buildings[$buildingKey] ?? null;
        if ($def === null || !((bool) ($def['is_extraction'] ?? false))) {
            throw new DomainException('Wage sliders only apply to raw resource extraction buildings.', 'not_extraction_building', 400);
        }

        $settlement = $this->db->fetchOne(
            'SELECT setl_id FROM settlement WHERE setl_id = :sid AND setl_user_id = :uid',
            [':sid' => $settlementId, ':uid' => $userId],
        );
        if ($settlement === null) {
            throw new DomainException('Settlement not found.', 'settlement_not_found', 404);
        }

        $this->db->execute(
            'UPDATE settlement_building SET sbdg_wage_percent = :wage WHERE sbdg_settlement_id = :sid AND sbdg_building_key = :bkey',
            [':wage' => $wagePercent, ':sid' => $settlementId, ':bkey' => $buildingKey],
        );
    }

    /**
     * Selects the active production recipe inside a processing building (Bakery, Blacksmith, Pottery, Goldsmith).
     */
    public function setBuildingRecipe(int $userId, int $settlementId, string $buildingKey, string $recipeKey): void
    {
        $buildings = $this->rules->mapSection('buildings');
        $def = $buildings[$buildingKey] ?? null;
        $recipes = is_array($def['recipes'] ?? null) ? $def['recipes'] : [];
        if ($def === null || !isset($recipes[$recipeKey])) {
            throw new DomainException('Invalid recipe for building ' . $buildingKey, 'invalid_recipe', 400);
        }

        $settlement = $this->db->fetchOne(
            'SELECT setl_id FROM settlement WHERE setl_id = :sid AND setl_user_id = :uid',
            [':sid' => $settlementId, ':uid' => $userId],
        );
        if ($settlement === null) {
            throw new DomainException('Settlement not found.', 'settlement_not_found', 404);
        }

        $this->db->execute(
            'UPDATE settlement_building SET sbdg_active_recipe = :recipe WHERE sbdg_settlement_id = :sid AND sbdg_building_key = :bkey',
            [':recipe' => $recipeKey, ':sid' => $settlementId, ':bkey' => $buildingKey],
        );
    }

    private function defaultRecipeFor(string $buildingKey): ?string
    {
        $buildings = $this->rules->mapSection('buildings');
        $recipes = $buildings[$buildingKey]['recipes'] ?? null;
        if (is_array($recipes) && $recipes !== []) {
            $firstKey = array_key_first($recipes);
            return is_string($firstKey) ? $firstKey : null;
        }
        return null;
    }
}

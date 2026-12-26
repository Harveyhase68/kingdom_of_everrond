<?php

declare(strict_types=1);

namespace Everrond\Tests;

use Everrond\Domain\DomainException;
use Everrond\Domain\Map\HexCoord;
use PHPUnit\Framework\TestCase;

final class MapAndMilitaryTest extends TestCase
{
    public function testWorldMapGeographyDynamicExpansionAndOutermostOutpostRule(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(36, $epoch);

        // Verify North/South sea and East/West border mountains exist
        $seaRow = $c->db->fetchOne("SELECT COUNT(*) AS cnt FROM map_tile WHERE mpti_terrain = 'sea'");
        $borderRow = $c->db->fetchOne("SELECT COUNT(*) AS cnt FROM map_tile WHERE mpti_terrain = 'border_mountain'");
        self::assertGreaterThan(0, (int) $seaRow['cnt']);
        self::assertGreaterThan(0, (int) $borderRow['cnt']);

        // Expand East/West dynamically
        $bounds = $c->mapGenerator->expandEastWest(4);
        self::assertSame(-4, $bounds['min_q']);
        self::assertSame(39, $bounds['max_q']);

        // Test A - B - C outpost line: middle outpost B must NOT be outermost; outer C must be outermost!
        $p = $c->auth->register('expander', 'SecurePass123!', '10.10.0.1', null, false, 'en', $epoch);
        $c->db->execute("UPDATE research_progress SET rspr_level = 5 WHERE rspr_user_id = :uid AND rspr_tech_key = 'expansion_charter'", [':uid' => $p['user_id']]);

        $capTile = $c->db->fetchOne('SELECT mpti_q, mpti_r FROM map_tile WHERE mpti_owner_user_id = :uid', [':uid' => $p['user_id']]);
        $q0 = (int) $capTile['mpti_q'];
        $r0 = (int) $capTile['mpti_r'];

        // Ensure 3 tiles East of capital are passable wild plains
        $ids = [];
        for ($step = 1; $step <= 3; $step++) {
            $c->db->execute(
                "UPDATE map_tile SET mpti_terrain = 'plains', mpti_owner_user_id = NULL, mpti_tile_role = 'wild' WHERE mpti_q = :q AND mpti_r = :r",
                [':q' => $q0 + $step, ':r' => $r0],
            );
            $row = $c->db->fetchOne('SELECT mpti_id FROM map_tile WHERE mpti_q = :q AND mpti_r = :r', [':q' => $q0 + $step, ':r' => $r0]);
            $ids[$step] = (int) $row['mpti_id'];
            $c->territory->claimAdjacentTile($p['user_id'], $ids[$step], 'outpost', $epoch);
        }

        // Middle outpost (step 2) sits between step 1 and step 3 -> NOT outermost!
        self::assertFalse($c->territory->isOutermostOutpost($ids[2]));
        // Outermost outpost (step 3) -> IS outermost!
        self::assertTrue($c->territory->isOutermostOutpost($ids[3]));
    }

    public function testSurroundedCapitalImmunityAndCombatInfirmaryRecovery(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(36, $epoch);
        $clock = $c->worldClock();

        $att = $c->auth->register('attacker_one', 'SecurePass123!', '10.10.0.2', null, false, 'en', $epoch);
        $def = $c->auth->register('defender_one', 'SecurePass123!', '10.10.0.3', null, false, 'en', $epoch);

        $c->db->execute('UPDATE settlement SET setl_population = 120000 WHERE setl_id IN (:s1, :s2)', [':s1' => $att['settlement_id'], ':s2' => $def['settlement_id']]);
        $c->ledger->creditResources($att['settlement_id'], ['gold' => 5000, 'wood' => 5000, 'swords' => 100, 'shields' => 100], true);
        $c->ledger->creditResources($def['settlement_id'], ['gold' => 5000, 'wood' => 5000, 'swords' => 100, 'shields' => 100], true);

        $c->military->trainTroops($att['user_id'], $att['settlement_id'], 'swordsmen', 15);
        $c->military->trainTroops($def['user_id'], $def['settlement_id'], 'peasant_militia', 15);

        $defTile = $c->db->fetchOne('SELECT mpti_id, mpti_q, mpti_r FROM map_tile WHERE mpti_settlement_id = :sid', [':sid' => $def['settlement_id']]);

        // Surround defender's capital completely with outposts -> direct attack must be blocked
        $coord = new HexCoord((int) $defTile['mpti_q'], (int) $defTile['mpti_r']);
        foreach ($coord->neighbors() as $n) {
            $c->db->execute(
                "UPDATE map_tile SET mpti_terrain = 'plains', mpti_owner_user_id = :uid, mpti_tile_role = 'outpost' WHERE mpti_q = :q AND mpti_r = :r",
                [':uid' => $def['user_id'], ':q' => $n->q, ':r' => $n->r],
            );
        }

        try {
            $c->military->dispatchAttack($att['user_id'], $att['settlement_id'], (int) $defTile['mpti_id'], ['swordsmen' => 10], $clock, $epoch);
            self::fail('Expected surrounded capital to reject direct attack');
        } catch (DomainException $e) {
            self::assertSame('capital_surrounded', $e->errorCode);
        }

        // Open one gap around capital -> attack succeeds, loots 50% pocket gold, sends wounded troops to 24-48h infirmary (zero permanent loss)
        $firstNeighbor = $coord->neighbors()[0];
        $c->db->execute(
            "UPDATE map_tile SET mpti_owner_user_id = NULL, mpti_tile_role = 'wild' WHERE mpti_q = :q AND mpti_r = :r",
            [':q' => $firstNeighbor->q, ':r' => $firstNeighbor->r],
        );

        // Test cancelling an active march returns troops cleanly
        $cancelMarch = $c->military->dispatchAttack($att['user_id'], $att['settlement_id'], (int) $defTile['mpti_id'], ['swordsmen' => 5], $clock, $epoch);
        $cancelled = $c->military->cancelAttackMarch($att['user_id'], $cancelMarch['march_id']);
        self::assertSame(5, $cancelled['returned_units']['swordsmen']);

        $march = $c->military->dispatchAttack($att['user_id'], $att['settlement_id'], (int) $defTile['mpti_id'], ['swordsmen' => 15], $clock, $epoch);
        $reports = $c->military->resolveDueAttacks($clock, $march['arrive_at'] + 10);
        self::assertCount(1, $reports);
        self::assertSame('attacker', $reports[0]['winner']);
        self::assertGreaterThan(0.0, $reports[0]['looted_gold']);

        // Verify wounded troops entered infirmary and fully return after 49 hours!
        $infBefore = $c->db->fetchOne('SELECT COALESCE(SUM(trinf_count), 0) AS cnt FROM troop_infirmary WHERE trinf_settlement_id = :sid', [':sid' => $def['settlement_id']]);
        self::assertGreaterThan(0, (int) $infBefore['cnt']);

        $c->economy->simulateSettlement($def['settlement_id'], $clock, $march['arrive_at'] + (49 * 3600));
        $infAfter = $c->db->fetchOne('SELECT COALESCE(SUM(trinf_count), 0) AS cnt FROM troop_infirmary WHERE trinf_settlement_id = :sid', [':sid' => $def['settlement_id']]);
        self::assertSame(0, (int) $infAfter['cnt']);
    }

    public function testTimedOutpostExpansionAndRulerCancel(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(36, $epoch);

        $p = $c->auth->register('pioneer_king', 'SecurePass123!', '10.10.0.9', null, false, 'en', $epoch);
        $cap = $c->db->fetchOne('SELECT mpti_q, mpti_r FROM map_tile WHERE mpti_owner_user_id = :uid', [':uid' => $p['user_id']]);
        $neighbor = (new HexCoord((int) $cap['mpti_q'], (int) $cap['mpti_r']))->neighbors()[0];

        $c->db->execute(
            "UPDATE map_tile SET mpti_terrain = 'plains', mpti_owner_user_id = NULL, mpti_tile_role = 'wild' WHERE mpti_q = :q AND mpti_r = :r",
            [':q' => $neighbor->q, ':r' => $neighbor->r],
        );
        $target = $c->db->fetchOne('SELECT mpti_id FROM map_tile WHERE mpti_q = :q AND mpti_r = :r', [':q' => $neighbor->q, ':r' => $neighbor->r]);

        // Start timed outpost expansion (10m travel + 4h build)
        $task = $c->territory->startOutpostExpansion($p['user_id'], (int) $target['mpti_id'], 'outpost', $epoch);
        self::assertSame(600, $task['travel_seconds']);
        self::assertSame(14400, $task['build_seconds']);

        // Immediately queue a Church visit: must chain right after 10m travel (NOT after 4h build!)
        $church = $c->quests->startRulerActivity($p['user_id'], 'visit_church', $epoch);
        self::assertSame($task['travel_until'], $church['started_at']);
        self::assertSame($task['travel_until'] + 900, $church['complete_at']);

        // Ruler live position reports moving toward target hex
        $pos = $c->territory->getRulerPosition($p['user_id'], $epoch + 100);
        self::assertTrue($pos['is_moving']);
        self::assertSame($neighbor->q, $pos['target_q']);
        self::assertSame($neighbor->r, $pos['target_r']);

        // Cancel both tasks frees ruler; re-starting and advancing time claims the outpost
        $c->territory->cancelRulerTask($p['user_id'], $church['task_id'], $epoch + 10);
        $c->territory->cancelRulerTask($p['user_id'], $task['task_id'], $epoch + 10);
        $task2 = $c->territory->startOutpostExpansion($p['user_id'], (int) $target['mpti_id'], 'outpost', $epoch + 20);
        $done = $c->territory->completeDueRulerTasks($task2['finish_at'] + 1);
        self::assertSame(1, $done);

        $claimed = $c->db->fetchOne('SELECT mpti_owner_user_id, mpti_tile_role FROM map_tile WHERE mpti_id = :tid', [':tid' => (int) $target['mpti_id']]);
        self::assertSame($p['user_id'], (int) $claimed['mpti_owner_user_id']);
        self::assertSame('outpost', (string) $claimed['mpti_tile_role']);

        // Second outpost build duration is strictly longer than 4 hours!
        $dur2 = $c->territory->expansionDurations($p['user_id']);
        self::assertGreaterThan(14400, $dur2['build_seconds']);
    }

    public function testNewPlayerSpawnSpacingAtLeastTwelveHexes(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(60, $epoch);

        $p1 = $c->auth->register('lord_alpha', 'SecurePass123!', '10.11.0.1', null, false, 'en', $epoch);
        $p2 = $c->auth->register('lord_beta', 'SecurePass123!', '10.11.0.2', null, false, 'en', $epoch);

        $t1 = $c->db->fetchOne('SELECT mpti_q, mpti_r FROM map_tile WHERE mpti_settlement_id = :sid', [':sid' => $p1['settlement_id']]);
        $t2 = $c->db->fetchOne('SELECT mpti_q, mpti_r FROM map_tile WHERE mpti_settlement_id = :sid', [':sid' => $p2['settlement_id']]);

        $dist = (new HexCoord((int) $t1['mpti_q'], (int) $t1['mpti_r']))->distanceTo(new HexCoord((int) $t2['mpti_q'], (int) $t2['mpti_r']));
        self::assertGreaterThanOrEqual(12, $dist);
    }

    public function testPermanentGarrisonRequiredForCastleWall(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(36, $epoch);

        $p = $c->auth->register('fortress_king', 'SecurePass123!', '10.10.0.4', null, false, 'en', $epoch);
        $c->db->execute('UPDATE settlement SET setl_population = 120000 WHERE setl_id = :sid', [':sid' => $p['settlement_id']]);
        $c->ledger->creditResources($p['settlement_id'], ['stone' => 5000, 'iron_ingot' => 500, 'gold' => 5000, 'wood' => 5000], true);
        $capTile = $c->db->fetchOne('SELECT setl_tile_id FROM settlement WHERE setl_id = :sid', [':sid' => $p['settlement_id']]);

        // Without 25 garrison troops, castle_wall fails
        try {
            $c->military->buildDefense($p['user_id'], $p['settlement_id'], (int) $capTile['setl_tile_id'], 'castle_wall');
            self::fail('Expected insufficient_garrison_troops');
        } catch (DomainException $e) {
            self::assertSame('insufficient_garrison_troops', $e->errorCode);
        }

        // Train 30 militia -> castle_wall succeeds and permanently garrisons 25 troops
        $c->military->trainTroops($p['user_id'], $p['settlement_id'], 'peasant_militia', 30);
        $built = $c->military->buildDefense($p['user_id'], $p['settlement_id'], (int) $capTile['setl_tile_id'], 'castle_wall');
        self::assertSame(25, $built['garrison_troops']);
    }
}

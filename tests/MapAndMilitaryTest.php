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

    public function testPermanentGarrisonRequiredForCastleWall(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(36, $epoch);

        $p = $c->auth->register('fortress_king', 'SecurePass123!', '10.10.0.4', null, false, 'en', $epoch);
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

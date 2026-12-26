<?php

declare(strict_types=1);

namespace Everrond\Tests;

use Everrond\Domain\DomainException;
use PHPUnit\Framework\TestCase;

final class EconomyAndWaterTest extends TestCase
{
    public function testZeroStartPopulationGrowsAfterFirstHouseAndContinuousTickAccrual(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(36, $epoch);
        $clock = $c->worldClock();

        $p = $c->auth->register('econ_lord', 'SecurePass123!', '192.168.1.10', null, false, 'en', $epoch);
        $sid = $p['settlement_id'];

        // Before building the first house, population stays 0 and advanced resources start at 0
        $snap0 = $c->economy->simulateSettlement($sid, $clock, $epoch + 3600);
        self::assertEquals(0.0, $snap0['population']);
        self::assertSame(0, $snap0['housing_capacity']);
        self::assertEquals(0.0, $snap0['resources']['fish']['amount']);
        self::assertEquals(0.0, $snap0['resources']['iron_ore']['amount']);
        self::assertEquals(0.0, $snap0['resources']['swords']['amount']);

        // Continuous Tick Bank accrued while time passed (starter 60 + 22 min in 1 hour = 82)
        $prof = $c->db->fetchOne('SELECT uspr_tick_minutes FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $p['user_id']]);
        self::assertGreaterThan(60, (int) $prof['uspr_tick_minutes']);

        // Build first House -> finishes in 60s -> citizens immigrate and work the lowered-wage iron mine
        $c->buildingQueue->setBuildingWage($p['user_id'], $sid, 'iron_mine', 50);
        $c->buildingQueue->enqueueUpgrade($p['user_id'], $sid, 'house', $clock, $epoch + 3600);

        $snap12 = $c->economy->simulateSettlement($sid, $clock, $epoch + 43200);
        self::assertGreaterThan(20.0, $snap12['population']);
        self::assertSame(150, $snap12['housing_capacity']);
        // Iron ore mined is actively smelted into iron ingots by the starter blacksmith
        $totalIron = $snap12['resources']['iron_ore']['amount'] + $snap12['resources']['iron_ingot']['amount'];
        self::assertGreaterThan(0.0, $totalIron);
        self::assertSame(50, $snap12['buildings']['iron_mine']['wage_percent']);

        // Non-extraction buildings reject wage slider changes
        $this->expectException(DomainException::class);
        $c->buildingQueue->setBuildingWage($p['user_id'], $sid, 'bakery', 50);
    }

    public function testBuildingQueueTenSlotLimitAndPartialCancelRefund(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(36, $epoch);
        $clock = $c->worldClock();

        $p = $c->auth->register('builder_lord', 'SecurePass123!', '192.168.1.11', null, false, 'en', $epoch);
        $sid = $p['settlement_id'];
        $c->ledger->creditResources($sid, ['wood' => 100000, 'stone' => 100000, 'gold' => 100000], true);

        $firstId = 0;
        for ($i = 0; $i < 10; $i++) {
            $q = $c->buildingQueue->enqueueUpgrade($p['user_id'], $sid, 'house', $clock, $epoch);
            if ($i === 0) {
                $firstId = (int) $q['id'];
            }
        }

        // 11th slot must be rejected
        try {
            $c->buildingQueue->enqueueUpgrade($p['user_id'], $sid, 'house', $clock, $epoch);
            self::fail('Expected 11th queue item to fail');
        } catch (DomainException $e) {
            self::assertSame('queue_full', $e->errorCode);
        }

        // Cancel returns 60% refund (strictly less than 100% build cost)
        $refund = $c->buildingQueue->cancelQueuedItem($p['user_id'], $sid, $firstId);
        self::assertGreaterThan(0.0, $refund['wood'] ?? 0.0);
    }

    public function testVaultTerritorialFeesAndWithdrawProtection(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(36, $epoch);

        $p1 = $c->auth->register('vault_owner', 'SecurePass123!', '192.168.1.12', null, false, 'en', $epoch);
        $p2 = $c->auth->register('foreign_lord', 'SecurePass123!', '192.168.1.13', null, false, 'en', $epoch);

        // Vault level 0 rejects deposit
        try {
            $c->vault->depositFromPocket($p1['user_id'], $p1['settlement_id'], 50);
            self::fail('Expected vault_required exception');
        } catch (DomainException $e) {
            self::assertSame('vault_required', $e->errorCode);
        }

        // Grant vault level 2
        $c->db->execute(
            "INSERT INTO settlement_building (sbdg_settlement_id, sbdg_building_key, sbdg_level, sbdg_wage_percent, sbdg_active_workers)
             VALUES (:sid, 'vault', 2, 100, 0)",
            [':sid' => $p1['settlement_id']],
        );

        // Own territory deposit: 0% fee
        $ownDep = $c->vault->depositFromPocket($p1['user_id'], $p1['settlement_id'], 100);
        self::assertEquals(100.0, $ownDep['deposited']);
        self::assertEquals(0.0, $ownDep['fee_paid']);

        // Foreign territory deposit: 50% fee goes to foreign player
        $foreignTile = $c->db->fetchOne('SELECT setl_tile_id FROM settlement WHERE setl_id = :sid', [':sid' => $p2['settlement_id']]);
        $beforeForeign = $c->db->fetchOne('SELECT setl_gold_pocket FROM settlement WHERE setl_id = :sid', [':sid' => $p2['settlement_id']]);

        $forDep = $c->vault->depositFromPocket($p1['user_id'], $p1['settlement_id'], 100, (int) $foreignTile['setl_tile_id']);
        self::assertEquals(50.0, $forDep['deposited']);
        self::assertEquals(50.0, $forDep['fee_paid']);

        $afterForeign = $c->db->fetchOne('SELECT setl_gold_pocket FROM settlement WHERE setl_id = :sid', [':sid' => $p2['settlement_id']]);
        self::assertSame((int) $beforeForeign['setl_gold_pocket'] + 50000, (int) $afterForeign['setl_gold_pocket']);

        // Withdrawing from vault on foreign territory is forbidden
        $this->expectException(DomainException::class);
        $c->vault->withdrawToPocket($p1['user_id'], $p1['settlement_id'], 10, (int) $foreignTile['setl_tile_id']);
    }

    public function testWaterDroughtImpactAndDepopulationFloor(): void
    {
        $c = TestHarness::boot(36, 1767225600);

        $eval = $c->waterSystem->evaluate(
            population: 500.0,
            wellLevel: 0,
            aqueductLevel: 0,
            farmLevel: 3,
            irrigationResearchLevel: 1,
            hasGreatIrrigation: false,
            territoryWaterBonus: 0.5,
            hasRiver: false,
            weatherWaterMult: 0.45,
            storedWater: 0.0,
        );
        self::assertTrue($eval['rebellion_risk']);
        self::assertLessThan(0.5, $eval['crop_water_factor']);

        // Even after 1000 hours at 0 happiness, population never drops below protection floor (30)
        $afterPop = $c->population->simulateGrowth(80.0, 200, 0, 1, 'mayor', 1000.0);
        self::assertGreaterThanOrEqual(30.0, $afterPop);
    }

    public function testLateStarterTickBankBoundedCatchUp(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(36, $epoch);

        $late = $c->auth->register('late_hero', 'SecurePass123!', '192.168.1.99', null, false, 'en', $epoch + (100 * 86400));
        $prof = $c->db->fetchOne('SELECT uspr_tick_minutes FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $late['user_id']]);
        self::assertSame(10080, (int) $prof['uspr_tick_minutes']);

        $burst = $c->economy->applyProductionTickBurst($late['user_id'], $late['settlement_id'], 120, $c->worldClock(), $epoch + (100 * 86400));
        self::assertSame(120, $burst['tick_burst_effective_minutes']);
    }
}

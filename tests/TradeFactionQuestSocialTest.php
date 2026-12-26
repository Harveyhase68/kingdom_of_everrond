<?php

declare(strict_types=1);

namespace Everrond\Tests;

use Everrond\Domain\DomainException;
use PHPUnit\Framework\TestCase;

final class TradeFactionQuestSocialTest extends TestCase
{
    public function testMarketPriceCorridorSparsockenAntiPushAndOfflineTrader(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(36, $epoch);

        $p1 = $c->auth->register('trader_a', 'SecurePass123!', '10.20.0.1', null, false, 'en', $epoch);
        $p2 = $c->auth->register('trader_b', 'SecurePass123!', '10.20.0.2', null, false, 'en', $epoch);

        // Fantasy price (1,000,000 gold for grain) MUST be rejected
        try {
            $c->market->createOffer($p1['user_id'], $p1['settlement_id'], 'grain', 10, 1000000.0, 'trade', $epoch);
            self::fail('Expected price_out_of_bounds');
        } catch (DomainException $e) {
            self::assertSame('price_out_of_bounds', $e->errorCode);
        }

        // Anti-push: gold can NEVER be gifted
        try {
            $c->market->giftResourcesToWeakerPlayer($p1['user_id'], $p1['settlement_id'], $p2['user_id'], 'gold', 50);
            self::fail('Expected gold_gift_forbidden');
        } catch (DomainException $e) {
            self::assertSame('gold_gift_forbidden', $e->errorCode);
        }

        // Offline trader works only once target is offline >= 7 days, never takes gold
        $day8 = $epoch + (8 * 86400);
        $beforeGold = $c->db->fetchOne('SELECT setl_gold_pocket FROM settlement WHERE setl_id = :sid', [':sid' => $p2['settlement_id']]);
        $visit = $c->offlineTrader->sendTraderToOfflinePlayer($p1['user_id'], $p1['settlement_id'], $p2['user_id'], $c->worldClock(), $day8);
        $afterGold = $c->db->fetchOne('SELECT setl_gold_pocket FROM settlement WHERE setl_id = :sid', [':sid' => $p2['settlement_id']]);

        self::assertGreaterThanOrEqual(5.0, $visit['ratio_percent']);
        self::assertLessThanOrEqual(10.0, $visit['ratio_percent']);
        self::assertArrayNotHasKey('gold', $visit['collected']);
        self::assertGreaterThanOrEqual((int) $beforeGold['setl_gold_pocket'], (int) $afterGold['setl_gold_pocket']);
    }

    public function testFactionFivePlayerFoundingCooldownSuccessionAndSparsocken(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(36, $epoch);

        $users = [];
        for ($i = 1; $i <= 5; $i++) {
            $users[] = $c->auth->register('fac_u' . $i, 'SecurePass123!', '10.30.0.' . $i, null, false, 'en', $epoch);
        }

        $prop = $c->faction->proposeFaction($users[0]['user_id'], 'Order of Dawn', 'DAWN', $epoch);
        self::assertSame('forming', $prop['status']);
        $fid = $prop['faction_id'];

        for ($i = 1; $i < 4; $i++) {
            $j = $c->faction->joinFaction($users[$i]['user_id'], $fid, $epoch + $i);
            self::assertSame('forming', $j['status']);
        }
        // 5th member activates faction!
        $fifth = $c->faction->joinFaction($users[4]['user_id'], $fid, $epoch + 10);
        self::assertSame('active', $fifth['status']);

        // Faction Sparsocken park & reclaim
        $offer = $c->market->createOffer($users[0]['user_id'], $users[0]['settlement_id'], 'grain', 10, 4.0, 'sparsocken', $epoch + 20);
        $parked = $c->market->parkGoldInSparsocken($users[1]['user_id'], $users[1]['settlement_id'], (int) $offer['offer_id']);
        self::assertEquals(40.0, $parked['parked_gold']);
        $reclaimed = $c->market->reclaimSparsockenEscrow($users[1]['user_id'], $users[1]['settlement_id'], (int) $offer['offer_id']);
        self::assertEquals(40.0, $reclaimed['returned_gold']);

        // Founder leaves -> transfers to oldest remaining member (users[1]) + 7d rejoin cooldown
        $left = $c->faction->leaveFaction($users[0]['user_id'], $epoch + 30);
        self::assertSame($users[1]['user_id'], $left['new_founder_user_id']);

        try {
            $c->faction->joinFaction($users[0]['user_id'], $fid, $epoch + 100);
            self::fail('Expected 7-day leave cooldown');
        } catch (DomainException $e) {
            self::assertSame('faction_leave_cooldown', $e->errorCode);
        }

        // New founder offline >= 7 days -> >50% vote replaces founder
        $day9 = $epoch + (9 * 86400);
        $c->faction->voteNewFounder($users[2]['user_id'], $users[3]['user_id'], $day9);
        $c->faction->voteNewFounder($users[3]['user_id'], $users[3]['user_id'], $day9);
        $vote3 = $c->faction->voteNewFounder($users[4]['user_id'], $users[3]['user_id'], $day9);
        self::assertTrue($vote3['elected']);
    }

    public function testNeverExpiringRewardLinkOnDemandTranslationMultiAccountAndDbBlobMedia(): void
    {
        $epoch = 1767225600;
        $c = TestHarness::boot(36, $epoch);

        $enUser = $c->auth->register('english_lord', 'SecurePass123!', '10.40.0.1', 'en@everrond.com', false, 'en', $epoch);
        $deUser = $c->auth->register('german_lord', 'SecurePass123!', '10.40.0.2', 'de@everrond.com', false, 'de', $epoch);

        // 1. Multi-account on same IP requires declaration + email + verification + admin approval
        try {
            $c->auth->register('unapproved_alt', 'SecurePass123!', '10.40.0.1', null, false, 'en', $epoch);
            self::fail('Expected multi_account_requires_email_and_declaration');
        } catch (DomainException $e) {
            self::assertSame('multi_account_requires_email_and_declaration', $e->errorCode);
        }

        $alt = $c->auth->register('family_alt', 'SecurePass123!', '10.40.0.1', 'family@everrond.com', true, 'de', $epoch);
        self::assertTrue($alt['multi_pending_approval']);
        $c->auth->verifyEmail((string) $alt['email_verify_token'], $epoch + 5);
        $c->auth->approveMultiAccount($enUser['user_id'], $alt['user_id'], $epoch + 10);
        $login = $c->auth->login('family_alt', 'SecurePass123!', '10.40.0.1', $epoch + 20);
        self::assertSame($alt['user_id'], $login['user_id']);

        // 2. Never-expiring one-time reward link works even 5 years later, and cannot be claimed twice
        $issued = $c->quests->issueNeverExpiringRewardLink($deUser['user_id'], 'gm_event', 'festival_01', ['gold' => 250], 'Festival Gift', 'Enjoy your reward!', $epoch);
        $fiveYearsLater = $epoch + (5 * 365 * 86400);
        $claimed = $c->quests->claimRewardLink($deUser['user_id'], $issued['token'], $fiveYearsLater);
        self::assertTrue($claimed['claimed']);

        try {
            $c->quests->claimRewardLink($deUser['user_id'], $issued['token'], $fiveYearsLater + 1);
            self::fail('Expected reward_already_claimed');
        } catch (DomainException $e) {
            self::assertSame('reward_already_claimed', $e->errorCode);
        }

        // 3. On-demand read translation (EN -> DE) cached in DB & preserves original text
        $sent = $c->messaging->sendMessage($enUser['user_id'], $deUser['user_id'], 'Peace Treaty', 'Shall we trade iron for bread?', 'en', $epoch);
        $read = $c->messaging->readMessage($deUser['user_id'], $sent['message_id'], 'de', $epoch + 10);
        self::assertTrue($read['is_translated']);
        self::assertSame('en', $read['source_lang']);
        self::assertSame('Shall we trade iron for bread?', $read['original_body']);

        // 4. Image BLOB stored directly in database media_asset table
        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        self::assertIsString($tinyPng);
        $stored = $c->media->storeBlob($enUser['user_id'], 'avatar', $tinyPng, $epoch);
        $fetched = $c->media->fetchBlob($stored['media_id']);
        self::assertSame('image/png', $fetched['mime_type']);
        self::assertSame($tinyPng, $fetched['bytes']);
    }
}

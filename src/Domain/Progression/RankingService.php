<?php

declare(strict_types=1);

namespace Everrond\Domain\Progression;

use Everrond\Config\AppConfig;
use Everrond\Database\Connection;
use Everrond\Domain\Economy\EconomySimulator;
use Everrond\Domain\Economy\ResourceLedger;
use Everrond\Domain\Military\MilitaryService;
use Everrond\Domain\Population\PopulationService;
use Everrond\Domain\Time\WorldClock;

/**
 * Recomputes leaderboard rankings (designed for 6-8h cron or opportunistic triggers;
 * effortlessly fast for 200-400+ active players) and triggers optional 7+ day offline email reminders.
 */
final readonly class RankingService
{
    public function __construct(
        private Connection $db,
        private AppConfig $config,
        private EconomySimulator $economy,
        private MilitaryService $military,
        private PopulationService $population,
        private ResourceLedger $ledger,
    ) {}

    /**
     * Updates ranking snapshots for all active players and refreshes rank titles (Mayor -> Emperor).
     *
     * @return array{ranked_players: int, offline_emails_queued: int}
     */
    public function recomputeRankings(WorldClock $clock, ?int $now = null): array
    {
        $now ??= time();
        $users = $this->db->fetchAll('SELECT usac_id, usac_email, usac_last_active_at, usac_offline_mail_sent_at FROM user_account WHERE usac_is_active = 1');

        $rows = [];
        $scale = $this->ledger->scale();
        $offlineMails = 0;
        $offlineDays = $this->config->getInt('mail', 'offline_reminder_days', 7);
        $mailEnabled = $this->config->getBool('mail', 'enabled', false);

        foreach ($users as $user) {
            $uid = (int) $user['usac_id'];

            // Only simulate recently active players during periodic ranking refresh (dirty-flag style optimization)
            $isRecentlyActive = ($now - (int) $user['usac_last_active_at']) < (14 * 86400);
            $settlements = $this->db->fetchAll('SELECT setl_id, setl_population, setl_gold_pocket, setl_gold_vault FROM settlement WHERE setl_user_id = :uid', [':uid' => $uid]);

            $totalPop = 0.0;
            $econScore = 0;

            foreach ($settlements as $s) {
                $sid = (int) $s['setl_id'];
                if ($isRecentlyActive) {
                    $this->economy->simulateSettlement($sid, $clock, $now);
                    $fresh = $this->db->fetchOne('SELECT setl_population, setl_gold_pocket, setl_gold_vault FROM settlement WHERE setl_id = :sid', [':sid' => $sid]);
                    if ($fresh !== null) {
                        $s = $fresh;
                    }
                }
                $totalPop += ((int) $s['setl_population']) / $scale;
                $econScore += (int) floor((((int) $s['setl_gold_pocket'] + (int) $s['setl_gold_vault']) / $scale) * 0.25);

                $bLvl = $this->db->fetchOne('SELECT COALESCE(SUM(sbdg_level), 0) AS total_lvl FROM settlement_building WHERE sbdg_settlement_id = :sid', [':sid' => $sid]);
                $econScore += ($bLvl !== null ? (int) $bLvl['total_lvl'] : 0) * 35;
            }

            $tilesRow = $this->db->fetchOne('SELECT COUNT(*) AS cnt FROM map_tile WHERE mpti_owner_user_id = :uid', [':uid' => $uid]);
            $tileCount = $tilesRow !== null ? (int) $tilesRow['cnt'] : 1;

            $prof = $this->db->fetchOne('SELECT uspr_prestige FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $uid]);
            $prestige = $prof !== null ? (int) $prof['uspr_prestige'] : 0;

            $milScore = (int) round($this->military->playerMilitaryScore($uid));
            $totalScore = $econScore + $milScore + ($tileCount * 150) + (int) round($totalPop * 1.5) + $prestige;

            $rows[] = [
                'user_id' => $uid,
                'total_score' => $totalScore,
                'economy_score' => $econScore,
                'military_score' => $milScore,
                'territory_count' => $tileCount,
                'population' => (int) round($totalPop),
            ];

            // Optional offline >= 7 days email reminder (only if user opted in with email)
            if (
                $user['usac_email'] !== null
                && $user['usac_offline_mail_sent_at'] === null
                && ($now - (int) $user['usac_last_active_at']) >= ($offlineDays * 86400)
            ) {
                $this->db->execute('UPDATE user_account SET usac_offline_mail_sent_at = :now WHERE usac_id = :uid', [':now' => $now, ':uid' => $uid]);
                if ($mailEnabled) {
                    $from = $this->config->getString('mail', 'from_address', 'noreply@everrond.com');
                    @mail(
                        (string) $user['usac_email'],
                        'Kingdoms of Everrond - Your realm awaits!',
                        'You have been away from Everrond for 7 days. Your kingdom is protected from attacks, and your tick bank is waiting for your return.',
                        'From: ' . $from,
                    );
                }
                $offlineMails++;
            }
        }

        usort($rows, static fn(array $a, array $b): int => $b['total_score'] <=> $a['total_score']);

        $this->db->transaction(function () use ($rows, $now): void {
            $this->db->execute('DELETE FROM ranking_snapshot');
            foreach ($rows as $idx => $entry) {
                $rankPos = $idx + 1;
                $rankKey = $this->population->resolveRankKey($entry['total_score']);

                $this->db->execute(
                    'INSERT INTO ranking_snapshot (
                        rksn_user_id, rksn_rank_position, rksn_total_score, rksn_economy_score,
                        rksn_military_score, rksn_territory_count, rksn_population, rksn_computed_at
                     ) VALUES (:uid, :pos, :tot, :econ, :mil, :terr, :pop, :ts)',
                    [
                        ':uid' => $entry['user_id'],
                        ':pos' => $rankPos,
                        ':tot' => $entry['total_score'],
                        ':econ' => $entry['economy_score'],
                        ':mil' => $entry['military_score'],
                        ':terr' => $entry['territory_count'],
                        ':pop' => $entry['population'],
                        ':ts' => $now,
                    ],
                );

                $this->db->execute(
                    'UPDATE user_profile SET uspr_score = :score, uspr_rank_key = :rkey, uspr_updated_at = :now WHERE uspr_user_id = :uid',
                    [':score' => $entry['total_score'], ':rkey' => $rankKey, ':now' => $now, ':uid' => $entry['user_id']],
                );
            }

            $this->db->execute('UPDATE world_state SET wrst_last_ranking_at = :now WHERE wrst_id = 1', [':now' => $now]);
        });

        return [
            'ranked_players' => count($rows),
            'offline_emails_queued' => $offlineMails,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getLeaderboard(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        return $this->db->fetchAll(
            'SELECT r.*, u.usac_username, p.uspr_rank_key, p.uspr_avatar_media_id
             FROM ranking_snapshot r
             INNER JOIN user_account u ON u.usac_id = r.rksn_user_id
             INNER JOIN user_profile p ON p.uspr_user_id = r.rksn_user_id
             ORDER BY r.rksn_rank_position ASC
             LIMIT ' . $limit,
        );
    }
}

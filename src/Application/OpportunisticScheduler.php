<?php

declare(strict_types=1);

namespace Everrond\Application;

use Everrond\Config\AppConfig;
use Everrond\Database\Connection;
use Everrond\Domain\Map\TerritoryService;
use Everrond\Domain\Military\MilitaryService;
use Everrond\Domain\Progression\RankingService;
use Everrond\Domain\Progression\ResearchService;
use Everrond\Domain\Time\WorldClock;

/**
 * Pure PHP opportunistic scheduler for shared hosting environments.
 * Can be invoked both by dedicated CLI cronjobs (bin/cron_world.php) AND automatically
 * when players hit API endpoints if the configured interval has elapsed.
 */
final readonly class OpportunisticScheduler
{
    public function __construct(
        private Connection $db,
        private AppConfig $config,
        private MilitaryService $military,
        private ResearchService $research,
        private RankingService $ranking,
        private TerritoryService $territory,
    ) {}

    /**
     * Runs due combat marches, due research completions, due ruler tasks, and periodic ranking refresh when due.
     *
     * @return array{attacks_resolved: int, research_completed: int, ruler_tasks_completed: int, rankings_updated: bool}
     */
    public function runIfDue(WorldClock $clock, ?int $now = null, bool $force = false): array
    {
        $now ??= time();
        if (!$force && !$this->config->getBool('app', 'opportunistic_cron_enabled', true)) {
            return ['attacks_resolved' => 0, 'research_completed' => 0, 'ruler_tasks_completed' => 0, 'rankings_updated' => false];
        }

        $world = $this->db->fetchOne('SELECT wrst_last_cron_at, wrst_last_ranking_at FROM world_state WHERE wrst_id = 1');
        if ($world === null) {
            return ['attacks_resolved' => 0, 'research_completed' => 0, 'ruler_tasks_completed' => 0, 'rankings_updated' => false];
        }

        $cronInterval = $this->config->getInt('app', 'opportunistic_cron_interval_seconds', 60);
        $rankingInterval = $this->config->getInt('app', 'ranking_interval_seconds', 21600);

        $attacksResolved = 0;
        $researchCompleted = 0;
        $rulerTasksCompleted = 0;
        $rankingsUpdated = false;

        if ($force || ($now - (int) $world['wrst_last_cron_at']) >= $cronInterval) {
            $this->db->execute('UPDATE world_state SET wrst_last_cron_at = :now WHERE wrst_id = 1', [':now' => $now]);
            $attacksResolved = count($this->military->resolveDueAttacks($clock, $now));
            $researchCompleted = $this->research->completeDueResearch($now);
            $rulerTasksCompleted = $this->territory->completeDueRulerTasks($now);
        }

        if ($force || ($now - (int) $world['wrst_last_ranking_at']) >= $rankingInterval) {
            $this->ranking->recomputeRankings($clock, $now);
            $rankingsUpdated = true;
        }

        return [
            'attacks_resolved' => $attacksResolved,
            'research_completed' => $researchCompleted,
            'ruler_tasks_completed' => $rulerTasksCompleted,
            'rankings_updated' => $rankingsUpdated,
        ];
    }
}

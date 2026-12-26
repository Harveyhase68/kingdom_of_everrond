<?php

declare(strict_types=1);

namespace Everrond\Application;

use Everrond\Config\AppConfig;
use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\Auth\AuthService;
use Everrond\Domain\Building\BuildingQueueService;
use Everrond\Domain\Economy\EconomySimulator;
use Everrond\Domain\Economy\ResourceLedger;
use Everrond\Domain\Economy\VaultService;
use Everrond\Domain\Economy\WaterSystem;
use Everrond\Domain\Economy\WorkforceService;
use Everrond\Domain\Faction\FactionService;
use Everrond\Domain\Map\TerritoryService;
use Everrond\Domain\Map\WorldMapGenerator;
use Everrond\Domain\Media\MediaAssetService;
use Everrond\Domain\Military\MilitaryService;
use Everrond\Domain\Population\PopulationService;
use Everrond\Domain\Progression\QuestEventService;
use Everrond\Domain\Progression\RankingService;
use Everrond\Domain\Progression\ResearchService;
use Everrond\Domain\Social\HttpTranslator;
use Everrond\Domain\Social\MessagingService;
use Everrond\Domain\Social\TranslatorInterface;
use Everrond\Domain\Time\TickBankService;
use Everrond\Domain\Time\WorldClock;
use Everrond\Domain\Trade\MarketService;
use Everrond\Domain\Trade\OfflineTraderService;

/**
 * Lightweight zero-dependency service container wiring all domain services cleanly.
 */
final readonly class Container
{
    public ResourceLedger $ledger;
    public WaterSystem $waterSystem;
    public WorkforceService $workforce;
    public PopulationService $population;
    public WorldMapGenerator $mapGenerator;
    public TerritoryService $territory;
    public TickBankService $tickBank;
    public BuildingQueueService $buildingQueue;
    public EconomySimulator $economy;
    public VaultService $vault;
    public MilitaryService $military;
    public MarketService $market;
    public OfflineTraderService $offlineTrader;
    public FactionService $faction;
    public ResearchService $research;
    public QuestEventService $quests;
    public RankingService $ranking;
    public TranslatorInterface $translator;
    public MessagingService $messaging;
    public AuthService $auth;
    public MediaAssetService $media;
    public OpportunisticScheduler $scheduler;

    public function __construct(
        public AppConfig $config,
        public GameRules $rules,
        public Connection $db,
        ?TranslatorInterface $translator = null,
    ) {
        $this->ledger = new ResourceLedger($db, $rules);
        $this->waterSystem = new WaterSystem($rules);
        $this->workforce = new WorkforceService($rules);
        $this->population = new PopulationService($rules);
        $this->mapGenerator = new WorldMapGenerator($db, $rules);
        $this->territory = new TerritoryService($db, $rules);
        $this->tickBank = new TickBankService($db, $rules);
        $this->buildingQueue = new BuildingQueueService($db, $rules, $this->ledger, $this->tickBank);
        $this->economy = new EconomySimulator(
            $db,
            $rules,
            $this->ledger,
            $this->waterSystem,
            $this->workforce,
            $this->population,
            $this->territory,
            $this->buildingQueue,
            $this->tickBank,
        );
        $this->vault = new VaultService($db, $rules, $this->ledger);
        $this->military = new MilitaryService($db, $rules, $this->ledger, $this->territory, $this->economy);
        $this->market = new MarketService($db, $rules, $this->ledger);
        $this->offlineTrader = new OfflineTraderService($db, $rules, $this->ledger, $this->economy);
        $this->faction = new FactionService($db, $rules);
        $this->research = new ResearchService($db, $rules, $this->ledger);
        $this->quests = new QuestEventService($db, $this->ledger);
        $this->ranking = new RankingService($db, $config, $this->economy, $this->military, $this->population, $this->ledger);
        $this->translator = $translator ?? new HttpTranslator($config);
        $this->messaging = new MessagingService($db, $config, $this->translator);
        $this->auth = new AuthService($db, $config, $rules, $this->mapGenerator, $this->ledger, $this->tickBank);
        $this->media = new MediaAssetService($db, $config);
        $this->scheduler = new OpportunisticScheduler($db, $config, $this->military, $this->research, $this->ranking, $this->territory);
    }

    public function worldClock(): WorldClock
    {
        $world = $this->db->fetchOne('SELECT wrst_epoch_at, wrst_seed FROM world_state WHERE wrst_id = 1');
        $epoch = $world !== null ? (int) $world['wrst_epoch_at'] : time();
        $seed = $world !== null ? (int) $world['wrst_seed'] : 20261226;
        return new WorldClock($this->rules, $epoch, $seed);
    }
}

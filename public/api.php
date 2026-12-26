<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Autoloader.php';

use Everrond\Application\Container;
use Everrond\Autoloader;
use Everrond\Config\AppConfig;
use Everrond\Config\GameRules;
use Everrond\Controller\AuthController;
use Everrond\Controller\MapController;
use Everrond\Controller\MilitaryController;
use Everrond\Controller\SettlementController;
use Everrond\Controller\SocialController;
use Everrond\Controller\TradeController;
use Everrond\Database\Connection;
use Everrond\Http\Request;
use Everrond\Http\Response;
use Everrond\Http\Router;

Autoloader::register();

$config = AppConfig::fromFile();
$rules = GameRules::load();
$db = Connection::fromConfig($config);
$container = new Container($config, $rules, $db);

// Opportunistic shared-hosting background job execution (arrived attacks, due research, 6h rankings)
$container->scheduler->runIfDue($container->worldClock());

$router = new Router();

$auth = new AuthController($container);
$settlement = new SettlementController($container);
$map = new MapController($container);
$military = new MilitaryController($container);
$trade = new TradeController($container);
$social = new SocialController($container);

// Public / Health / Meta
$router->add('GET', '/health', static fn(Request $req): Response => Response::json(['ok' => true, 'service' => 'Kingdoms of Everrond API', 'time' => time()]));
$router->add('GET', '/rules', [$social, 'getRules']);
$router->add('GET', '/locales/{lang}', [$social, 'getLocale']);
$router->add('GET', '/world/state', [$map, 'worldState']);

// Auth & Multi-Account
$router->add('POST', '/auth/register', [$auth, 'register']);
$router->add('POST', '/auth/login', [$auth, 'login']);
$router->add('POST', '/auth/verify-email', [$auth, 'verifyEmail']);
$router->add('GET', '/auth/me', [$auth, 'me']);
$router->add('POST', '/admin/approve-multi', [$auth, 'approveMultiAccount']);

// Settlements, Buildings (10-slot queue, unlimited levels), Wages, Recipes, Vault, Ticks
$router->add('GET', '/settlements/{id}', [$settlement, 'getSettlement']);
$router->add('POST', '/settlements/{id}/buildings/upgrade', [$settlement, 'enqueueUpgrade']);
$router->add('DELETE', '/settlements/{id}/buildings/queue/{qid}', [$settlement, 'cancelQueueItem']);
$router->add('POST', '/settlements/{id}/buildings/wage', [$settlement, 'setWage']);
$router->add('POST', '/settlements/{id}/buildings/recipe', [$settlement, 'setRecipe']);
$router->add('POST', '/settlements/{id}/tax', [$settlement, 'setTaxRate']);
$router->add('POST', '/settlements/{id}/vault/deposit', [$settlement, 'vaultDeposit']);
$router->add('POST', '/settlements/{id}/vault/withdraw', [$settlement, 'vaultWithdraw']);
$router->add('POST', '/settlements/{id}/ticks/spend', [$settlement, 'spendTicks']);

// Hex Map & Dynamic Expansion
$router->add('GET', '/map/viewport', [$map, 'viewport']);
$router->add('POST', '/map/claim', [$map, 'claimTile']);
$router->add('POST', '/admin/map/expand', [$map, 'adminExpand']);
$router->add('POST', '/admin/map/shrink', [$map, 'adminShrink']);

// Military & Defenses
$router->add('POST', '/military/train', [$military, 'train']);
$router->add('POST', '/military/defense', [$military, 'buildDefense']);
$router->add('POST', '/military/attack', [$military, 'attack']);
$router->add('POST', '/military/marches/{id}/cancel', [$military, 'cancelMarch']);
$router->add('GET', '/military/reports', [$military, 'reports']);

// Market, Sparsocken, Anti-Push Gifting, Offline Traders
$router->add('GET', '/market/offers', [$trade, 'listOffers']);
$router->add('GET', '/market/bounds', [$trade, 'priceBounds']);
$router->add('POST', '/market/offers', [$trade, 'createOffer']);
$router->add('POST', '/market/accept', [$trade, 'acceptOffer']);
$router->add('POST', '/market/sparsocken/park', [$trade, 'parkSparsocken']);
$router->add('POST', '/market/sparsocken/reclaim', [$trade, 'reclaimSparsocken']);
$router->add('POST', '/market/gift', [$trade, 'gift']);
$router->add('POST', '/traders/offline', [$trade, 'sendOfflineTrader']);

// Factions, Research, Megaprojects, Quests, Rewards, Rankings, Messages, DB Media
$router->add('GET', '/factions', [$social, 'listFactions']);
$router->add('POST', '/factions', [$social, 'proposeFaction']);
$router->add('POST', '/factions/{id}/join', [$social, 'joinFaction']);
$router->add('POST', '/factions/leave', [$social, 'leaveFaction']);
$router->add('POST', '/factions/vote-founder', [$social, 'voteFounder']);
$router->add('POST', '/factions/vote-dissolve', [$social, 'voteDissolve']);

$router->add('POST', '/research/start', [$social, 'startResearch']);
$router->add('POST', '/megaprojects/contribute', [$social, 'contributeMegaproject']);

$router->add('GET', '/quests', [$social, 'listQuests']);
$router->add('POST', '/ruler/activity', [$social, 'startRulerActivity']);
$router->add('POST', '/ruler/activity/{id}/cancel', [$social, 'cancelRulerActivity']);
$router->add('POST', '/quests/{id}/advance', [$social, 'advanceQuest']);
$router->add('POST', '/rewards/claim', [$social, 'claimReward']);
$router->add('GET', '/rewards/claim/{token}', [$social, 'claimReward']);

$router->add('GET', '/rankings', [$social, 'rankings']);

$router->add('GET', '/messages', [$social, 'listMessages']);
$router->add('GET', '/messages/{id}', [$social, 'readMessage']);
$router->add('POST', '/messages', [$social, 'sendMessage']);

$router->add('POST', '/media/upload', [$social, 'uploadMedia']);
$router->add('GET', '/media/{id}', [$social, 'serveMedia']);

$request = Request::fromGlobals();
$response = $router->dispatch($request, $config->getBool('app', 'debug', false));
$response->send();

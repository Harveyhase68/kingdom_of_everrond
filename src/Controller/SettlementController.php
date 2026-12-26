<?php

declare(strict_types=1);

namespace Everrond\Controller;

use Everrond\Application\Container;
use Everrond\Domain\DomainException;
use Everrond\Http\Request;
use Everrond\Http\Response;

/**
 * REST endpoints for settlements, lazy simulation snapshots, 10-slot building queue,
 * wage sliders, production recipes, taxes, Castle Vault, and Tick-Bank spending.
 */
final readonly class SettlementController
{
    public function __construct(private Container $c) {}

    public function getSettlement(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $uid = (int) $user['usac_id'];
        $sid = $req->paramInt('id');
        $this->assertOwnership($uid, $sid);

        $clock = $this->c->worldClock();
        $snapshot = $this->c->economy->simulateSettlement($sid, $clock);

        return Response::json(['ok' => true, 'data' => $snapshot]);
    }

    public function enqueueUpgrade(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $uid = (int) $user['usac_id'];
        $sid = $req->paramInt('id');
        $clock = $this->c->worldClock();

        $this->c->economy->simulateSettlement($sid, $clock);
        $queued = $this->c->buildingQueue->enqueueUpgrade($uid, $sid, $req->bodyString('building_key'), $clock);

        return Response::json(['ok' => true, 'data' => $queued], 201);
    }

    public function cancelQueueItem(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $refund = $this->c->buildingQueue->cancelQueuedItem((int) $user['usac_id'], $req->paramInt('id'), $req->paramInt('qid'));
        return Response::json(['ok' => true, 'data' => ['refund' => $refund]]);
    }

    public function setWage(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $sid = $req->paramInt('id');
        $clock = $this->c->worldClock();
        $this->c->economy->simulateSettlement($sid, $clock);

        $this->c->buildingQueue->setBuildingWage(
            (int) $user['usac_id'],
            $sid,
            $req->bodyString('building_key'),
            $req->bodyInt('wage_percent', 100),
        );

        return Response::json(['ok' => true]);
    }

    public function setRecipe(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $sid = $req->paramInt('id');
        $clock = $this->c->worldClock();
        $this->c->economy->simulateSettlement($sid, $clock);

        $this->c->buildingQueue->setBuildingRecipe(
            (int) $user['usac_id'],
            $sid,
            $req->bodyString('building_key'),
            $req->bodyString('recipe_key'),
        );

        return Response::json(['ok' => true]);
    }

    public function setTaxRate(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $uid = (int) $user['usac_id'];
        $sid = $req->paramInt('id');
        $this->assertOwnership($uid, $sid);

        $rate = $req->bodyInt('tax_rate', 10);
        if ($rate < 0 || $rate > 40) {
            throw new DomainException('Tax rate must be between 0% and 40%.', 'invalid_tax_rate', 400);
        }

        $this->c->economy->simulateSettlement($sid, $this->c->worldClock());
        $this->c->db->execute('UPDATE settlement SET setl_tax_rate = :rate WHERE setl_id = :sid', [':rate' => $rate, ':sid' => $sid]);

        return Response::json(['ok' => true, 'data' => ['tax_rate' => $rate]]);
    }

    public function vaultDeposit(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $sid = $req->paramInt('id');
        $this->c->economy->simulateSettlement($sid, $this->c->worldClock());

        $amount = is_numeric($req->body['amount'] ?? null) ? (float) $req->body['amount'] : 0.0;
        $locationTileId = $req->bodyInt('location_tile_id') ?: null;
        $res = $this->c->vault->depositFromPocket((int) $user['usac_id'], $sid, $amount, $locationTileId);

        return Response::json(['ok' => true, 'data' => $res]);
    }

    public function vaultWithdraw(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $sid = $req->paramInt('id');
        $amount = is_numeric($req->body['amount'] ?? null) ? (float) $req->body['amount'] : 0.0;
        $locationTileId = $req->bodyInt('location_tile_id') ?: null;
        $res = $this->c->vault->withdrawToPocket((int) $user['usac_id'], $sid, $amount, $locationTileId);

        return Response::json(['ok' => true, 'data' => $res]);
    }

    public function spendTicks(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $uid = (int) $user['usac_id'];
        $sid = $req->paramInt('id');
        $minutes = $req->bodyInt('minutes');
        $target = $req->bodyString('target', 'production'); // 'production' or 'construction'

        if ($target === 'construction') {
            $res = $this->c->buildingQueue->accelerateQueueWithTicks($uid, $sid, $minutes);
            return Response::json(['ok' => true, 'data' => $res]);
        }

        $res = $this->c->economy->applyProductionTickBurst($uid, $sid, $minutes, $this->c->worldClock());
        return Response::json(['ok' => true, 'data' => $res]);
    }

    private function assertOwnership(int $userId, int $settlementId): void
    {
        $row = $this->c->db->fetchOne(
            'SELECT setl_id FROM settlement WHERE setl_id = :sid AND setl_user_id = :uid',
            [':sid' => $settlementId, ':uid' => $userId],
        );
        if ($row === null) {
            throw new DomainException('Settlement not found.', 'settlement_not_found', 404);
        }
    }
}

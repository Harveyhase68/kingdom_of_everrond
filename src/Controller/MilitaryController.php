<?php

declare(strict_types=1);

namespace Everrond\Controller;

use Everrond\Application\Container;
use Everrond\Http\Request;
use Everrond\Http\Response;

/**
 * REST endpoints for barracks recruitment, city/outpost fortifications, attack marches, and battle reports.
 */
final readonly class MilitaryController
{
    public function __construct(private Container $c) {}

    public function train(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $sid = $req->bodyInt('settlement_id');
        $this->c->economy->simulateSettlement($sid, $this->c->worldClock());

        $res = $this->c->military->trainTroops(
            (int) $user['usac_id'],
            $sid,
            $req->bodyString('unit_key'),
            $req->bodyInt('count', 1),
        );

        return Response::json(['ok' => true, 'data' => $res], 201);
    }

    public function buildDefense(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $sid = $req->bodyInt('settlement_id');
        $this->c->economy->simulateSettlement($sid, $this->c->worldClock());

        $res = $this->c->military->buildDefense(
            (int) $user['usac_id'],
            $sid,
            $req->bodyInt('tile_id'),
            $req->bodyString('defense_key'),
        );

        return Response::json(['ok' => true, 'data' => $res], 201);
    }

    public function attack(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $sid = $req->bodyInt('settlement_id');
        $clock = $this->c->worldClock();
        $this->c->economy->simulateSettlement($sid, $clock);

        $rawUnits = is_array($req->body['units'] ?? null) ? $req->body['units'] : [];
        $units = [];
        foreach ($rawUnits as $k => $v) {
            if (is_string($k) && is_numeric($v)) {
                $units[$k] = (int) $v;
            }
        }

        $res = $this->c->military->dispatchAttack(
            (int) $user['usac_id'],
            $sid,
            $req->bodyInt('target_tile_id'),
            $units,
            $clock,
        );

        return Response::json(['ok' => true, 'data' => $res], 201);
    }

    public function cancelMarch(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $res = $this->c->military->cancelAttackMarch((int) $user['usac_id'], $req->paramInt('id'));
        return Response::json(['ok' => true, 'data' => $res]);
    }

    public function reports(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $uid = (int) $user['usac_id'];

        $reports = $this->c->db->fetchAll(
            'SELECT * FROM battle_report WHERE btlr_attacker_user_id = :u1 OR btlr_defender_user_id = :u2 ORDER BY btlr_occurred_at DESC LIMIT 30',
            [':u1' => $uid, ':u2' => $uid],
        );

        return Response::json(['ok' => true, 'data' => ['reports' => $reports]]);
    }
}

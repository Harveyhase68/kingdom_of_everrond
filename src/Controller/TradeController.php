<?php

declare(strict_types=1);

namespace Everrond\Controller;

use Everrond\Application\Container;
use Everrond\Http\Request;
use Everrond\Http\Response;

/**
 * REST endpoints for the bounded market (30-day avg ±30%), Faction Sparsocken savings escrow,
 * anti-push gifting, and peaceful daily offline traders (>= 7 days inactive players).
 */
final readonly class TradeController
{
    public function __construct(private Container $c) {}

    public function listOffers(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $uid = (int) $user['usac_id'];

        $fm = $this->c->db->fetchOne(
            "SELECT fcmb_faction_id FROM faction_member WHERE fcmb_user_id = :uid AND fcmb_status = 'active' LIMIT 1",
            [':uid' => $uid],
        );
        $factionId = $fm !== null ? (int) $fm['fcmb_faction_id'] : -1;

        $offers = $this->c->db->fetchAll(
            "SELECT o.*, u.usac_username AS seller_username
             FROM market_offer o
             INNER JOIN user_account u ON u.usac_id = o.mkof_seller_user_id
             WHERE (o.mkof_offer_type = 'trade' AND o.mkof_status = 'open')
                OR (o.mkof_offer_type = 'sparsocken' AND o.mkof_faction_id = :fid AND o.mkof_status IN ('open', 'escrowed'))
             ORDER BY o.mkof_created_at DESC LIMIT 100",
            [':fid' => $factionId],
        );

        return Response::json(['ok' => true, 'data' => ['offers' => $offers]]);
    }

    public function priceBounds(Request $req): Response
    {
        $this->c->auth->authenticateToken($req->bearerToken());
        $resKey = $req->query['resource'] ?? 'grain';
        return Response::json(['ok' => true, 'data' => $this->c->market->priceBounds($resKey)]);
    }

    public function createOffer(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $sid = $req->bodyInt('settlement_id');
        $this->c->economy->simulateSettlement($sid, $this->c->worldClock());

        $qty = is_numeric($req->body['quantity'] ?? null) ? (float) $req->body['quantity'] : 0.0;
        $price = is_numeric($req->body['unit_price_gold'] ?? null) ? (float) $req->body['unit_price_gold'] : 0.0;

        $offer = $this->c->market->createOffer(
            (int) $user['usac_id'],
            $sid,
            $req->bodyString('resource_key'),
            $qty,
            $price,
            $req->bodyString('offer_type', 'trade'),
        );

        return Response::json(['ok' => true, 'data' => $offer], 201);
    }

    public function acceptOffer(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $sid = $req->bodyInt('settlement_id');
        $this->c->economy->simulateSettlement($sid, $this->c->worldClock());

        $res = $this->c->market->acceptOffer((int) $user['usac_id'], $sid, $req->bodyInt('offer_id'));
        return Response::json(['ok' => true, 'data' => $res]);
    }

    public function parkSparsocken(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $sid = $req->bodyInt('settlement_id');
        $res = $this->c->market->parkGoldInSparsocken((int) $user['usac_id'], $sid, $req->bodyInt('offer_id'));
        return Response::json(['ok' => true, 'data' => $res]);
    }

    public function reclaimSparsocken(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $sid = $req->bodyInt('settlement_id');
        $res = $this->c->market->reclaimSparsockenEscrow((int) $user['usac_id'], $sid, $req->bodyInt('offer_id'));
        return Response::json(['ok' => true, 'data' => $res]);
    }

    public function gift(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $sid = $req->bodyInt('settlement_id');
        $qty = is_numeric($req->body['quantity'] ?? null) ? (float) $req->body['quantity'] : 0.0;
        $this->c->market->giftResourcesToWeakerPlayer(
            (int) $user['usac_id'],
            $sid,
            $req->bodyInt('recipient_user_id'),
            $req->bodyString('resource_key'),
            $qty,
        );
        return Response::json(['ok' => true]);
    }

    public function sendOfflineTrader(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $res = $this->c->offlineTrader->sendTraderToOfflinePlayer(
            (int) $user['usac_id'],
            $req->bodyInt('settlement_id'),
            $req->bodyInt('target_user_id'),
            $this->c->worldClock(),
        );
        return Response::json(['ok' => true, 'data' => $res]);
    }
}

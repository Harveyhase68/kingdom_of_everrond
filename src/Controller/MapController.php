<?php

declare(strict_types=1);

namespace Everrond\Controller;

use Everrond\Application\Container;
use Everrond\Domain\DomainException;
use Everrond\Http\Request;
use Everrond\Http\Response;

/**
 * REST endpoints for hex map viewport streaming, adjacent outpost expansion, and dynamic map resize.
 */
final readonly class MapController
{
    public function __construct(private Container $c) {}

    public function worldState(Request $req): Response
    {
        $world = $this->c->mapGenerator->requireWorldState();
        $clock = $this->c->worldClock();
        $now = time();

        return Response::json([
            'ok' => true,
            'data' => [
                'name' => (string) $world['wrst_name'],
                'bounds' => [
                    'min_q' => (int) $world['wrst_min_q'],
                    'max_q' => (int) $world['wrst_max_q'],
                    'min_r' => (int) $world['wrst_min_r'],
                    'max_r' => (int) $world['wrst_max_r'],
                ],
                'clock' => $clock->modifiersAt($now),
                'world_age_days' => $clock->worldAgeDays($now),
                'server_time' => $now,
            ],
        ]);
    }

    public function viewport(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $minQ = $req->queryInt('min_q', 85);
        $maxQ = $req->queryInt('max_q', 115);
        $minR = $req->queryInt('min_r', 85);
        $maxR = $req->queryInt('max_r', 115);

        $tiles = $this->c->territory->getViewport((int) $user['usac_id'], $minQ, $maxQ, $minR, $maxR);
        return Response::json(['ok' => true, 'data' => ['tiles' => $tiles]]);
    }

    public function claimTile(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $task = $this->c->territory->startOutpostExpansion(
            (int) $user['usac_id'],
            $req->bodyInt('tile_id'),
            $req->bodyString('role', 'outpost'),
        );
        return Response::json(['ok' => true, 'data' => $task], 201);
    }

    public function adminExpand(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        if (!in_array((string) $user['usac_role'], ['admin', 'gm'], true)) {
            throw new DomainException('Administrator or GM role required.', 'forbidden', 403);
        }
        $cols = $req->bodyInt('columns_per_side') ?: null;
        return Response::json(['ok' => true, 'data' => $this->c->mapGenerator->expandEastWest($cols)]);
    }

    public function adminShrink(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        if (!in_array((string) $user['usac_role'], ['admin', 'gm'], true)) {
            throw new DomainException('Administrator or GM role required.', 'forbidden', 403);
        }
        return Response::json(['ok' => true, 'data' => $this->c->mapGenerator->shrinkUnclaimedEdges()]);
    }
}

<?php

declare(strict_types=1);

namespace Everrond\Controller;

use Everrond\Application\Container;
use Everrond\Domain\DomainException;
use Everrond\Http\Request;
use Everrond\Http\Response;

/**
 * REST endpoints for authentication, registration, email verification, and admin multi-account approval.
 */
final readonly class AuthController
{
    public function __construct(private Container $c) {}

    public function register(Request $req): Response
    {
        $result = $this->c->auth->register(
            username: $req->bodyString('username'),
            password: $req->bodyString('password'),
            clientIp: $req->clientIp,
            email: $req->bodyString('email') ?: null,
            declareMultiAccount: $req->bodyBool('declare_multi_account', false),
            locale: $req->bodyString('locale', 'en'),
        );

        return Response::json(['ok' => true, 'data' => $result], 201);
    }

    public function login(Request $req): Response
    {
        $result = $this->c->auth->login(
            username: $req->bodyString('username'),
            password: $req->bodyString('password'),
            clientIp: $req->clientIp,
        );

        return Response::json(['ok' => true, 'data' => $result]);
    }

    public function verifyEmail(Request $req): Response
    {
        $token = $req->bodyString('token') ?: ($req->query['token'] ?? '');
        $uid = $this->c->auth->verifyEmail($token);
        return Response::json(['ok' => true, 'data' => ['user_id' => $uid, 'verified' => true]]);
    }

    public function me(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $uid = (int) $user['usac_id'];
        $now = time();

        $this->c->tickBank->accrueContinuousTicks($uid, $now);
        $this->c->territory->completeDueRulerTasks($now);

        $profile = $this->c->db->fetchOne('SELECT * FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $uid]);
        $settlements = $this->c->db->fetchAll(
            'SELECT s.setl_id, s.setl_name, s.setl_is_capital, s.setl_tile_id, t.mpti_q, t.mpti_r
             FROM settlement s
             INNER JOIN map_tile t ON t.mpti_id = s.setl_tile_id
             WHERE s.setl_user_id = :uid
             ORDER BY s.setl_is_capital DESC, s.setl_id ASC',
            [':uid' => $uid],
        );

        $rulerTasks = $this->c->territory->listActiveRulerTasks($uid, $now);
        $rulerPosition = $this->c->territory->getRulerPosition($uid, $now);
        $activeMarches = $this->c->military->listActiveMarches($uid);
        $expansionInfo = $this->c->territory->expansionDurations($uid);

        return Response::json([
            'ok' => true,
            'data' => [
                'user_id' => $uid,
                'username' => (string) $user['usac_username'],
                'role' => (string) $user['usac_role'],
                'email' => $user['usac_email'],
                'server_time' => $now,
                'profile' => $profile,
                'settlements' => $settlements,
                'ruler_tasks' => $rulerTasks,
                'ruler_position' => $rulerPosition,
                'active_marches' => $activeMarches,
                'next_expansion_durations' => $expansionInfo,
            ],
        ]);
    }

    public function approveMultiAccount(Request $req): Response
    {
        $admin = $this->c->auth->authenticateToken($req->bearerToken());
        if (!in_array((string) $admin['usac_role'], ['admin', 'gm'], true)) {
            throw new DomainException('Administrator or GM role required.', 'forbidden', 403);
        }

        $targetUserId = $req->bodyInt('user_id');
        $this->c->auth->approveMultiAccount((int) $admin['usac_id'], $targetUserId);
        return Response::json(['ok' => true, 'data' => ['approved_user_id' => $targetUserId]]);
    }
}

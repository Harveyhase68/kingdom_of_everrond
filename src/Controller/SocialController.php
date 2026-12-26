<?php

declare(strict_types=1);

namespace Everrond\Controller;

use Everrond\Application\Container;
use Everrond\Domain\DomainException;
use Everrond\Http\Request;
use Everrond\Http\Response;

/**
 * REST endpoints for Factions, Research, Megaprojects, Quests/Rewards, Rankings,
 * Messages (with on-demand translation), DB-BLOB Media, and Dynamic JSON Locales.
 */
final readonly class SocialController
{
    public function __construct(private Container $c) {}

    // --- Factions ---
    public function listFactions(Request $req): Response
    {
        $this->c->auth->authenticateToken($req->bearerToken());
        $rows = $this->c->db->fetchAll(
            "SELECT f.*, (SELECT COUNT(*) FROM faction_member m WHERE m.fcmb_faction_id = f.fact_id AND m.fcmb_status = 'active') AS member_count
             FROM faction f WHERE f.fact_status <> 'dissolved' ORDER BY f.fact_id DESC LIMIT 100",
        );
        return Response::json(['ok' => true, 'data' => ['factions' => $rows]]);
    }

    public function proposeFaction(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $res = $this->c->faction->proposeFaction((int) $user['usac_id'], $req->bodyString('name'), $req->bodyString('tag'));
        return Response::json(['ok' => true, 'data' => $res], 201);
    }

    public function joinFaction(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $res = $this->c->faction->joinFaction((int) $user['usac_id'], $req->paramInt('id'));
        return Response::json(['ok' => true, 'data' => $res]);
    }

    public function leaveFaction(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        return Response::json(['ok' => true, 'data' => $this->c->faction->leaveFaction((int) $user['usac_id'])]);
    }

    public function voteFounder(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        return Response::json(['ok' => true, 'data' => $this->c->faction->voteNewFounder((int) $user['usac_id'], $req->bodyInt('candidate_user_id'))]);
    }

    public function voteDissolve(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        return Response::json(['ok' => true, 'data' => $this->c->faction->voteDissolve((int) $user['usac_id'])]);
    }

    // --- Research & Megaprojects ---
    public function startResearch(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $res = $this->c->research->startResearch((int) $user['usac_id'], $req->bodyInt('settlement_id'), $req->bodyString('tech_key'));
        return Response::json(['ok' => true, 'data' => $res], 201);
    }

    public function contributeMegaproject(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $rawContrib = is_array($req->body['contribution'] ?? null) ? $req->body['contribution'] : [];
        $contrib = [];
        foreach ($rawContrib as $k => $v) {
            if (is_string($k) && is_numeric($v)) {
                $contrib[$k] = (float) $v;
            }
        }
        $res = $this->c->research->contributeToMegaproject(
            (int) $user['usac_id'],
            $req->bodyInt('settlement_id'),
            $req->bodyString('project_key'),
            $contrib,
        );
        return Response::json(['ok' => true, 'data' => $res]);
    }

    // --- Quests, Ruler Activities, Never-Expiring Reward Links ---
    public function listQuests(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $uid = (int) $user['usac_id'];
        $defs = $this->c->db->fetchAll('SELECT * FROM quest_definition WHERE qdef_is_active = 1');
        $prog = $this->c->db->fetchAll('SELECT * FROM quest_progress WHERE qprg_user_id = :uid', [':uid' => $uid]);
        return Response::json(['ok' => true, 'data' => ['quests' => $defs, 'progress' => $prog]]);
    }

    public function startRulerActivity(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $res = $this->c->quests->startRulerActivity((int) $user['usac_id'], $req->bodyString('activity'));
        return Response::json(['ok' => true, 'data' => $res]);
    }

    public function cancelRulerActivity(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $this->c->territory->cancelRulerTask((int) $user['usac_id'], $req->paramInt('id'));
        return Response::json(['ok' => true, 'data' => ['cancelled' => true]]);
    }

    public function advanceQuest(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $res = $this->c->quests->advanceQuest((int) $user['usac_id'], $req->paramInt('id'));
        return Response::json(['ok' => true, 'data' => $res]);
    }

    public function claimReward(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $token = $req->bodyString('token') ?: ($req->params['token'] ?? '');
        $res = $this->c->quests->claimRewardLink((int) $user['usac_id'], $token);
        return Response::json(['ok' => true, 'data' => $res]);
    }

    // --- Rankings ---
    public function rankings(Request $req): Response
    {
        $this->c->auth->authenticateToken($req->bearerToken());
        $limit = $req->queryInt('limit', 50);
        return Response::json(['ok' => true, 'data' => ['rankings' => $this->c->ranking->getLeaderboard($limit)]]);
    }

    // --- Messages & On-Demand Read Translation ---
    public function listMessages(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        return Response::json(['ok' => true, 'data' => ['messages' => $this->c->messaging->listInbox((int) $user['usac_id'])]]);
    }

    public function readMessage(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $targetLang = $req->query['lang'] ?? null;
        return Response::json(['ok' => true, 'data' => $this->c->messaging->readMessage((int) $user['usac_id'], $req->paramInt('id'), $targetLang)]);
    }

    public function sendMessage(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $res = $this->c->messaging->sendMessage(
            (int) $user['usac_id'],
            $req->bodyInt('recipient_user_id'),
            $req->bodyString('subject'),
            $req->bodyString('body'),
            $req->bodyString('source_lang') ?: null,
        );
        return Response::json(['ok' => true, 'data' => $res], 201);
    }

    // --- In-Database Media BLOBs (Avatars & Faction Crests) ---
    public function uploadMedia(Request $req): Response
    {
        $user = $this->c->auth->authenticateToken($req->bearerToken());
        $category = $req->bodyString('category', 'avatar');

        $bytes = '';
        $fileEntry = $req->files['file'] ?? null;
        if (is_array($fileEntry) && is_string($fileEntry['tmp_name'] ?? null) && is_uploaded_file($fileEntry['tmp_name'])) {
            $read = file_get_contents($fileEntry['tmp_name']);
            $bytes = is_string($read) ? $read : '';
        } elseif (is_string($req->body['base64'] ?? null)) {
            $decoded = base64_decode($req->body['base64'], true);
            $bytes = is_string($decoded) ? $decoded : '';
        }

        if ($bytes === '') {
            throw new DomainException('No image payload provided.', 'empty_media', 400);
        }

        $res = $this->c->media->storeBlob((int) $user['usac_id'], $category, $bytes);
        return Response::json(['ok' => true, 'data' => $res], 201);
    }

    public function serveMedia(Request $req): Response
    {
        $blob = $this->c->media->fetchBlob($req->paramInt('id'));
        return Response::binary($blob['bytes'], $blob['mime_type']);
    }

    // --- Dynamic JSON Locales & Game Rules ---
    public function getLocale(Request $req): Response
    {
        $lang = preg_replace('/[^a-zA-Z0-9_\-]/', '', $req->params['lang'] ?? 'en') ?? 'en';
        $dir = dirname(__DIR__, 2) . '/locales';
        $file = $dir . '/' . strtolower($lang) . '.json';
        if (!is_file($file)) {
            $file = $dir . '/en.json';
        }
        $raw = file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : [];
        return Response::json(['ok' => true, 'data' => ['locale' => strtolower($lang), 'messages' => is_array($decoded) ? $decoded : []]]);
    }

    public function getRules(Request $req): Response
    {
        return Response::json(['ok' => true, 'data' => $this->c->rules->all()]);
    }
}

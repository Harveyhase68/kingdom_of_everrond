<?php

declare(strict_types=1);

namespace Everrond\Domain\Auth;

use Everrond\Config\AppConfig;
use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;
use Everrond\Domain\Economy\ResourceLedger;
use Everrond\Domain\Map\WorldMapGenerator;
use Everrond\Domain\Time\TickBankService;

/**
 * Handles username+password registration/login, optional email, bearer tokens,
 * IP multi-account declaration + email verification + admin approval,
 * and automatic Capital settlement initialization on registration.
 */
final readonly class AuthService
{
    public function __construct(
        private Connection $db,
        private AppConfig $config,
        private GameRules $rules,
        private WorldMapGenerator $mapGenerator,
        private ResourceLedger $ledger,
        private TickBankService $tickBank,
    ) {}

    /**
     * Registers a new player account and initializes their unconquerable Capital settlement.
     *
     * @return array{user_id: int, username: string, token: string, settlement_id: int, multi_pending_approval: bool}
     */
    public function register(
        string $username,
        string $password,
        string $clientIp,
        ?string $email = null,
        bool $declareMultiAccount = false,
        string $locale = 'en',
        ?int $now = null,
    ): array {
        $now ??= time();
        $username = trim($username);
        $email = $email !== null && trim($email) !== '' ? strtolower(trim($email)) : null;

        if (!preg_match('/^[a-zA-Z0-9_\-]{3,32}$/', $username)) {
            throw new DomainException('Username must be 3-32 alphanumeric characters (underscore/hyphen allowed).', 'invalid_username', 400);
        }
        if (strlen($password) < 8) {
            throw new DomainException('Password must be at least 8 characters long.', 'password_too_short', 400);
        }
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new DomainException('Invalid email address format.', 'invalid_email', 400);
        }

        // Check existing IP registrations for Multi-Account policy
        $sameIpCountRow = $this->db->fetchOne(
            'SELECT COUNT(*) AS cnt FROM user_account WHERE usac_registered_ip = :ip OR usac_last_ip = :ip2',
            [':ip' => $clientIp, ':ip2' => $clientIp],
        );
        $sameIpCount = $sameIpCountRow !== null ? (int) $sameIpCountRow['cnt'] : 0;

        $multiPending = false;
        if ($sameIpCount > 0) {
            if (!$declareMultiAccount || $email === null) {
                throw new DomainException(
                    'Another account already exists on this IP. To play multiple accounts from the same IP, declare shared IP usage and provide a valid email address for verification and admin approval.',
                    'multi_account_requires_email_and_declaration',
                    403,
                );
            }
            if ($sameIpCount >= 3) {
                throw new DomainException('Maximum accounts allowed per IP address reached.', 'ip_account_limit', 403);
            }
            $multiPending = true;
        }

        return $this->db->transaction(function () use ($username, $password, $clientIp, $email, $declareMultiAccount, $multiPending, $locale, $now): array {
            $dup = $this->db->fetchOne('SELECT usac_id FROM user_account WHERE usac_username = :u', [':u' => $username]);
            if ($dup !== null) {
                throw new DomainException('Username is already taken.', 'username_taken', 409);
            }
            if ($email !== null) {
                $dupEmail = $this->db->fetchOne('SELECT usac_id FROM user_account WHERE usac_email = :e', [':e' => $email]);
                if ($dupEmail !== null) {
                    throw new DomainException('Email is already registered.', 'email_taken', 409);
                }
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $verifyToken = $email !== null ? bin2hex(random_bytes(24)) : null;

            $this->db->execute(
                'INSERT INTO user_account (
                    usac_username, usac_password_hash, usac_email, usac_email_verify_token,
                    usac_role, usac_registered_ip, usac_last_ip, usac_multi_declared,
                    usac_is_active, usac_last_active_at, usac_created_at
                 ) VALUES (
                    :user, :hash, :email, :vtok,
                    :role, :ip1, :ip2, :mdecl,
                    :active, :now1, :now2
                 )',
                [
                    ':user' => $username,
                    ':hash' => $hash,
                    ':email' => $email,
                    ':vtok' => $verifyToken,
                    ':role' => 'player',
                    ':ip1' => $clientIp,
                    ':ip2' => $clientIp,
                    ':mdecl' => $declareMultiAccount ? 1 : 0,
                    ':active' => $multiPending ? 0 : 1,
                    ':now1' => $now,
                    ':now2' => $now,
                ],
            );
            $userId = $this->db->lastInsertId();

            // Allocate fair starting Capital tile & late-starter Tick-Bank bonus
            $world = $this->mapGenerator->requireWorldState();
            $initialTicks = $this->tickBank->calculateInitialLateStarterMinutes((int) $world['wrst_epoch_at'], $now);
            $spawnTile = $this->mapGenerator->findFairSpawnTile();
            $tileId = (int) $spawnTile['mpti_id'];

            $this->db->execute(
                "INSERT INTO user_profile (
                    uspr_user_id, uspr_locale, uspr_rank_key, uspr_score, uspr_prestige,
                    uspr_tick_minutes, uspr_last_tick_accrual_at, uspr_ruler_tile_id, uspr_updated_at
                 ) VALUES (:uid, :loc, 'mayor', 100, 0, :ticks, :now0, :tid, :now)",
                [
                    ':uid' => $userId,
                    ':loc' => $locale,
                    ':ticks' => $initialTicks,
                    ':now0' => $now,
                    ':tid' => $tileId,
                    ':now' => $now,
                ],
            );

            $popCfg = $this->rules->section('population');
            $initPop = is_numeric($popCfg['initial_population'] ?? null) ? (float) $popCfg['initial_population'] : 0.0;

            $this->db->execute(
                'INSERT INTO settlement (
                    setl_user_id, setl_tile_id, setl_name, setl_is_capital,
                    setl_population, setl_happiness, setl_tax_rate, setl_water_satisfaction,
                    setl_gold_pocket, setl_gold_vault, setl_last_simulated_at, setl_created_at
                 ) VALUES (
                    :uid, :tid, :sname, 1,
                    :pop, 75, 10, 100,
                    :gold, 0, :now1, :now2
                 )',
                [
                    ':uid' => $userId,
                    ':tid' => $tileId,
                    ':sname' => $username . ' Keep',
                    ':pop' => $this->ledger->toScaled($initPop),
                    ':gold' => $this->ledger->toScaled(300),
                    ':now1' => $now,
                    ':now2' => $now,
                ],
            );
            $settlementId = $this->db->lastInsertId();

            $this->db->execute(
                "UPDATE map_tile SET mpti_owner_user_id = :uid, mpti_settlement_id = :sid, mpti_tile_role = 'city', mpti_claimed_at = :now WHERE mpti_id = :tid",
                [':uid' => $userId, ':sid' => $settlementId, ':now' => $now, ':tid' => $tileId],
            );

            $this->ledger->initializeSettlementResources($settlementId);
            $this->initializeStarterBuildings($settlementId);
            $this->initializeStarterResearch($userId);

            $token = $this->issueToken($userId, 'registration', $now);

            if ($email !== null && $this->config->getBool('mail', 'enabled', false)) {
                $from = $this->config->getString('mail', 'from_address', 'noreply@everrond.com');
                $baseUrl = rtrim($this->config->getString('app', 'base_url', 'https://everrond.com'), '/');
                $verifyUrl = $baseUrl . '/api/auth/verify-email?token=' . urlencode((string) $verifyToken);
                @mail(
                    $email,
                    'Kingdoms of Everrond - Verify your email',
                    "Welcome to Kingdoms of Everrond, {$username}!\n\nVerify your email address here:\n{$verifyUrl}\n",
                    'From: ' . $from,
                );
            }

            return [
                'user_id' => $userId,
                'username' => $username,
                'token' => $token,
                'settlement_id' => $settlementId,
                'multi_pending_approval' => $multiPending,
                'email_verify_token' => $verifyToken,
            ];
        });
    }

    /**
     * Authenticates via username + password, checks multi-account approval, credits offline ticks,
     * and returns a new bearer token.
     *
     * @return array{user_id: int, username: string, role: string, token: string, offline_ticks_earned: int}
     */
    public function login(string $username, string $password, string $clientIp, ?int $now = null): array
    {
        $now ??= time();
        $user = $this->db->fetchOne('SELECT * FROM user_account WHERE usac_username = :u', [':u' => trim($username)]);
        if ($user === null || !password_verify($password, (string) $user['usac_password_hash'])) {
            throw new DomainException('Invalid username or password.', 'invalid_credentials', 401);
        }

        if (((int) $user['usac_multi_declared']) === 1 && $user['usac_multi_approved_at'] === null) {
            throw new DomainException('Shared-IP account is awaiting email verification and admin approval.', 'multi_account_pending', 403);
        }
        if (((int) $user['usac_is_active']) !== 1) {
            throw new DomainException('Account is inactive.', 'account_inactive', 403);
        }

        $userId = (int) $user['usac_id'];
        $earnedTicks = $this->tickBank->creditOfflineAbsence($userId, (int) $user['usac_last_active_at'], $now);

        $this->db->execute(
            'UPDATE user_account SET usac_last_ip = :ip, usac_last_active_at = :now, usac_offline_mail_sent_at = NULL WHERE usac_id = :uid',
            [':ip' => $clientIp, ':now' => $now, ':uid' => $userId],
        );

        $token = $this->issueToken($userId, 'login', $now);

        return [
            'user_id' => $userId,
            'username' => (string) $user['usac_username'],
            'role' => (string) $user['usac_role'],
            'token' => $token,
            'offline_ticks_earned' => $earnedTicks,
        ];
    }

    public function verifyEmail(string $verifyToken, ?int $now = null): int
    {
        $now ??= time();
        $user = $this->db->fetchOne('SELECT usac_id FROM user_account WHERE usac_email_verify_token = :tok', [':tok' => $verifyToken]);
        if ($user === null) {
            throw new DomainException('Invalid email verification token.', 'invalid_verify_token', 404);
        }
        $userId = (int) $user['usac_id'];
        $this->db->execute(
            'UPDATE user_account SET usac_email_verified_at = :now, usac_email_verify_token = NULL WHERE usac_id = :uid',
            [':now' => $now, ':uid' => $userId],
        );
        return $userId;
    }

    public function approveMultiAccount(int $adminUserId, int $targetUserId, ?int $now = null): void
    {
        $now ??= time();
        $target = $this->db->fetchOne('SELECT usac_email_verified_at, usac_multi_declared FROM user_account WHERE usac_id = :uid', [':uid' => $targetUserId]);
        if ($target === null) {
            throw new DomainException('Account not found.', 'user_not_found', 404);
        }
        if ($target['usac_email_verified_at'] === null) {
            throw new DomainException('Shared-IP account must verify its email address before admin approval.', 'email_not_verified', 400);
        }

        $this->db->execute(
            'UPDATE user_account SET usac_multi_approved_at = :now, usac_multi_approved_by = :aid, usac_is_active = 1 WHERE usac_id = :uid',
            [':now' => $now, ':aid' => $adminUserId, ':uid' => $targetUserId],
        );
    }

    /**
     * Resolves an authenticated user from a Bearer token.
     *
     * @return array<string, mixed>
     */
    public function authenticateToken(?string $rawToken, ?int $now = null): array
    {
        $now ??= time();
        if ($rawToken === null || $rawToken === '') {
            throw new DomainException('Authentication token required.', 'unauthorized', 401);
        }

        $hash = hash('sha256', $rawToken);
        $row = $this->db->fetchOne(
            'SELECT u.*, t.ustk_id, t.ustk_expires_at
             FROM user_token t
             INNER JOIN user_account u ON u.usac_id = t.ustk_user_id
             WHERE t.ustk_token_hash = :hash',
            [':hash' => $hash],
        );
        if ($row === null || (int) $row['ustk_expires_at'] < $now || ((int) $row['usac_is_active']) !== 1) {
            throw new DomainException('Invalid or expired session token.', 'unauthorized', 401);
        }

        $this->db->execute('UPDATE user_token SET ustk_last_used_at = :now WHERE ustk_id = :id', [':now' => $now, ':id' => (int) $row['ustk_id']]);
        $this->db->execute('UPDATE user_account SET usac_last_active_at = :now WHERE usac_id = :uid', [':now' => $now, ':uid' => (int) $row['usac_id']]);

        return $row;
    }

    private function issueToken(int $userId, string $label, int $now): string
    {
        $raw = bin2hex(random_bytes(32));
        $hash = hash('sha256', $raw);
        $ttl = $this->config->getInt('app', 'token_ttl_seconds', 2592000);

        $this->db->execute(
            'INSERT INTO user_token (ustk_user_id, ustk_token_hash, ustk_label, ustk_expires_at, ustk_last_used_at, ustk_created_at)
             VALUES (:uid, :hash, :lbl, :exp, :now1, :now2)',
            [
                ':uid' => $userId,
                ':hash' => $hash,
                ':lbl' => $label,
                ':exp' => $now + $ttl,
                ':now1' => $now,
                ':now2' => $now,
            ],
        );

        return $raw;
    }

    private function initializeStarterBuildings(int $settlementId): void
    {
        $starters = [
            ['house', 0, 100, null],
            ['warehouse', 1, 100, null],
            ['well', 1, 100, null],
            ['farm', 1, 100, null],
            ['forestry', 1, 100, null],
            ['quarry', 1, 100, null],
            ['iron_mine', 1, 100, null],
            ['bakery', 1, 100, 'bake_bread'],
            ['blacksmith', 1, 100, 'smelt_iron'],
            ['barracks', 1, 100, null],
        ];

        foreach ($starters as [$key, $lvl, $wage, $recipe]) {
            $this->db->execute(
                'INSERT INTO settlement_building (sbdg_settlement_id, sbdg_building_key, sbdg_level, sbdg_wage_percent, sbdg_active_recipe, sbdg_active_workers)
                 VALUES (:sid, :bkey, :lvl, :wage, :rec, 0)',
                [':sid' => $settlementId, ':bkey' => $key, ':lvl' => $lvl, ':wage' => $wage, ':rec' => $recipe],
            );
        }
        $this->ledger->refreshStorageCaps($settlementId, 1);
    }

    private function initializeStarterResearch(int $userId): void
    {
        foreach (array_keys($this->rules->mapSection('research')) as $techKey) {
            $this->db->execute(
                'INSERT INTO research_progress (rspr_user_id, rspr_tech_key, rspr_level) VALUES (:uid, :tech, 1)',
                [':uid' => $userId, ':tech' => $techKey],
            );
        }
    }
}

<?php

declare(strict_types=1);

namespace Everrond\Domain\Social;

use Everrond\Config\AppConfig;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;

/**
 * Handles player-to-player and system messaging with ON-DEMAND read-time translation.
 * Translations are cached per (message_id, target_lang) in `message_translation`,
 * always returning both translated and original text for "Translated from X (Show original)" UX.
 */
final readonly class MessagingService
{
    public function __construct(
        private Connection $db,
        private AppConfig $config,
        private TranslatorInterface $translator,
    ) {}

    /**
     * @return array{message_id: int}
     */
    public function sendMessage(
        int $senderUserId,
        int $recipientUserId,
        string $subject,
        string $body,
        ?string $sourceLang = null,
        ?int $now = null,
    ): array {
        $now ??= time();
        $subject = trim($subject);
        $body = trim($body);
        $maxChars = $this->config->getInt('translation', 'max_chars_per_message', 2000);

        if ($subject === '' || $body === '') {
            throw new DomainException('Message subject and body are required.', 'empty_message', 400);
        }
        if (mb_strlen($body) > $maxChars) {
            throw new DomainException('Message exceeds maximum length of ' . $maxChars . ' characters.', 'message_too_long', 400);
        }

        $recipient = $this->db->fetchOne('SELECT usac_id FROM user_account WHERE usac_id = :uid', [':uid' => $recipientUserId]);
        if ($recipient === null) {
            throw new DomainException('Recipient not found.', 'recipient_not_found', 404);
        }

        if ($sourceLang === null || $sourceLang === '') {
            $prof = $this->db->fetchOne('SELECT uspr_locale FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $senderUserId]);
            $sourceLang = $prof !== null ? (string) $prof['uspr_locale'] : 'en';
        }

        $this->db->execute(
            'INSERT INTO player_message (pmsg_sender_user_id, pmsg_recipient_user_id, pmsg_subject, pmsg_body, pmsg_source_lang, pmsg_created_at)
             VALUES (:sender, :recip, :subj, :body, :lang, :now)',
            [
                ':sender' => $senderUserId,
                ':recip' => $recipientUserId,
                ':subj' => mb_substr($subject, 0, 190),
                ':body' => $body,
                ':lang' => strtolower(substr($sourceLang, 0, 10)),
                ':now' => $now,
            ],
        );

        return ['message_id' => $this->db->lastInsertId()];
    }

    /**
     * Lists inbox messages WITHOUT triggering external translation calls (translation happens strictly on read!).
     *
     * @return list<array<string, mixed>>
     */
    public function listInbox(int $userId, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        return $this->db->fetchAll(
            'SELECT m.pmsg_id, m.pmsg_sender_user_id, u.usac_username AS sender_username,
                    m.pmsg_subject, m.pmsg_source_lang, m.pmsg_reward_token,
                    m.pmsg_read_at, m.pmsg_created_at,
                    r.rwcl_claimed_at
             FROM player_message m
             LEFT JOIN user_account u ON u.usac_id = m.pmsg_sender_user_id
             LEFT JOIN reward_claim r ON r.rwcl_token = m.pmsg_reward_token
             WHERE m.pmsg_recipient_user_id = :uid
             ORDER BY m.pmsg_created_at DESC, m.pmsg_id DESC
             LIMIT ' . $limit,
            [':uid' => $userId],
        );
    }

    /**
     * Reads a single message and performs cached on-demand translation if recipient language differs from source language.
     *
     * @return array<string, mixed>
     */
    public function readMessage(int $userId, int $messageId, ?string $targetLang = null, ?int $now = null): array
    {
        $now ??= time();
        $msg = $this->db->fetchOne(
            'SELECT m.*, u.usac_username AS sender_username, r.rwcl_claimed_at
             FROM player_message m
             LEFT JOIN user_account u ON u.usac_id = m.pmsg_sender_user_id
             LEFT JOIN reward_claim r ON r.rwcl_token = m.pmsg_reward_token
             WHERE m.pmsg_id = :id AND m.pmsg_recipient_user_id = :uid',
            [':id' => $messageId, ':uid' => $userId],
        );
        if ($msg === null) {
            throw new DomainException('Message not found.', 'message_not_found', 404);
        }

        if ($msg['pmsg_read_at'] === null) {
            $this->db->execute('UPDATE player_message SET pmsg_read_at = :now WHERE pmsg_id = :id', [':now' => $now, ':id' => $messageId]);
        }

        if ($targetLang === null || $targetLang === '') {
            $prof = $this->db->fetchOne('SELECT uspr_locale FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $userId]);
            $targetLang = $prof !== null ? (string) $prof['uspr_locale'] : 'en';
        }
        $targetLang = strtolower(substr($targetLang, 0, 10));
        $sourceLang = strtolower((string) $msg['pmsg_source_lang']);

        $isTranslated = false;
        $displaySubject = (string) $msg['pmsg_subject'];
        $displayBody = (string) $msg['pmsg_body'];

        if ($sourceLang !== $targetLang) {
            $cached = $this->db->fetchOne(
                'SELECT mstr_translated_subject, mstr_translated_body FROM message_translation WHERE mstr_message_id = :mid AND mstr_target_lang = :lang',
                [':mid' => $messageId, ':lang' => $targetLang],
            );
            if ($cached !== null) {
                $displaySubject = (string) $cached['mstr_translated_subject'];
                $displayBody = (string) $cached['mstr_translated_body'];
                $isTranslated = true;
            } else {
                $displaySubject = $this->translator->translate($displaySubject, $sourceLang, $targetLang);
                $displayBody = $this->translator->translate($displayBody, $sourceLang, $targetLang);
                $this->db->execute(
                    'INSERT INTO message_translation (mstr_message_id, mstr_target_lang, mstr_translated_subject, mstr_translated_body, mstr_provider, mstr_created_at)
                     VALUES (:mid, :lang, :subj, :body, :prov, :now)',
                    [
                        ':mid' => $messageId,
                        ':lang' => $targetLang,
                        ':subj' => mb_substr($displaySubject, 0, 190),
                        ':body' => $displayBody,
                        ':prov' => $this->translator->providerName(),
                        ':now' => $now,
                    ],
                );
                $isTranslated = true;
            }
        }

        return [
            'id' => (int) $msg['pmsg_id'],
            'sender_user_id' => $msg['pmsg_sender_user_id'] !== null ? (int) $msg['pmsg_sender_user_id'] : null,
            'sender_username' => $msg['sender_username'],
            'source_lang' => $sourceLang,
            'target_lang' => $targetLang,
            'is_translated' => $isTranslated,
            'subject' => $displaySubject,
            'body' => $displayBody,
            'original_subject' => (string) $msg['pmsg_subject'],
            'original_body' => (string) $msg['pmsg_body'],
            'reward_token' => $msg['pmsg_reward_token'],
            'reward_claimed' => $msg['rwcl_claimed_at'] !== null,
            'created_at' => (int) $msg['pmsg_created_at'],
        ];
    }
}

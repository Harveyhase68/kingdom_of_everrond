<?php

declare(strict_types=1);

namespace Everrond\Domain\Media;

use Everrond\Config\AppConfig;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;
use PDO;

/**
 * Stores and serves all images/BLOBs (profile avatars, custom faction crests, cosmetic assets)
 * directly inside the database `media_asset` table. Temporary upload files are only read into memory
 * and never persisted to the filesystem.
 */
final readonly class MediaAssetService
{
    public function __construct(
        private Connection $db,
        private AppConfig $config,
    ) {}

    /**
     * Validates and stores binary image bytes directly into `media_asset`.
     *
     * @return array{media_id: int, mime_type: string, size_bytes: int, sha256: string}
     */
    public function storeBlob(int $ownerUserId, string $category, string $binaryBytes, ?int $now = null): array
    {
        $now ??= time();
        if (!in_array($category, ['avatar', 'faction_crest', 'cosmetic'], true)) {
            throw new DomainException('Invalid media category.', 'invalid_media_category', 400);
        }

        $size = strlen($binaryBytes);
        $maxBytes = $this->config->getInt('media', 'max_upload_bytes', 524288);
        if ($size <= 0 || $size > $maxBytes) {
            throw new DomainException('Image size must be between 1 byte and ' . $maxBytes . ' bytes.', 'invalid_media_size', 400);
        }

        $mimeType = $this->detectMimeType($binaryBytes);
        $allowed = $this->config->getStringList('media', 'allowed_mime_types');
        if ($allowed === []) {
            $allowed = ['image/png', 'image/jpeg', 'image/webp'];
        }
        if (!in_array($mimeType, $allowed, true)) {
            throw new DomainException('Unsupported image MIME type: ' . $mimeType, 'unsupported_media_type', 415);
        }

        $sha256 = hash('sha256', $binaryBytes);

        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO media_asset (meas_owner_user_id, meas_category, meas_mime_type, meas_size_bytes, meas_sha256, meas_blob, meas_created_at)
             VALUES (:uid, :cat, :mime, :sz, :sha, :blob, :now)',
        );
        $stmt->bindValue(':uid', $ownerUserId, PDO::PARAM_INT);
        $stmt->bindValue(':cat', $category, PDO::PARAM_STR);
        $stmt->bindValue(':mime', $mimeType, PDO::PARAM_STR);
        $stmt->bindValue(':sz', $size, PDO::PARAM_INT);
        $stmt->bindValue(':sha', $sha256, PDO::PARAM_STR);
        $stmt->bindValue(':blob', $binaryBytes, PDO::PARAM_LOB);
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->execute();

        $mediaId = $this->db->lastInsertId();

        if ($category === 'avatar') {
            $this->db->execute(
                'UPDATE user_profile SET uspr_avatar_media_id = :mid, uspr_updated_at = :now WHERE uspr_user_id = :uid',
                [':mid' => $mediaId, ':now' => $now, ':uid' => $ownerUserId],
            );
        }

        return [
            'media_id' => $mediaId,
            'mime_type' => $mimeType,
            'size_bytes' => $size,
            'sha256' => $sha256,
        ];
    }

    /**
     * Loads binary BLOB and MIME type from `media_asset` for direct HTTP streaming.
     *
     * @return array{mime_type: string, bytes: string}
     */
    public function fetchBlob(int $mediaId): array
    {
        $row = $this->db->fetchOne(
            'SELECT meas_mime_type, meas_blob FROM media_asset WHERE meas_id = :id',
            [':id' => $mediaId],
        );
        if ($row === null) {
            throw new DomainException('Media asset not found.', 'media_not_found', 404);
        }

        $blob = $row['meas_blob'];
        if (is_resource($blob)) {
            $content = stream_get_contents($blob);
            $bytes = is_string($content) ? $content : '';
        } else {
            $bytes = is_string($blob) ? $blob : '';
        }

        return [
            'mime_type' => (string) $row['meas_mime_type'],
            'bytes' => $bytes,
        ];
    }

    private function detectMimeType(string $bytes): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->buffer($bytes);
        return is_string($detected) ? $detected : 'application/octet-stream';
    }
}

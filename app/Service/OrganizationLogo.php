<?php

declare(strict_types=1);

namespace Luna\Service;

use finfo;
use InvalidArgumentException;
use Luna\Core\SystemHealth;
use PDO;
use RuntimeException;

final class OrganizationLogo
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_SIDE = 2000;

    public function __construct(private readonly PDO $db, private readonly int $organizationId)
    {
    }

    public function available(): bool
    {
        return SystemHealth::tableExists($this->db, 'organization_logos');
    }

    /** @return array{src:string,width:int,height:int}|null */
    public function preview(): ?array
    {
        if (!$this->available()) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT mime_type, pixel_width, pixel_height, image_bytes FROM organization_logos WHERE organization_id=?');
        $stmt->execute([$this->organizationId]);
        $row = $stmt->fetch();
        if (!$row || !in_array($row['mime_type'], ['image/png', 'image/jpeg'], true)
            || (int) $row['pixel_width'] < 1 || (int) $row['pixel_height'] < 1) {
            return null;
        }
        return ['src'=>'data:' . $row['mime_type'] . ';base64,' . base64_encode($row['image_bytes']),
            'width'=>(int) $row['pixel_width'], 'height'=>(int) $row['pixel_height']];
    }

    public function replace(string $bytes): void
    {
        [$mime, $width, $height, $normalized] = self::normalize($bytes);
        $stmt = $this->db->prepare('INSERT INTO organization_logos (organization_id,mime_type,pixel_width,pixel_height,image_bytes)
            VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE mime_type=VALUES(mime_type), pixel_width=VALUES(pixel_width),
            pixel_height=VALUES(pixel_height), image_bytes=VALUES(image_bytes)');
        $stmt->bindValue(1, $this->organizationId, PDO::PARAM_INT);
        $stmt->bindValue(2, $mime);
        $stmt->bindValue(3, $width, PDO::PARAM_INT);
        $stmt->bindValue(4, $height, PDO::PARAM_INT);
        $stmt->bindValue(5, $normalized, PDO::PARAM_LOB);
        $stmt->execute();
    }

    public function remove(): void
    {
        $this->db->prepare('DELETE FROM organization_logos WHERE organization_id=?')->execute([$this->organizationId]);
    }

    private static function normalize(string $bytes): array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Scegli un logo PNG o JPEG di massimo 2 MB.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $size = @getimagesizefromstring($bytes);
        if (!in_array($mime, ['image/png', 'image/jpeg'], true) || !$size || $mime !== $size['mime']) {
            throw new InvalidArgumentException('Il file deve essere un’immagine PNG o JPEG valida.');
        }
        [$width, $height] = $size;
        if ($width < 1 || $height < 1 || $width > self::MAX_SIDE || $height > self::MAX_SIDE) {
            throw new InvalidArgumentException('Il logo non può superare 2000 × 2000 pixel.');
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new InvalidArgumentException('L’immagine non è leggibile.');
        }
        ob_start();
        try {
            if ($mime === 'image/png') {
                imagesavealpha($image, true);
                $ok = imagepng($image);
            } else {
                $ok = imagejpeg($image, null, 90);
            }
            $normalized = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$ok || $normalized === '') {
            throw new RuntimeException('Impossibile preparare il logo.');
        }
        if (strlen($normalized) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Il logo elaborato supera 2 MB: riduci le dimensioni o usa JPEG.');
        }
        return [$mime, (int) $width, (int) $height, $normalized];
    }
}

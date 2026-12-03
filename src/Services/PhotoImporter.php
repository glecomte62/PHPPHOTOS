<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Photo;
use App\Models\Tag;

/**
 * Ajoute un fichier JPEG à un album : lecture EXIF, détection des doublons, création des
 * images redimensionnées et de la ligne en base. Utilisé par l'envoi depuis l'admin et par
 * bin/import-photos.php. Le fichier source n'est ni déplacé ni supprimé.
 */
final class PhotoImporter
{
    /**
     * @return array{id: int, duplicate: bool, tags: list<string>}
     * @throws ImageException si l'image ne peut pas être traitée
     */
    public function import(int $albumId, string $path, string $originalName): array
    {
        $hash = (string) sha1_file($path);
        $title = self::titleFromFilename($originalName);
        $exif = (new ExifReader())->read($path);
        $duplicate = Photo::findDuplicate($albumId, $hash, $title, $exif['taken_at']);
        if ($duplicate !== null) {
            return ['id' => (int) $duplicate['id'], 'duplicate' => true, 'tags' => []];
        }

        $key = bin2hex(random_bytes(12));
        $dir = media_dir($key);
        $size = (new ImageProcessor())->process($path, $dir, $key, $exif['orientation']);

        // Les mots-clés communs à tout l'album s'appliquent aussi aux nouvelles photos
        $albumTags = Tag::commonToAlbum($albumId);

        try {
            $id = Photo::create([
                'album_id' => $albumId,
                'file_key' => $key,
                'file_hash' => $hash,
                'original_name' => original_filename($originalName),
                'title' => $title,
                'width' => $size['width'],
                'height' => $size['height'],
                'taken_at' => $exif['taken_at'],
                'camera' => self::cut($exif['camera'], 100),
                'lens' => self::cut($exif['lens'], 150),
                'focal_length' => self::cut($exif['focal_length'], 20),
                'aperture' => self::cut($exif['aperture'], 20),
                'shutter' => self::cut($exif['shutter'], 20),
                'iso' => $exif['iso'] !== null && $exif['iso'] >= 1 && $exif['iso'] <= 10_000_000 ? $exif['iso'] : null,
                'lat' => $exif['lat'],
                'lng' => $exif['lng'],
            ]);
        } catch (\Throwable $e) {
            ImageProcessor::deleteVariants($dir, $key);
            throw $e;
        }
        if ($albumTags !== []) {
            Tag::setForPhoto($id, $albumTags);
        }
        return ['id' => $id, 'duplicate' => false, 'tags' => $albumTags];
    }

    public static function titleFromFilename(string $name): string
    {
        $base = mb_scrub((string) pathinfo($name, PATHINFO_FILENAME), 'UTF-8');
        return mb_substr(trim((string) preg_replace('/[_\-]+/', ' ', $base)), 0, 190);
    }

    private static function cut(?string $value, int $max): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $max);
    }
}

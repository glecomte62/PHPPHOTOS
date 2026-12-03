<?php
declare(strict_types=1);

/*
 * Ajoute à un album tous les JPEG d'un dossier, par ordre de nom de fichier, avec le même
 * traitement que l'envoi depuis l'admin (EXIF, doublons ignorés, mots-clés de l'album).
 * Les fichiers du dossier ne sont pas modifiés.
 *
 * Usage : php bin/import-photos.php <album_id> <dossier>
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Models\Album;
use App\Services\ImageException;
use App\Services\PhotoImporter;

ini_set('memory_limit', '1536M');
set_time_limit(0);

$albumId = (int) ($argv[1] ?? 0);
$dir = rtrim((string) ($argv[2] ?? ''), '/');
if ($albumId <= 0 || !is_dir($dir)) {
    fwrite(STDERR, "Usage : php bin/import-photos.php <album_id> <dossier>\n");
    exit(1);
}
if (Album::find($albumId) === null) {
    fwrite(STDERR, "Album $albumId introuvable.\n");
    exit(1);
}

$files = array_filter(
    glob($dir . '/*') ?: [],
    static fn (string $f): bool => is_file($f) && !str_starts_with(basename($f), '.')
);
natcasesort($files);

$importer = new PhotoImporter();
$finfo = new \finfo(FILEINFO_MIME_TYPE);
$added = $duplicates = $skipped = 0;
foreach ($files as $path) {
    $name = basename($path);
    if ($finfo->file($path) !== 'image/jpeg') {
        echo "ignoré (pas un JPEG) : $name\n";
        $skipped++;
        continue;
    }
    try {
        $result = $importer->import($albumId, $path, $name);
    } catch (ImageException $e) {
        echo "refusé : $name — {$e->getMessage()}\n";
        $skipped++;
        continue;
    }
    if ($result['duplicate']) {
        echo "déjà présent : $name\n";
        $duplicates++;
    } else {
        echo "ajouté : $name (photo {$result['id']})\n";
        $added++;
    }
}
echo "$added ajoutée(s), $duplicates déjà présente(s), $skipped ignorée(s)\n";

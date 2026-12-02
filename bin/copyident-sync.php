<?php
declare(strict_types=1);

/*
 * Envoie à Copyident (surveillance des droits d'auteur) les photos qui n'y sont pas encore,
 * dans leur plus grande taille publiée (JPEG 2560 px). Lancé par une tâche cron : chaque passage
 * traite les photos en attente pendant quelques minutes au plus, en respectant la limite de l'API.
 * Ne fait rien si COPYIDENT_API_KEY et COPYIDENT_TOKEN ne sont pas dans le .env.
 *
 * Usage : php bin/copyident-sync.php [--max-minutes=10] [--retry-errors]
 *   --retry-errors : renvoie aussi les photos refusées lors d'un passage précédent
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Models\Setting;
use App\Services\Copyident;
use App\Services\CopyidentException;
use App\Services\Database;
use App\Services\Env;

set_time_limit(0);

$client = Copyident::fromEnv();
if ($client === null) {
    exit(0);
}

// Un seul passage à la fois (le précédent peut encore tourner quand le cron relance)
$lock = fopen(ROOT . '/storage/logs/copyident.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$maxMinutes = 10;
foreach ($argv as $arg) {
    if (preg_match('/^--max-minutes=(\d+)$/', $arg, $m)) {
        $maxMinutes = max(1, (int) $m[1]);
    }
}
if (in_array('--retry-errors', $argv, true)) {
    Database::run('UPDATE photos SET copyident_error = NULL WHERE copyident_id IS NULL AND copyident_error IS NOT NULL');
}
$deadline = time() + $maxMinutes * 60;

$log = static function (string $line): void {
    $line = date('Y-m-d H:i:s') . ' ' . $line . "\n";
    file_put_contents(ROOT . '/storage/logs/copyident.log', $line, FILE_APPEND);
    echo $line;
};

try {
    $collectionName = trim((string) Env::get('COPYIDENT_COLLECTION', '')) ?: 'guillaumelecomte.net';
    $collectionId = (int) Setting::get('copyident_collection_id', '0');
    if ($collectionId <= 0 || Setting::get('copyident_collection_name') !== $collectionName) {
        $collectionId = $client->collectionId($collectionName);
        Setting::set('copyident_collection_id', (string) $collectionId);
        Setting::set('copyident_collection_name', $collectionName);
    }
} catch (CopyidentException $e) {
    $log('Collection inaccessible : ' . $e->getMessage());
    exit(1);
}

$sent = 0;
$failed = 0;
while (time() < $deadline) {
    $photos = Database::all(
        'SELECT p.id, p.file_key, p.title, a.title AS album_title FROM photos p JOIN albums a ON a.id = p.album_id
         WHERE p.copyident_id IS NULL AND p.copyident_error IS NULL ORDER BY p.id LIMIT 50'
    );
    if ($photos === []) {
        break;
    }
    foreach ($photos as $photo) {
        if (time() >= $deadline) {
            break 2;
        }
        $file = ROOT . '/public/' . media_path((string) $photo['file_key'], 2560, 'jpg');
        $jpeg = is_file($file) ? file_get_contents($file) : false;
        if ($jpeg === false) {
            Database::run('UPDATE photos SET copyident_error = ? WHERE id = ?', ['Fichier introuvable', $photo['id']]);
            $failed++;
            continue;
        }
        try {
            $imageId = $client->uploadImage($collectionId, Copyident::imageName((string) $photo['title'], (string) $photo['album_title'], (int) $photo['id']), $jpeg);
            Database::run('UPDATE photos SET copyident_id = ?, copyident_error = NULL WHERE id = ?', [$imageId, $photo['id']]);
            $sent++;
        } catch (CopyidentException $e) {
            if (!$e->permanent) {
                // Clé refusée, API indisponible… : on reprendra au prochain passage
                $log("Arrêt sur la photo {$photo['id']} : " . $e->getMessage());
                break 2;
            }
            Database::run('UPDATE photos SET copyident_error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 255), $photo['id']]);
            $log("Photo {$photo['id']} refusée : " . $e->getMessage());
            $failed++;
        }
        usleep(600_000); // 2 requêtes/s au plus
    }
}

if ($sent > 0 || $failed > 0) {
    $left = (int) Database::value('SELECT COUNT(*) FROM photos WHERE copyident_id IS NULL AND copyident_error IS NULL');
    $log("$sent envoyée(s), $failed refusée(s), $left en attente");
}

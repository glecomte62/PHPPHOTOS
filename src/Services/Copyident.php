<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Client de l'API Copyident (Copytrack User API v1) : envoi des photos à surveiller sur le web.
 * Authentification par clé + jeton (COPYIDENT_API_KEY, COPYIDENT_TOKEN), limite de 2 requêtes/s.
 */
final class Copyident
{
    private const BASE_URL = 'https://api.copytrack.com/v1';
    private const ATTEMPTS = 4;

    /** @var \Closure(string, string, list<string>, ?string): array{0: int, 1: string} */
    private \Closure $send;
    /** @var \Closure(int): void */
    private \Closure $sleep;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $token,
        ?\Closure $send = null,
        ?\Closure $sleep = null,
    ) {
        $this->send = $send ?? self::curl(...);
        $this->sleep = $sleep ?? static function (int $ms): void { usleep($ms * 1000); };
    }

    /** Client configuré par le .env, ou null si la clé ou le jeton manquent. */
    public static function fromEnv(): ?self
    {
        $key = trim((string) Env::get('COPYIDENT_API_KEY', ''));
        $token = trim((string) Env::get('COPYIDENT_TOKEN', ''));
        return $key !== '' && $token !== '' ? new self($key, $token) : null;
    }

    /** Identifiant de la collection portant ce nom, créée si besoin. */
    public function collectionId(string $name): int
    {
        for ($page = 1; $page <= 50; $page++) {
            $list = $this->request('GET', '/collections?per_page=100&page=' . $page);
            foreach ($list as $collection) {
                if (is_array($collection) && ($collection['name'] ?? null) === $name) {
                    return (int) $collection['id'];
                }
            }
            if (count($list) < 100) {
                break;
            }
        }
        return (int) $this->request('POST', '/collections', ['name' => $name])['id'];
    }

    /** Envoie une image JPEG ; renvoie son identifiant Copyident. */
    public function uploadImage(int $collectionId, string $name, string $jpeg): int
    {
        $result = $this->request('POST', '/images', [
            'collection' => $collectionId,
            'image' => base64_encode($jpeg),
            'name' => $name,
            'status' => 'active',
        ]);
        return (int) ($result['id'] ?? 0) ?: throw new CopyidentException('Réponse sans identifiant d\'image.', false);
    }

    /**
     * Nom affiché dans Copyident : « titre — album (n° de photo) », 190 caractères au plus.
     * Copyident refuse deux images du même nom dans une collection, d'où le numéro.
     */
    public static function imageName(string $title, string $album, int $photoId): string
    {
        $title = trim($title);
        $suffix = ' (' . $photoId . ')';
        $name = $title === '' ? $album : $title . ' — ' . $album;
        return mb_substr($name, 0, 190 - mb_strlen($suffix)) . $suffix;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $headers = ['x-api-key: ' . $this->apiKey, 'x-auth-token: ' . $this->token, 'Accept: application/json'];
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        for ($attempt = 1; ; $attempt++) {
            [$status, $response] = ($this->send)($method, self::BASE_URL . $path, $headers, $payload);
            // Limite de débit, panne réseau ou serveur : on patiente puis on réessaie
            $retry = $status === 0 || $status === 429 || $status >= 500;
            if (!$retry || $attempt >= self::ATTEMPTS) {
                break;
            }
            ($this->sleep)(1000 * 2 ** ($attempt - 1));
        }

        $data = json_decode($response, true);
        if ($status >= 200 && $status < 300) {
            return is_array($data) ? $data : [];
        }
        $message = is_array($data) && isset($data['message']) ? (string) $data['message'] : mb_substr(trim(strip_tags($response)), 0, 200);
        // Erreurs de validation : le détail dit quel champ pose problème
        foreach (is_array($data) && is_array($data['details'] ?? null) ? $data['details'] : [] as $errors) {
            foreach (is_array($errors) ? $errors : [] as $error) {
                if (is_array($error) && isset($error['message'])) {
                    $message .= ' — ' . $error['message'];
                }
            }
        }
        // Requête refusée (image invalide, trop lourde…) : inutile de la renvoyer telle quelle.
        // Accès refusé (401/403) : problème de clé, qui concerne toutes les photos.
        $permanent = $status >= 400 && $status < 500 && !in_array($status, [401, 403, 429], true);
        throw new CopyidentException(sprintf('HTTP %d%s', $status, $message !== '' ? ' : ' . $message : ''), $permanent);
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: string}
     */
    private static function curl(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_USERAGENT => 'guillaumelecomte.net',
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        $status = $response === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        return [$status, $response === false ? $error : (string) $response];
    }
}

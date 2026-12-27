<?php
declare(strict_types=1);
defined('CULINA_ROOT') || exit;

/** Longest prompt the image API accepts. */
const IMAGE_PROMPT_MAX = 2000;
const IMAGE_MAX_BYTES = 12_000_000;
const IMAGE_THUMB_SIZE = 240;
/** Seconds to wait for one image. */
const IMAGE_TIMEOUT = 100;
const IMAGE_STYLE = 'Realistic food photography of a freshly cooked, home-made meal, served on a simple ceramic plate or in a bowl on a wooden table, '
    . 'soft natural daylight, slightly elevated angle, appetizing, the food fills most of the frame and is in sharp focus.';
const IMAGE_NEGATIVE = 'text, letters, logo, watermark, people, hands, cutlery, packaging, deformed food, dirty plate, blurry, cartoon, illustration';

/** Image generation failed. $fatal = further requests would fail too, so a queue should stop. */
final class ImageException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $fatal = false)
    {
        parent::__construct($message);
    }
}

function images_enabled(): bool
{
    return trim((string) config('nvidia_api_key')) !== '' && function_exists('curl_init');
}

function image_dir(): string
{
    return rtrim((string) config('data_dir'), '/') . '/images';
}

/** Absolute path of a stored image, or null for unexpected names. */
function image_path(string $file, bool $thumb = false): ?string
{
    if (!preg_match('/^r\d+-[0-9a-f]{12}\.jpg$/D', $file)) {
        return null;
    }
    return image_dir() . '/' . ($thumb ? substr($file, 0, -4) . '-t.jpg' : $file);
}

/** Link to the image of a recipe row; the file name in "v" makes it safe to cache. */
function image_url(array $r, bool $thumb = false): string
{
    return url('image', ['id' => $r['id'], 'size' => $thumb ? 'thumb' : null, 'v' => substr((string) $r['image'], -16, 12)]);
}

/** Prompt for the image model: own description if there is one, otherwise title and main ingredients. */
function image_prompt(array $r): string
{
    $own = trim((string) ($r['image_prompt'] ?? ''));
    if ($own !== '') {
        $subject = 'The dish: ' . rtrim($own, '. ') . '.';
    } else {
        $names = [];
        foreach ($r['ingredients'] ?? [] as $i) {
            if (empty($i['pantry']) && empty($i['optional'])) {
                $names[] = $i['name'];
            }
        }
        $subject = 'The dish (German name): ' . $r['title'] . '.';
        if ($names) {
            $subject .= ' Main ingredients (German): ' . implode(', ', array_slice($names, 0, 10)) . '.';
        }
    }
    $room = IMAGE_PROMPT_MAX - mb_strlen(IMAGE_STYLE) - 1;
    return mb_substr($subject, 0, $room) . ' ' . IMAGE_STYLE;
}

/** Short reason from an API error body, for display next to our own message. */
function image_error_detail(string $body): string
{
    $data = json_decode($body, true);
    $msg = is_array($data) ? ($data['error']['message'] ?? $data['detail'] ?? $data['title'] ?? '') : '';
    $msg = is_string($msg) ? trim((string) preg_replace('/\s+/u', ' ', $msg)) : '';
    return $msg !== '' ? ' Meldung von Nvidia: «' . mb_substr($msg, 0, 200) . '»' : '';
}

/** Turn an API response into raw image bytes. */
function image_parse_response(int $status, string $body): string
{
    if ($status !== 200) {
        $detail = image_error_detail($body);
        throw match (true) {
            $status === 401 || $status === 403 => new ImageException('Nvidia lehnt den API-Key ab. Bitte «nvidia_api_key» in config.php prüfen.' . $detail, true),
            $status === 404 => new ImageException('Nvidia findet das Bildmodell nicht. Möglicherweise ist es für dein Konto nicht über die API freigeschaltet.' . $detail, true),
            $status === 402 || $status === 429 => new ImageException('Das Nvidia-Limit ist erreicht. Bitte später nochmals versuchen.' . $detail, true),
            $status === 422 => new ImageException('Nvidia hat die Anfrage abgelehnt. Bitte die Bildbeschreibung anpassen.' . $detail),
            $status === 202 => new ImageException('Nvidia braucht für das Bild zu lange. Bitte später nochmals versuchen.'),
            default => new ImageException('Nvidia antwortet mit Fehler ' . $status . '. Bitte später nochmals versuchen.' . $detail),
        };
    }
    $data = json_decode($body, true);
    $b64 = is_array($data) ? ($data['b64_image'] ?? null) : null;
    if (!is_string($b64) || $b64 === '') {
        throw new ImageException('Nvidia hat kein Bild geliefert.');
    }
    $bytes = base64_decode($b64, true);
    $info = is_string($bytes) && strlen($bytes) <= IMAGE_MAX_BYTES ? @getimagesizefromstring($bytes) : false;
    if (!$info || $info[2] !== IMAGETYPE_JPEG) {
        throw new ImageException('Nvidia hat kein gültiges JPEG geliefert.');
    }
    return $bytes;
}

/** Request body for one still image. The API rejects unknown fields, including "seed". */
function image_payload(string $prompt): array
{
    return [
        'model_mode' => 'text2image',
        'prompt' => $prompt,
        'negative_prompt' => IMAGE_NEGATIVE,
        'resolution' => '720_16_9',
        'num_inference_steps' => max(1, min(100, (int) config('image_steps'))),
    ];
}

/**
 * One HTTP call to Nvidia; POST with a payload, otherwise GET.
 * @return array{int, string, string} status, body, request id
 */
function image_http(string $url, ?array $payload, int $timeout): array
{
    $requestId = '';
    $headers = ['Authorization: Bearer ' . trim((string) config('nvidia_api_key')), 'Accept: application/json'];
    $ch = curl_init($url);
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => max(1, $timeout),
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$requestId): int {
            if (preg_match('/^nvcf-reqid:\s*([0-9a-f-]{36})\s*$/i', $line, $m)) {
                $requestId = $m[1];
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    if (!is_string($body)) {
        error_log('Culina image request: ' . curl_error($ch));
        throw new ImageException('Nvidia ist nicht erreichbar oder antwortet zu langsam.');
    }
    return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body, $requestId];
}

/** Ask the image API for a picture; returns JPEG bytes. */
function image_request(string $prompt): string
{
    if (!images_enabled()) {
        throw new ImageException('Die Bildgenerierung ist nicht eingerichtet.', true);
    }
    $deadline = time() + IMAGE_TIMEOUT;
    [$status, $body, $requestId] = image_http((string) config('image_endpoint'), image_payload($prompt), IMAGE_TIMEOUT);
    // 202 = still working: ask for the result of the same request until it is ready.
    while ($status === 202 && $requestId !== '' && time() < $deadline) {
        sleep(2);
        [$status, $body] = image_http(config('image_status_endpoint') . '/' . $requestId, null, $deadline - time());
    }
    if ($status !== 200) {
        error_log('Culina image request: HTTP ' . $status . ' ' . substr($body, 0, 500));
    }
    return image_parse_response($status, $body);
}

/** Store the image for a recipe and remove the previous one. Returns the file name. */
function image_store(int $recipeId, string $bytes): string
{
    $dir = image_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new ImageException('Der Ordner für Bilder kann nicht erstellt werden.', true);
    }
    $file = 'r' . $recipeId . '-' . bin2hex(random_bytes(6)) . '.jpg';
    $path = (string) image_path($file);
    if (@file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) {
        @unlink($path);
        throw new ImageException('Das Bild konnte nicht gespeichert werden.', true);
    }
    image_thumbnail($bytes, (string) image_path($file, true));
    $old = (string) q('SELECT image FROM recipes WHERE id = ?', [$recipeId])->fetchColumn();
    q('UPDATE recipes SET image = ? WHERE id = ?', [$file, $recipeId]);
    image_unlink($old);
    return $file;
}

/** Small version for lists. Without GD the full image is used instead. */
function image_thumbnail(string $bytes, string $target): void
{
    if (!function_exists('imagecreatefromstring') || !($src = @imagecreatefromstring($bytes))) {
        return;
    }
    $side = min(imagesx($src), imagesy($src));
    $dst = imagecreatetruecolor(IMAGE_THUMB_SIZE, IMAGE_THUMB_SIZE);
    imagecopyresampled($dst, $src, 0, 0, intdiv(imagesx($src) - $side, 2), intdiv(imagesy($src) - $side, 2),
        IMAGE_THUMB_SIZE, IMAGE_THUMB_SIZE, $side, $side);
    @imagejpeg($dst, $target, 82);
}

function image_unlink(string $file): void
{
    foreach ([false, true] as $thumb) {
        $path = image_path($file, $thumb);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }
}

function image_remove(int $recipeId): void
{
    $old = (string) q('SELECT image FROM recipes WHERE id = ?', [$recipeId])->fetchColumn();
    q("UPDATE recipes SET image = '' WHERE id = ?", [$recipeId]);
    image_unlink($old);
}

/** Generate and store the image for one recipe. */
function image_generate(int $recipeId): string
{
    $r = recipe_get($recipeId);
    if (!$r) {
        throw new ImageException('Dieses Rezept gibt es nicht.');
    }
    return image_store($recipeId, image_request(image_prompt($r)));
}

/** Active recipes without an image. */
function recipes_without_image(): array
{
    $rows = q("SELECT id, title FROM recipes WHERE archived = 0 AND image = ''")->fetchAll();
    sort_by_name($rows, 'title');
    return $rows;
}

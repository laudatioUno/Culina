<?php
declare(strict_types=1);
defined('CULINA_ROOT') || exit;

/** Longest prompt the image API accepts. */
const IMAGE_PROMPT_MAX = 2000;
const IMAGE_MAX_BYTES = 12_000_000;
const IMAGE_THUMB_SIZE = 240;
/** Seconds to wait for one image. */
const IMAGE_TIMEOUT = 60;
const IMAGE_WIDTH = 1280;
const IMAGE_HEIGHT = 720;
/** FLUX has no negative prompt, so the things to avoid are part of the style. */
const IMAGE_STYLE = 'Realistic food photography of a freshly cooked, home-made meal, served on a simple ceramic plate or in a bowl on a wooden table, '
    . 'soft natural daylight, slightly elevated angle, appetizing, the food fills most of the frame and is in sharp focus. '
    . 'No text, no letters, no logos, no people, no hands, no packaging.';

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
    return trim((string) config('cloudflare_api_token')) !== ''
        && trim((string) config('cloudflare_account_id')) !== ''
        && function_exists('curl_init');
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

function image_api_url(): string
{
    return rtrim((string) config('image_api_base'), '/') . '/accounts/' . rawurlencode(trim((string) config('cloudflare_account_id')))
        . '/ai/run/' . trim((string) config('image_model'));
}

/** Form fields for one image. FLUX.2 [klein] takes multipart data and has a fixed number of steps. */
function image_payload(string $prompt): array
{
    return [
        'prompt' => $prompt,
        'width' => (string) IMAGE_WIDTH,
        'height' => (string) IMAGE_HEIGHT,
        'seed' => (string) random_int(1, 2_147_483_647),
    ];
}

/** Cloudflare error codes and messages from an error body. */
function image_errors(string $body): array
{
    $data = json_decode($body, true);
    $out = [];
    foreach ((is_array($data) && is_array($data['errors'] ?? null)) ? $data['errors'] : [] as $e) {
        if (is_array($e)) {
            $out[] = ['code' => (int) ($e['code'] ?? 0), 'message' => trim((string) preg_replace('/\s+/u', ' ', (string) ($e['message'] ?? '')))];
        }
    }
    return $out;
}

/** Turn an API response into raw JPEG bytes. */
function image_parse_response(int $status, string $body): string
{
    $data = json_decode($body, true);
    if ($status !== 200 || !is_array($data) || ($data['success'] ?? true) === false) {
        $errors = image_errors($body);
        $first = $errors[0]['message'] ?? '';
        $detail = $first !== '' ? ' Meldung von Cloudflare: «' . mb_substr($first, 0, 200) . '»' : '';
        $text = mb_strtolower(implode(' ', array_column($errors, 'message')));
        $limit = $status === 429 || str_contains($text, 'neuron') || str_contains($text, 'daily free allocation') || str_contains($text, 'rate limit');
        throw match (true) {
            $status === 401 || $status === 403 || in_array(10000, array_column($errors, 'code'), true)
                => new ImageException('Cloudflare lehnt den Zugriff ab. Bitte «cloudflare_api_token» und «cloudflare_account_id» in config.php prüfen.' . $detail, true),
            $limit => new ImageException('Das Tageskontingent von Cloudflare ist aufgebraucht. Es wird um 01:00 Uhr (00:00 UTC) zurückgesetzt.' . $detail, true),
            $status === 404 || str_contains($text, 'no such model')
                => new ImageException('Cloudflare kennt das Bildmodell nicht. Bitte «image_model» in config.php prüfen.' . $detail, true),
            $status === 400 => new ImageException('Cloudflare hat die Anfrage abgelehnt. Bitte die Bildbeschreibung anpassen.' . $detail),
            default => new ImageException('Cloudflare antwortet mit Fehler ' . $status . '. Bitte später nochmals versuchen.' . $detail),
        };
    }
    $b64 = $data['result']['image'] ?? $data['image'] ?? null;
    if (!is_string($b64) || $b64 === '') {
        throw new ImageException('Cloudflare hat kein Bild geliefert.');
    }
    $bytes = base64_decode($b64, true);
    $info = is_string($bytes) && strlen($bytes) <= IMAGE_MAX_BYTES ? @getimagesizefromstring($bytes) : false;
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        throw new ImageException('Cloudflare hat kein gültiges Bild geliefert.');
    }
    return $info[2] === IMAGETYPE_JPEG ? $bytes : image_to_jpeg((string) $bytes);
}

/** Convert PNG or WebP to JPEG, so every stored image has the same format. */
function image_to_jpeg(string $bytes): string
{
    if (!function_exists('imagecreatefromstring') || !($im = @imagecreatefromstring($bytes))) {
        throw new ImageException('Das Bild kommt als PNG oder WebP. Zum Umwandeln braucht PHP die Erweiterung «gd».', true);
    }
    ob_start();
    imagejpeg($im, null, 88);
    return (string) ob_get_clean();
}

/**
 * One call to Cloudflare Workers AI.
 * @return array{int, string} status, body
 */
function image_http(array $fields, int $timeout): array
{
    $ch = curl_init(image_api_url());
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        // An array makes cURL send multipart/form-data, which the model requires.
        CURLOPT_POSTFIELDS => $fields,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . trim((string) config('cloudflare_api_token')), 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => max(1, $timeout),
    ]);
    $body = curl_exec($ch);
    if (!is_string($body)) {
        error_log('Culina image request: ' . curl_error($ch));
        throw new ImageException('Cloudflare ist nicht erreichbar oder antwortet zu langsam.');
    }
    return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
}

/** Ask the image API for a picture; returns JPEG bytes. */
function image_request(string $prompt): string
{
    if (!images_enabled()) {
        throw new ImageException('Die Bildgenerierung ist nicht eingerichtet.', true);
    }
    [$status, $body] = image_http(image_payload($prompt), IMAGE_TIMEOUT);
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

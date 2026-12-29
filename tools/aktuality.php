<?php

// Vloží do aktuality.html příspěvky a reels z facebookové stránky a uloží k nim fotky.
// Spouští ho nasazení v PHP 8.5: FACEBOOK_PAGE_TOKEN=… php tools/aktuality.php public
// Token je „Page access token“ s oprávněními pages_show_list, pages_read_engagement a pages_read_user_content.

declare(strict_types=1);

const PAGE = 'Smysluplně';
const GRAPH = 'https://graph.facebook.com/v27.0/me';
const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const MONTHS = ['ledna', 'února', 'března', 'dubna', 'května', 'června', 'července', 'srpna', 'září', 'října', 'listopadu', 'prosince'];

/** @return array{int, ?string, string} stav, typ obsahu a tělo odpovědi */
function get(string $url): array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 30]);
    $body = curl_exec($curl);
    if ($body === false) {
        throw new RuntimeException(curl_error($curl));
    }

    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), curl_getinfo($curl, CURLINFO_CONTENT_TYPE) ?: null, $body];
}

/** Dotaz na stránku, které patří token. */
function graph(string $path, array $params): array
{
    [$status, , $body] = get(GRAPH . "$path?" . http_build_query([...$params, 'access_token' => getenv('FACEBOOK_PAGE_TOKEN')]));
    $json = json_decode($body, true);
    if ($status !== 200 || !is_array($json)) {
        throw new RuntimeException(($json['error']['message'] ?? 'neplatná odpověď') . " (odpověď $status)");
    }

    return $json;
}

function load(string $edge, string $fields): array
{
    $items = [];
    $after = null;
    do {
        $json = graph("/$edge", ['fields' => $fields, 'limit' => 25, 'after' => $after]);
        array_push($items, ...$json['data']);
        $after = isset($json['paging']['next']) ? $json['paging']['cursors']['after'] : null;
    } while ($after !== null);

    return $items;
}

function fromPost(array $post): ?array
{
    $attachment = $post['attachments']['data'][0] ?? [];
    $photos = $attachment['subattachments']['data'] ?? [];
    $mediaType = $attachment['media_type'] ?? '';
    $text = $post['message'] ?? '';

    // Nová profilová nebo úvodní fotka bez textu není aktualita.
    $isProfileChange = $text === '' && in_array($attachment['type'] ?? '', ['profile_media', 'cover_photo'], true);
    if ($isProfileChange || ($post['is_hidden'] ?? false) || ($post['is_expired'] ?? false)) {
        return null;
    }

    $link = in_array($mediaType, ['link', 'event'], true) ? $attachment['unshimmed_url'] ?? $attachment['url'] ?? null : null;

    return [
        'id' => $post['id'],
        'date' => $post['created_time'],
        'text' => $text,
        'image' => $attachment['media']['image'] ?? $photos[0]['media']['image'] ?? ['src' => $post['full_picture'] ?? null],
        'link' => $link !== null && !str_contains($text, $link) ? ['url' => $link, 'title' => $attachment['title'] ?? $link] : null,
        'url' => $post['permalink_url'],
        'label' => match (true) {
            $mediaType === 'video' => 'Přehrát video na Facebooku',
            count($photos) > 1 => 'Příspěvek a další fotky na Facebooku',
            default => 'Příspěvek na Facebooku',
        },
    ];
}

function fromReel(array $reel): array
{
    $formats = array_filter($reel['format'] ?? [], fn (array $format) => isset($format['picture']));
    usort($formats, fn (array $a, array $b) => $b['width'] <=> $a['width']);
    $largest = array_first($formats);

    return [
        'id' => $reel['id'],
        'date' => $reel['created_time'],
        'text' => $reel['description'] ?? '',
        'image' => $largest
            ? ['src' => $largest['picture'], 'width' => $largest['width'], 'height' => $largest['height']]
            : ['src' => $reel['picture'] ?? null],
        'link' => null,
        'url' => "https://www.facebook.com/reel/{$reel['id']}",
        'label' => 'Přehrát video na Facebooku',
    ];
}

function download(string $id, array $image): ?array
{
    if (!isset($image['src'])) {
        return null;
    }
    try {
        [$status, $type, $data] = get($image['src']);
        $extension = EXTENSIONS[$type ?? ''] ?? null;
        if ($status !== 200 || $extension === null) {
            throw new RuntimeException("odpověď $status");
        }

        return [...$image, 'file' => "img/aktuality/$id.$extension", 'data' => $data];
    } catch (RuntimeException $e) {
        echo "::warning::Příspěvek $id je bez fotky, nepodařilo se ji stáhnout: {$e->getMessage()}\n";

        return null;
    }
}

function anchor(string $url, string $text, ?string $label = null, string $attributes = ''): string
{
    return sprintf(
        '<a %shref="%s" target="_blank" rel="noopener" aria-label="%s (otevře se na nové kartě)">%s</a>',
        $attributes,
        htmlspecialchars($url),
        htmlspecialchars($label ?? $text),
        htmlspecialchars($text),
    );
}

/** Prázdný řádek dělí odstavce, adresy v textu se změní na odkazy. */
function paragraphs(string $text): string
{
    $html = '';
    foreach (preg_split('/\R\s*\R/u', trim($text), flags: PREG_SPLIT_NO_EMPTY) as $paragraph) {
        $parts = preg_split('~((?:https?://|www\.)[^\s<>"]*[^\s<>".,;:!?)“”])~u', $paragraph, flags: PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            $parts[$i] = $i % 2 ? anchor(preg_replace('/^www\./', 'https://$0', $part), $part) : htmlspecialchars($part);
        }
        $html .= '<p>' . preg_replace('/\R/u', '<br>', implode('', $parts)) . "</p>\n";
    }

    return $html;
}

function render(array $item): string
{
    ['date' => $date, 'photo' => $photo, 'link' => $link] = $item;
    $day = $date->format('j. ') . MONTHS[$date->format('n') - 1] . $date->format(' Y');
    $size = isset($photo['width'], $photo['height']) ? " width=\"{$photo['width']}\" height=\"{$photo['height']}\"" : '';

    return '<article class="card' . ($photo ? ' duo duo-left' : '') . "\">\n"
        . '<div' . ($photo ? '' : ' class="text"') . ">\n"
        . "<h2><time datetime=\"{$date->format('c')}\">$day</time></h2>\n"
        . paragraphs($item['text'])
        . ($link ? '<p>' . anchor($link['url'], $link['title']) . "</p>\n" : '')
        . '<p>' . anchor($item['url'], $item['label'], "{$item['label']} z $day", 'class="more" ') . "</p>\n"
        . "</div>\n"
        . ($photo ? "<img class=\"duo-photo\" src=\"{$photo['file']}\"$size alt=\"Fotka k příspěvku z $day\" loading=\"lazy\">\n" : '')
        . "</article>\n";
}

set_error_handler(static fn (int $type, string $message) => throw new ErrorException($message));

try {
    $dir = $argv[1];

    // Stejný účet může spravovat víc stránek. Token jiné z nich by na web pustil cizí příspěvky.
    $name = graph('', ['fields' => 'name'])['name'];
    if ($name !== PAGE) {
        throw new RuntimeException("Token patří stránce „{$name}“, ne „" . PAGE . '“.');
    }

    $posts = load('published_posts', 'id,message,created_time,permalink_url,is_hidden,is_expired,full_picture,'
        . 'attachments{type,media_type,title,url,unshimmed_url,media{image},subattachments{media{image}}}');
    // Výpis příspěvků reels nevrací. Kdyby v něm některé bylo, podruhé se nepřidá.
    $known = json_encode($posts, JSON_THROW_ON_ERROR);
    $reels = array_filter(
        load('video_reels', 'id,description,created_time,picture,format{picture,width,height}'),
        fn (array $reel) => !str_contains($known, $reel['id']),
    );

    $items = [];
    foreach (array_filter([...array_map(fromPost(...), $posts), ...array_map(fromReel(...), $reels)]) as $item) {
        $item['photo'] = download($item['id'], $item['image']);
        $item['date'] = new DateTimeImmutable($item['date'])->setTimezone(new DateTimeZone('Europe/Prague'));
        if ($item['text'] !== '' || $item['link'] || $item['photo']) {
            $items[] = $item;
        }
    }
    if ($items === []) {
        throw new RuntimeException('Facebook nevrátil žádný příspěvek.');
    }
    usort($items, fn (array $a, array $b) => $b['date'] <=> $a['date']);

    $page = file_get_contents("$dir/aktuality.html");
    $html = implode('', array_map(render(...), $items));
    $page = preg_replace_callback('/<!-- prispevky:.*<!-- \/prispevky -->\n/s', fn () => $html, $page, count: $count);
    if ($count !== 1) {
        throw new RuntimeException('V aktuality.html chybí značky pro příspěvky.');
    }

    if (!is_dir("$dir/img/aktuality")) {
        mkdir("$dir/img/aktuality");
    }
    foreach (array_filter(array_column($items, 'photo')) as $photo) {
        file_put_contents("$dir/{$photo['file']}", $photo['data']);
    }
    file_put_contents("$dir/aktuality.html", $page);
    echo 'Načteno příspěvků: ' . count($items) . "\n";
} catch (Throwable $e) {
    echo "::error::Příspěvky z Facebooku se nepodařilo načíst: {$e->getMessage()}\n";
    exit(1);
}

<?php
// php/includes/partners.php
// Manufacturer and retailer links shown above the footer on every public page.
// Stored in php/data/partners.json as an ordered list of {group, name, subtitle, url, logo};
// until the admin saves the list for the first time, the built-in list below is used.

require_once __DIR__ . '/storage.php';

const PARTNER_GROUPS = ['manufacturer' => 'Ražotājs', 'retailer' => 'Tirgotājs'];
const HEALTHSTORE_PRODUCTS_URL = 'https://healthstore.lv/catalog/ortopedija/pedu_veseliba/?set_filter=y&MAX_SMART_FILTER_5568_1456054559=Y&MAX_SMART_FILTER_5568_4211120232=Y';
const HEALTHSTORE_LOGO_PATH = 'img/partners/healthstore-logo.png';

function default_partners(): array
{
    $row = fn(string $group, string $name, string $url, string $subtitle = '', string $logo = '') =>
        ['group' => $group, 'name' => $name, 'subtitle' => $subtitle, 'url' => $url, 'logo' => $logo];
    return [
        $row('manufacturer', 'Eduard Gerlach GmbH', 'https://www.gehwol.de/', 'GEHWOL ražotājs'),
        $row('retailer', 'BENU Aptieka', 'https://www.benu.lv/zimoli/gehwol'),
        $row('retailer', 'Apotheka', 'https://www.apotheka.lv/'),
        $row('retailer', 'Euroaptieka', 'https://www.euroaptieka.lv/l/gehwol'),
        $row('retailer', 'Hairshop', 'https://www.hairshop.lv/lv/gehwol', '', 'img/partners/hairshop.jpeg'),
        $row('retailer', 'Healthstore.lv', HEALTHSTORE_PRODUCTS_URL, '', HEALTHSTORE_LOGO_PATH),
    ];
}

/** Only built partner assets and files uploaded through the partner editor are accepted. */
function is_partner_logo_path(string $path): bool
{
    return (bool)preg_match(
        '~^(?:img/partners/[a-zA-Z0-9_.@+-]+|uploads/partners/[a-f0-9]{32})\.(?:jpe?g|png|webp)$~i',
        $path
    );
}

/** A branded image for partners that have supplied one. Older built-in rows get their added logos. */
function partner_logo(array $partner): ?array
{
    $src = trim((string)($partner['logo'] ?? ''));
    if (strcasecmp($src, 'img/partners/Healthstore1.png') === 0) {
        $src = HEALTHSTORE_LOGO_PATH;
    }
    if (!array_key_exists('logo', $partner)) {
        $host = strtolower((string)parse_url((string)($partner['url'] ?? ''), PHP_URL_HOST));
        $src = match (true) {
            in_array($host, ['hairshop.lv', 'www.hairshop.lv'], true) => 'img/partners/hairshop.jpeg',
            in_array($host, ['healthstore.lv', 'www.healthstore.lv'], true) => HEALTHSTORE_LOGO_PATH,
            default => '',
        };
    }
    if (!is_partner_logo_path($src)) {
        return null;
    }
    return ['src' => $src, 'alt' => trim((string)($partner['name'] ?? ''))];
}

function load_partners(): array
{
    if (!file_exists(storage_path('partners'))) {
        return default_partners();
    }
    $partners = load_collection('partners');

    // Lists saved before logo management existed have no `logo` key. Add the newly supplied
    // Healthstore card to that legacy list once; after the next admin save every row has the
    // key, so editors can remove the card normally without it being restored here.
    $legacy = $partners !== [] && !array_filter($partners, fn($p) => array_key_exists('logo', $p));
    if ($legacy) {
        foreach ($partners as &$partner) {
            $host = strtolower((string)parse_url((string)($partner['url'] ?? ''), PHP_URL_HOST));
            $path = (string)parse_url((string)($partner['url'] ?? ''), PHP_URL_PATH);
            if (in_array($host, ['healthstore.lv', 'www.healthstore.lv'], true) && ($path === '' || $path === '/')) {
                $partner['url'] = HEALTHSTORE_PRODUCTS_URL;
            }
        }
        unset($partner);
    }
    $hasHealthstore = (bool)array_filter($partners, function ($p): bool {
        $host = strtolower((string)parse_url((string)($p['url'] ?? ''), PHP_URL_HOST));
        return in_array($host, ['healthstore.lv', 'www.healthstore.lv'], true);
    });
    if ($legacy && !$hasHealthstore) {
        $defaults = default_partners();
        $partners[] = $defaults[array_key_last($defaults)];
    }
    return $partners;
}

function is_partner_url(string $url): bool
{
    return (bool)preg_match('~^https?://[^\s/]+\.[^\s]+$~i', $url) && filter_var($url, FILTER_VALIDATE_URL) !== false;
}

/**
 * Rows posted by the admin form (partners[i][group|name|subtitle|url|sort_order|remove]):
 * removed and fully empty rows are dropped, the rest are sorted by sort_order.
 * @return array{0: array, 1: list<string>} rows, errors
 */
function partners_from_form(mixed $posted): array
{
    $rows = [];
    $errors = [];
    foreach (is_array($posted) ? $posted : [] as $i => $p) {
        $p = is_array($p) ? $p : [];
        $row = [
            'group' => array_key_exists($p['group'] ?? '', PARTNER_GROUPS) ? $p['group'] : 'retailer',
            'name' => trim((string)($p['name'] ?? '')),
            'subtitle' => trim((string)($p['subtitle'] ?? '')),
            'url' => trim((string)($p['url'] ?? '')),
            'logo' => !empty($p['logo_remove']) ? '' : trim((string)($p['logo'] ?? '')),
        ];
        if (!empty($p['remove']) || ($row['name'] === '' && $row['url'] === '' && $row['subtitle'] === '' && $row['logo'] === '')) {
            continue;
        }
        if (!mb_check_encoding(implode('', $row), 'UTF-8')) {
            $errors[] = 'Rindā ' . ((int)$i + 1) . ': nederīgas rakstzīmes.';
            continue;
        }
        $label = $row['name'] !== '' ? "„{$row['name']}”" : 'Rindā ' . ((int)$i + 1);
        if ($row['name'] === '') {
            $errors[] = "{$label}: norādi nosaukumu.";
        }
        if (!is_partner_url($row['url'])) {
            $errors[] = "{$label}: saitei jābūt pilnai adresei, piemēram, https://www.example.lv/.";
        }
        if ($row['logo'] !== '' && !is_partner_logo_path($row['logo'])) {
            $errors[] = "{$label}: nederīgs logotipa ceļš.";
            $row['logo'] = '';
        }
        if (mb_strlen($row['name']) > 100 || mb_strlen($row['subtitle']) > 100 || strlen($row['url']) > 500) {
            $errors[] = "{$label}: teksts ir pārāk garš.";
        }
        $rows[] = [(int)($p['sort_order'] ?? 0), count($rows), $row];
    }
    usort($rows, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    return [array_column($rows, 2), $errors];
}

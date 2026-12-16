<?php
/* scan.php — "Listing Scanner": one Etsy listing → full risk report.
 *   POST { url, token, text? }  ->  { listing, verdict, risk_score, summary, ip[], issues[], checklist[],
 *                                     photo_findings, duplicates{query,total,matches[],own[]}, notes[] }
 * 1. Reads the listing through the Etsy Open API (title, tags, description, who_made, photos, shop).
 * 2. Searches Etsy for the same product (keyword search, other shops) and pulls their photos.
 * 3. One AI call (Gemini vision) checks the text + photos against Etsy's policies, and compares the
 *    photos with the other listings to spot the same product listed elsewhere.
 * 4. The verdict is recomputed here from the findings, so it can't be "safe" while a red issue exists. */

define('ETSY_STUDIO', 1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
set_time_limit(180);

require __DIR__ . '/lib/Anthropic.php';
require __DIR__ . '/lib/Gemini.php';
require __DIR__ . '/lib/OpenRouter.php';
require __DIR__ . '/lib/store.php';

$configPath = dirname(__DIR__) . '/config.php';
if (!file_exists($configPath)) { echo json_encode(['error' => 'Setup needed: add your API key in config.php.']); exit; }
$config   = require $configPath;
$provider = strtolower($config['provider'] ?? 'anthropic');

try {
    $in       = json_decode(file_get_contents('php://input'), true) ?: [];
    $url      = trim((string) ($in['url'] ?? ''));
    $pasted   = trim((string) ($in['text'] ?? ''));
    $authUser = els_user_by_token(trim((string) ($in['token'] ?? '')));
    $etsyKey  = trim((string) ($config['etsy_api_key'] ?? ''));
    $notes    = [];

    if (!preg_match('~/listing/(\d+)(?:/([^/?#]+))?~i', $url, $lm) && !preg_match('~^(\d{6,})$~', $url, $lm)) {
        throw new RuntimeException('Paste an Etsy listing link, like https://www.etsy.com/listing/1234567890/product-name');
    }
    $id = $lm[1];

    // ---- 1. the listing ----
    $raw = null;
    if ($etsyKey !== '' && $id !== '0') {   // id 0 = pasted text only
        try { $raw = scan_etsy($etsyKey, '/application/listings/' . $id . '?includes=Images,Shop'); }
        catch (Throwable $e) { $notes[] = 'Etsy API: ' . $e->getMessage(); }
    }
    if ($raw) {
        $listing = scan_norm($raw);
        if (($raw['state'] ?? 'active') !== 'active') { $notes[] = 'This listing is “' . $raw['state'] . '” on Etsy (not active).'; }
    } else {
        $title = ucwords(trim(str_replace(['-', '_', '+'], ' ', urldecode($lm[2] ?? ''))));
        if ($title === '' && $pasted === '') {
            throw new RuntimeException('Couldn’t read this listing from Etsy. Paste the listing’s title, tags and description in the box below and scan again.');
        }
        $listing = ['id' => $id, 'title' => $title, 'description' => '', 'tags' => [], 'materials' => [], 'who_made' => '', 'when_made' => '',
                    'is_supply' => false, 'production_partners' => 0, 'url' => 'https://www.etsy.com/listing/' . $id, 'images' => [],
                    'price' => '', 'shop' => '', 'shop_id' => 0, 'favorites' => 0, 'views' => 0];
        if ($id !== '0') $notes[] = 'Etsy listing data was not available — scanned the link title' . ($pasted !== '' ? ' and the text you pasted.' : ' only. Paste the title, tags and description for a full scan.');
    }
    if ($pasted !== '') { $listing['pasted'] = mb_substr($pasted, 0, 5000); }

    // ---- 2. the same product elsewhere on Etsy ----
    $dup = ['query' => '', 'total' => 0, 'matches' => [], 'own' => []];
    $cands = [];
    if ($etsyKey !== '' && $listing['title'] !== '') {
        $queries = scan_queries($listing['title']);
        $dup['query'] = $queries[0] ?? '';
        $seen = [$id => true];
        foreach ($queries as $qi => $q) {
            try { $res = scan_etsy($etsyKey, '/application/listings/active?limit=40&sort_on=score&keywords=' . rawurlencode($q)); }
            catch (Throwable $e) { $notes[] = 'Etsy search: ' . $e->getMessage(); break; }
            if ($qi === 0) { $dup['total'] = (int) ($res['count'] ?? 0); }
            foreach (($res['results'] ?? []) as $r) {
                $lid = (string) ($r['listing_id'] ?? '');
                if ($lid === '' || isset($seen[$lid])) { continue; }
                $seen[$lid] = true;
                $t = html_entity_decode((string) ($r['title'] ?? ''), ENT_QUOTES, 'UTF-8');
                $cands[] = ['id' => $lid, 'title' => $t, 'url' => 'https://www.etsy.com/listing/' . $lid,
                            'shop_id' => (int) ($r['shop_id'] ?? 0), 'price' => scan_price($r['price'] ?? []),
                            'favorites' => (int) ($r['num_favorers'] ?? 0), 'sim' => scan_sim($listing['title'], $t), 'image' => ''];
            }
        }
        usort($cands, fn($a, $b) => $b['sim'] <=> $a['sim']);
        $own = array_values(array_filter($cands, fn($c) => $listing['shop_id'] && $c['shop_id'] === $listing['shop_id']));
        $cands = array_slice(array_values(array_filter($cands, fn($c) => !$listing['shop_id'] || $c['shop_id'] !== $listing['shop_id'])), 0, 12);
        $dup['own'] = array_map(fn($c) => array_diff_key($c, ['shop_id' => 1]), array_slice(array_filter($own, fn($c) => $c['sim'] >= 70), 0, 5));

        if ($cands) {   // their photos (search results carry none)
            try {
                $b = scan_etsy($etsyKey, '/application/listings/batch?includes=Images&listing_ids=' . implode(',', array_column($cands, 'id')));
                $img = [];
                foreach (($b['results'] ?? []) as $r) { $img[(string) $r['listing_id']] = (string) ($r['images'][0]['url_170x135'] ?? ''); }
                foreach ($cands as &$c) { $c['image'] = $img[$c['id']] ?? ''; }
                unset($c);
            } catch (Throwable $e) { $notes[] = 'Etsy photos: ' . $e->getMessage(); }
        }
    }

    // ---- 3. AI review (text + photos) ----
    $client = scan_client($config, $provider);
    $mine   = array_slice($listing['images'], 0, 3);
    $dl     = scan_download(array_merge(array_column($mine, 'large'), array_column($cands, 'image')));
    $parts  = [];
    $photoCount = 0;
    foreach ($mine as $i => $im) {
        if (!empty($dl[$im['large']])) { $parts[] = ['text' => 'LISTING PHOTO ' . ($i + 1) . ':']; $parts[] = $dl[$im['large']]; $photoCount++; }
    }
    $candLines = [];
    foreach ($cands as $i => $c) {
        $tag = 'C' . ($i + 1);
        $candLines[] = $tag . ' (id ' . $c['id'] . '): ' . mb_substr($c['title'], 0, 140) . ($c['price'] ? ' — ' . $c['price'] : '');
        if (!empty($dl[$c['image']])) { $parts[] = ['text' => 'OTHER SHOP LISTING ' . $tag . ' PHOTO:']; $parts[] = $dl[$c['image']]; }
    }

    $data = [
        'title'               => $listing['title'],
        'tags'                => $listing['tags'],
        'materials'           => $listing['materials'],
        'who_made'            => $listing['who_made'],
        'when_made'           => $listing['when_made'],
        'is_supply'           => $listing['is_supply'],
        'production_partners' => $listing['production_partners'],
        'price'               => $listing['price'],
        'description'         => mb_substr($listing['description'], 0, 3500),
    ];
    if (isset($listing['pasted'])) { $data['pasted_by_seller'] = $listing['pasted']; }

    $user = "THE SELLER'S LISTING:\n" . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
          . "\n\nPhotos attached: {$photoCount} of the seller's listing photos"
          . ($candLines ? ', then one photo for each OTHER SHOP listing below.' : '.')
          . " If no photos are actually attached, set photo_findings to \"Photos not checked\" and judge text only.\n"
          . ($candLines ? "\nOTHER ETSY SHOPS' LISTINGS found by searching Etsy for this product:\n" . implode("\n", $candLines) . "\n" : '')
          . "\nReturn ONLY this JSON:\n"
          . '{"verdict":"safe|caution|unsafe","risk_score":0-100,"summary":string (2-3 plain sentences for the seller),'
          . '"ip":[{"term":string,"owner":string (who owns it),"kind":"trademark|copyright|publicity|design","where":"title|tags|description|materials|photo","severity":"red|amber","text":string,"fix":string}],'
          . '"issues":[{"severity":"red|amber","policy":string,"where":string,"match":string (exact words),"text":string,"fix":string}],'
          . '"photo_findings":string (logos, brand names, characters, printed text or watermarks visible in the photos — or "Nothing risky visible"),'
          . '"duplicates":[{"id":string (C-listing id),"match":"same|similar|different","note":string (why, 1 short sentence)}],'
          . '"originality":{"risk":"low|medium|high","text":string},'
          . '"checklist":[{"rule":string,"status":"pass|warn|fail","note":string}]}'
          . "\n- duplicates: one entry for EVERY other-shop listing above, judged mainly by comparing PHOTOS. "
          . "\"same\" = the identical product: same design/artwork, same supplier or factory item, or the same photo reused. "
          . "\"similar\" = the SAME kind of product (not an accessory for it) with a very close design that buyers could mistake for it. "
          . "\"different\" = anything else, incl. the same product category with a different design, accessories, or add-ons. Be strict.\n"
          . '- checklist: exactly these rules in this order: Trademarks & brands; Copyright (characters, art, quotes, lyrics); '
          . 'Celebrity names & likeness; Prohibited items; Medical & safety claims; Creativity Standards (who made it); '
          . 'Photos are the seller\'s own; Fees & off-Etsy contact; Search manipulation (tags & title); Product safety & labelling.';
    if ($provider !== 'anthropic') { $user .= "\n\nReturn ONLY the raw JSON, no code fences."; }

    $raw = $client->message(scan_policy(), $user, ['max_tokens' => 7000, 'json_schema' => scan_schema(), 'parts' => $parts]);
    $ai  = json_decode($raw, true);
    if (!is_array($ai)) { throw new RuntimeException('The AI returned an unexpected format. Please try again.'); }

    // ---- 4. merge + final verdict ----
    $byId = [];
    foreach (($ai['duplicates'] ?? []) as $d) { $byId[trim((string) ($d['id'] ?? ''), 'C ')] = $d; }
    foreach ($cands as $i => $c) {
        $d = $byId[$c['id']] ?? $byId[(string) ($i + 1)] ?? null;
        $m = $d ? (in_array($d['match'] ?? '', ['same', 'similar'], true) ? $d['match'] : '')
                : ($c['sim'] >= 85 ? 'similar' : '');   // no AI verdict for it → fall back to near-identical titles
        if ($m === '') { continue; }
        $dup['matches'][] = ['id' => $c['id'], 'title' => $c['title'], 'url' => $c['url'], 'image' => $c['image'], 'price' => $c['price'],
                             'favorites' => $c['favorites'], 'match' => $m, 'note' => (string) ($d['note'] ?? 'Title is almost identical.')];
    }
    usort($dup['matches'], fn($a, $b) => ($a['match'] === 'same' ? 0 : 1) <=> ($b['match'] === 'same' ? 0 : 1));
    $same = count(array_filter($dup['matches'], fn($m) => $m['match'] === 'same'));

    $ip     = array_values(array_filter((array) ($ai['ip'] ?? []), fn($x) => is_array($x) && !empty($x['term'])));
    $issues = array_values(array_filter((array) ($ai['issues'] ?? []), fn($x) => is_array($x) && !empty($x['text'])));
    if ($same >= 1) {
        $issues[] = ['severity' => $same >= 3 ? 'red' : 'amber', 'policy' => 'Originality / Creativity Standards', 'where' => 'photos',
            'match' => $same . ' other shop' . ($same > 1 ? 's' : ''),
            'text' => "The same product is already listed by {$same} other Etsy shop" . ($same > 1 ? 's' : '') . '. Identical items across shops usually mean a mass-produced or supplier item. Etsy can remove these, and the original designer can file an IP report.',
            'fix' => 'Only keep it if you made or designed it yourself. Use your own photos and set “Who made it” honestly, with any production partner disclosed.'];
    }

    $red   = count(array_filter($ip, fn($x) => ($x['severity'] ?? '') === 'red')) + count(array_filter($issues, fn($x) => ($x['severity'] ?? '') === 'red'));
    $amber = count($ip) + count($issues) - $red;
    $verdict = $red ? 'unsafe' : ($amber ? 'caution' : 'safe');
    if ($verdict === 'safe' && ($ai['verdict'] ?? '') === 'caution') { $verdict = 'caution'; }
    $score = max(0, min(100, (int) ($ai['risk_score'] ?? 0)));
    $score = $verdict === 'unsafe' ? max($score, 70) : ($verdict === 'caution' ? min(max($score, 35), 69) : min($score, 30));

    if ($authUser) { els_history_add($authUser['email'], $authUser['name'] ?? '', 'scan', 'listing ' . $id); }

    echo json_encode([
        'ok'             => true,
        'listing'        => array_diff_key($listing, ['pasted' => 1]),
        'verdict'        => $verdict,
        'risk_score'     => $score,
        'summary'        => (string) ($ai['summary'] ?? ''),
        'ip'             => $ip,
        'issues'         => $issues,
        'checklist'      => array_values(array_filter((array) ($ai['checklist'] ?? []), 'is_array')),
        'photo_findings' => $photoCount ? (string) ($ai['photo_findings'] ?? '') : 'Photos not checked',
        'originality'    => $ai['originality'] ?? null,
        'duplicates'     => $dup,
        'notes'          => $notes,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    echo json_encode(['error' => $e->getMessage()]);
}

/* ------------------------------------------------------------------------------------------------ */

function scan_policy(): string { return <<<'SYS'
You are a senior Etsy Trust & Safety reviewer and IP specialist. First apply Etsy's rulebook below, then
judge ONE listing (its text AND its photos). The seller wants to know honestly whether keeping it is safe.

ETSY RULEBOOK
1. Intellectual Property Policy. A listing infringes when it uses someone else's:
   - Trademarks: brand / product / team / band / franchise names and logos, in the title, TAGS, materials,
     description or photos (e.g. Stanley, Disney, Marvel, Nike, LV, Chanel, Barbie, Taylor Swift, NFL/NBA teams,
     Harry Potter, Pokémon, Hello Kitty, Bluey, Starbucks, Yeti, Cricut). Brand names used as SEARCH TAGS to pull
     traffic are a top removal reason. "Compatible with <brand>" is only acceptable for genuine accessories and
     still amber. A protected product shape / trade dress counts too.
   - Copyright: characters, artwork, illustrations, photos, movie/TV quotes, song lyrics, book text, fonts sold
     as files, designs copied from another seller.
   - Right of publicity: celebrity names, faces, signatures.
   - "Inspired by", "dupe", "replica", "fan art", "unofficial", "not affiliated" — disclaimers do NOT make it OK.
   Generic words that happen to be brands (e.g. "apple" the fruit) are fine — judge the context.
2. Prohibited Items: alcohol, tobacco, vapes, drugs & paraphernalia, CBD/THC/kratom, medical drugs, medical or
   health claims (cures/treats/heals/prevents, FDA approved, clinically proven), endangered-animal products,
   human remains, weapons & parts, hazardous / recalled items, infant teething jewellery and unsafe infant sleep
   products, hate items, violent content, pornography (adult items must be marked mature), illegal items.
3. Creativity Standards (who_made). Allowed: made by the seller, designed by the seller (production partner
   must be disclosed), handpicked vintage (20+ years), or craft supplies. NOT allowed: reselling factory /
   dropshipped / print-on-demand-without-own-design items as handmade. Mismatch signals: who_made "i_did" but
   supplier-style stock photos, the same photo used by other shops, "wholesale", AliExpress/Temu wording,
   no production partner for a printed/engraved item. AI-generated designs must be disclosed.
4. Photos & accuracy: photos must show the real item and be the seller's own — reusing another shop's or a
   supplier's photo is both a misrepresentation and a copyright problem. No misleading claims.
5. Fees & Payments / off-Etsy: no emails, phone numbers, external links, social handles, WhatsApp, PayPal/
   Venmo/CashApp, "order on my website". No giveaways or raffles.
6. Search manipulation: keyword stuffing, repeated words, tags unrelated to the item, other brands in tags.
7. Product safety & labelling: children's products (US CPSIA tracking label, small parts, age grading),
   cosmetics/skin claims, candles & electrical items, EU/UK GPSR details for those markets.

JUDGING
- Severity "red" = clear violation: removal, IP strike or shop suspension risk. "amber" = risky, should fix.
- Quote the exact offending words in "match"/"term". Never invent problems that are not in the text or photos.
- A trademark in the title or tags of an item not made by that brand is red.
- verdict: "unsafe" if anything is red, "caution" if only amber, "safe" if nothing. risk_score 0-100 to match.
- Write for a non-lawyer seller: short, direct, practical fixes.
SYS;
}

function scan_client(array $config, string $provider): object {
    if ($provider === 'gemini') {
        $key = trim($config['gemini_api_key'] ?? '');
        if ($key === '' || stripos($key, 'PASTE') !== false) { throw new RuntimeException('Add your free Gemini API key in config.php (aistudio.google.com).'); }
        return new Gemini($key, $config['gemini_model'] ?? 'gemini-2.5-flash', 120, OpenRouter::fallbackFromConfig($config));
    }
    if ($provider === 'openrouter') {
        $key = trim($config['openrouter_api_key'] ?? '');
        if ($key === '' || stripos($key, 'PASTE') !== false) { throw new RuntimeException('Add your OpenRouter API key in config.php.'); }
        return new OpenRouter($key, $config['openrouter_model'] ?? 'google/gemini-2.0-flash-exp:free', 120);
    }
    $key = trim($config['anthropic_api_key'] ?? '');
    if ($key === '' || stripos($key, 'REPLACE') !== false || !str_starts_with($key, 'sk-ant-')) { throw new RuntimeException('Add your Anthropic API key in config.php.'); }
    return new Anthropic($key, $config['anthropic_model'] ?? 'claude-opus-4-8');
}

function scan_schema(): array {
    $s = fn() => ['type' => 'string'];
    $o = fn(array $p) => ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($p), 'properties' => $p];
    return $o([
        'verdict'        => ['type' => 'string', 'enum' => ['safe', 'caution', 'unsafe']],
        'risk_score'     => ['type' => 'integer'],
        'summary'        => $s(),
        'ip'             => ['type' => 'array', 'items' => $o(['term' => $s(), 'owner' => $s(), 'kind' => $s(), 'where' => $s(),
                             'severity' => ['type' => 'string', 'enum' => ['red', 'amber']], 'text' => $s(), 'fix' => $s()])],
        'issues'         => ['type' => 'array', 'items' => $o(['severity' => ['type' => 'string', 'enum' => ['red', 'amber']], 'policy' => $s(),
                             'where' => $s(), 'match' => $s(), 'text' => $s(), 'fix' => $s()])],
        'photo_findings' => $s(),
        'duplicates'     => ['type' => 'array', 'items' => $o(['id' => $s(), 'match' => ['type' => 'string', 'enum' => ['same', 'similar', 'different']], 'note' => $s()])],
        'originality'    => $o(['risk' => ['type' => 'string', 'enum' => ['low', 'medium', 'high']], 'text' => $s()]),
        'checklist'      => ['type' => 'array', 'items' => $o(['rule' => $s(), 'status' => ['type' => 'string', 'enum' => ['pass', 'warn', 'fail']], 'note' => $s()])],
    ]);
}

/** Etsy API listing → scanner shape. */
function scan_norm(array $l): array {
    $imgs = [];
    foreach (array_slice((array) ($l['images'] ?? []), 0, 6) as $im) {
        $imgs[] = ['thumb' => (string) ($im['url_170x135'] ?? ''), 'large' => (string) ($im['url_570xN'] ?? $im['url_fullxfull'] ?? '')];
    }
    return [
        'id'                  => (string) ($l['listing_id'] ?? ''),
        'title'               => html_entity_decode((string) ($l['title'] ?? ''), ENT_QUOTES, 'UTF-8'),
        'description'         => html_entity_decode((string) ($l['description'] ?? ''), ENT_QUOTES, 'UTF-8'),
        'tags'                => array_values((array) ($l['tags'] ?? [])),
        'materials'           => array_values((array) ($l['materials'] ?? [])),
        'who_made'            => (string) ($l['who_made'] ?? ''),
        'when_made'           => (string) ($l['when_made'] ?? ''),
        'is_supply'           => (bool) ($l['is_supply'] ?? false),
        'production_partners' => count((array) ($l['production_partners'] ?? [])),
        'url'                 => (string) ($l['url'] ?? ''),
        'images'              => $imgs,
        'price'               => scan_price($l['price'] ?? []),
        'shop'                => (string) ($l['shop']['shop_name'] ?? ''),
        'shop_id'             => (int) ($l['shop_id'] ?? 0),
        'favorites'           => (int) ($l['num_favorers'] ?? 0),
        'views'               => (int) ($l['views'] ?? 0),
    ];
}

function scan_price($p): string {
    return is_array($p) && isset($p['amount'], $p['divisor']) && $p['divisor']
        ? number_format($p['amount'] / $p['divisor'], 2) . ' ' . ($p['currency_code'] ?? '') : '';
}

/** 1-2 Etsy search phrases from a title: its first segment, minus filler words. */
function scan_queries(string $title): array {
    $stop = array_flip(['a','an','the','and','or','for','with','of','to','in','on','by','gift','gifts','her','him','his','mom','dad',
        'personalized','personalised','custom','unique','handmade','best','new','set','your','you','my','birthday','christmas','idea','ideas','perfect']);
    $seg = preg_split('~\s*[|,–—:/•]\s*|\s+-\s+~u', $title)[0] ?? $title;
    $all = preg_split('~[^\p{L}\p{N}\']+~u', mb_strtolower($title), -1, PREG_SPLIT_NO_EMPTY);
    $words = array_values(array_filter(preg_split('~[^\p{L}\p{N}\']+~u', mb_strtolower($seg), -1, PREG_SPLIT_NO_EMPTY), fn($w) => !isset($stop[$w]) && mb_strlen($w) > 1));
    if (count($words) < 3) { $words = array_values(array_unique(array_filter($all, fn($w) => !isset($stop[$w]) && mb_strlen($w) > 1))); }
    $q1 = implode(' ', array_slice($words, 0, 6));
    $q2 = implode(' ', array_slice($words, 0, 3));
    return array_values(array_unique(array_filter([$q1, $q2])));
}

/** Title similarity 0-100 (word overlap). */
function scan_sim(string $a, string $b): int {
    $w = fn($s) => array_unique(array_filter(preg_split('~[^\p{L}\p{N}]+~u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY), fn($x) => mb_strlen($x) > 2));
    $x = $w($a); $y = $w($b);
    if (!$x || !$y) { return 0; }
    return (int) round(100 * count(array_intersect($x, $y)) / min(count($x), count($y)));
}

/** Download images in parallel → [url => inline_data part]. Only Etsy's image CDN. */
function scan_download(array $urls): array {
    $urls = array_values(array_unique(array_filter($urls, fn($u) => preg_match('~^https://i\.etsystatic\.com/~', (string) $u))));
    $mh = curl_multi_init(); $hs = []; $out = [];
    foreach ($urls as $u) {
        $ch = curl_init($u);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_FOLLOWLOCATION => true]);
        scan_ssl($ch);
        curl_multi_add_handle($mh, $ch); $hs[$u] = $ch;
    }
    do { $st = curl_multi_exec($mh, $run); if ($run) { curl_multi_select($mh, 1.0); } } while ($run && $st === CURLM_OK);
    foreach ($hs as $u => $ch) {
        $body = curl_multi_getcontent($ch);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        if ((int) curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200 && $body && strlen($body) < 4000000) {
            $mime = preg_match('~image/(jpeg|png|webp|gif)~', $type, $m) ? 'image/' . $m[1] : 'image/jpeg';
            $out[$u] = ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode($body)]];
        }
        curl_multi_remove_handle($mh, $ch); curl_close($ch);
    }
    curl_multi_close($mh);
    return $out;
}

function scan_ssl($ch): void {
    foreach ([ini_get('curl.cainfo'), __DIR__ . '/lib/cacert.pem', 'C:/xampp/php/extras/ssl/cacert.pem', 'C:/xampp/apache/bin/curl-ca-bundle.crt'] as $c) {
        if ($c && is_file($c)) { curl_setopt($ch, CURLOPT_CAINFO, $c); return; }
    }
    if (PHP_OS_FAMILY === 'Windows') { curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0); }
}

/** GET an Etsy Open API v3 endpoint. */
function scan_etsy(string $key, string $path): array {
    $ch = curl_init('https://openapi.etsy.com/v3' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['x-api-key: ' . $key, 'Accept: application/json']]);
    scan_ssl($ch);
    $body = curl_exec($ch); $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($body === false) { throw new RuntimeException('could not reach Etsy (' . $err . ')'); }
    $j = json_decode((string) $body, true);
    if ($status === 404) { throw new RuntimeException('listing not found (deleted, private or a wrong link)'); }
    if ($status === 401 || $status === 403) { throw new RuntimeException('the Etsy API key was rejected'); }
    if ($status === 429) { throw new RuntimeException('rate limit hit — try again in a minute'); }
    if ($status < 200 || $status >= 300) { throw new RuntimeException('error ' . $status . ' ' . ($j['error'] ?? '')); }
    return is_array($j) ? $j : [];
}

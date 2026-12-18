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

    if (($in['action'] ?? '') === 'create') {   // photo(s) → one complete, safe, SEO-optimized listing
        $out = scan_create(scan_client($config, $provider), $in, $provider, $etsyKey);
        if ($authUser) { els_history_add($authUser['email'], $authUser['name'] ?? '', 'create', mb_substr($out['title'] ?? '', 0, 80)); }
        echo json_encode(['ok' => true, 'create' => $out], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (($in['action'] ?? '') === 'advisor') {   // store screenshot(s) → what to list next, from live Etsy demand data
        $out = scan_advisor(scan_client($config, $provider), $in, $provider, $etsyKey);
        if ($authUser) { els_history_add($authUser['email'], $authUser['name'] ?? '', 'advisor', mb_substr($out['store']['niche'] ?? '', 0, 80)); }
        echo json_encode(['ok' => true, 'advisor' => $out], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (($in['action'] ?? '') === 'audit') {   // step 2b: the "audit agent" — every tag, the description, category, each photo + alt text
        echo json_encode(['ok' => true, 'audit' => scan_audit(scan_client($config, $provider), $in, $provider)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (($in['action'] ?? '') === 'fix') {   // step 2: the "fix agent" — runs after a scan, on its findings
        echo json_encode(['ok' => true, 'fix' => scan_fix(scan_client($config, $provider), $in, $provider)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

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
        $listing['category'] = scan_category_path($etsyKey, (int) ($raw['taxonomy_id'] ?? 0));
        if (($raw['state'] ?? 'active') !== 'active') { $notes[] = 'This listing is “' . $raw['state'] . '” on Etsy (not active).'; }
    } else {
        $title = ucwords(trim(str_replace(['-', '_', '+'], ' ', urldecode($lm[2] ?? ''))));
        if ($title === '' && $pasted === '') {
            throw new RuntimeException('Couldn’t read this listing from Etsy. Paste the listing’s title, tags and description in the box below and scan again.');
        }
        $listing = ['id' => $id, 'title' => $title, 'description' => '', 'tags' => [], 'materials' => [], 'who_made' => '', 'when_made' => '',
                    'is_supply' => false, 'production_partners' => 0, 'url' => 'https://www.etsy.com/listing/' . $id, 'images' => [], 'category' => '',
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

    $ai = scan_ask($client, scan_policy(), $user, ['max_tokens' => 7000, 'json_schema' => scan_schema(), 'parts' => $parts],
                   fn($j) => isset($j['verdict']) || isset($j['checklist']), 'scan');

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

/** The fix agent: rewrites the listing so every finding is gone, then the result is verified here. */
function scan_fix(object $client, array $in, string $provider): array {
    $L = (array) ($in['listing'] ?? []);
    $F = (array) ($in['findings'] ?? []);
    if (trim((string) ($L['title'] ?? '')) === '') { throw new RuntimeException('Scan a listing first.'); }
    $str = fn($v, $n = 300) => mb_substr(trim((string) $v), 0, $n);
    $listing = [
        'title' => $str($L['title'] ?? '', 200), 'tags' => array_slice(array_map($str, (array) ($L['tags'] ?? [])), 0, 13),
        'materials' => array_slice(array_map($str, (array) ($L['materials'] ?? [])), 0, 13),
        'who_made' => $str($L['who_made'] ?? '', 30), 'production_partners' => (int) ($L['production_partners'] ?? 0),
        'price' => $str($L['price'] ?? '', 30), 'description' => $str($L['description'] ?? '', 4000),
        'etsy_form_settings' => is_array($L['settings'] ?? null) ? array_slice($L['settings'], 0, 25) : 'unknown (not read from Etsy)',
    ];
    $pick = fn(array $rows, array $keys) => array_map(fn($r) => array_intersect_key((array) $r, array_flip($keys)), array_slice($rows, 0, 15));
    $findings = [
        'verdict'           => $str($F['verdict'] ?? '', 10),
        'ip'                => $pick((array) ($F['ip'] ?? []), ['term', 'owner', 'kind', 'where', 'severity', 'text']),
        'issues'            => $pick((array) ($F['issues'] ?? []), ['severity', 'policy', 'where', 'match', 'text']),
        'photo_findings'    => $str($F['photo_findings'] ?? '', 400),
        'same_product_in_other_shops' => (int) ($F['same'] ?? 0),
        'close_matches'     => (int) ($F['close'] ?? 0),
    ];

    // terms that must not survive the rewrite
    $banned = [];
    foreach ($findings['ip'] as $x) { $banned[] = (string) ($x['term'] ?? ''); }
    foreach ($findings['issues'] as $x) {
        if (preg_match('~intellectual|trademark|copyright|fees|off-etsy|payment|prohibited|medical~i', (string) ($x['policy'] ?? ''))) { $banned[] = (string) ($x['match'] ?? ''); }
    }
    $banned = array_values(array_unique(array_filter(array_map('trim', $banned), fn($t) => $t !== '' && mb_strlen($t) <= 60 && str_word_count($t) <= 5)));

    $system = <<<'SYS'
You are the best Etsy listing fixer: a former Etsy Trust & Safety reviewer who is also a top Etsy SEO copywriter.
You get a listing plus the problems a compliance scan found. Produce the SAFE, IMPROVED version the seller can paste
straight into Etsy, plus a clear action plan. Rules:
- Remove EVERY flagged trademark, brand, character, celebrity, copyrighted phrase, off-Etsy link/contact, medical
  claim and banned word — from the title, tags, materials AND description. Do not hint at them either (no "S-tanley",
  "inspired by", "dupe", "compatible with" in title/tags). Use generic buyer words instead (e.g. "Stanley cup" →
  "40oz insulated tumbler with handle").
- Never add any other brand name. Keep every true fact the seller gave (sizes, colours, personalisation steps, care,
  processing/shipping notes). Never invent facts, certifications or materials.
- SEO — do the keyword research FIRST, then build the title and tags from it:
  * seo.primary_keyword: the 2-4 word phrase most buyers would type to find exactly this item (no brand).
  * seo.keywords: 8-12 long-tail buyer search phrases for this item, each a different angle — item type,
    material, style/aesthetic, colour, occasion, recipient, use/room, size/set. Real phrasing buyers type.
- Title (Etsy's own guidance): 14 WORDS OR FEWER (count them), about 60-120 characters, Title Case, US spelling only
  (never mix "Personalized" with "Customised" — UK spellings go in the tags). Easy to understand and clearly says
  what the item is: first a clear descriptive name containing the primary_keyword within the first 40 characters
  (material + item + key detail, e.g. "Polymer Clay Otter Paintbrush Rest Set of 3"), then at most 1-2 short phrases
  (use, recipient or occasion), separated by commas. Not a keyword list. No word more than twice, no ALL CAPS,
  no emoji, no brand.
- Tags (Etsy SEO): give 16 candidate tags, best first (the 13 best valid ones are used). Each 2-4 words and HARD max 20 characters (count them) — aim for 14-20 characters to use the space.
  Include the primary_keyword and the best keywords; every tag a DIFFERENT search (no near-duplicates such as
  singular/plural or the same words reordered). Mix: item type, material, style, occasion, recipient, use, colour.
  Lowercase, no brand names, nothing irrelevant, no single words. Each tag must be a phrase a real shopper would
  type, in natural word order, and factually true (never a wrong material, e.g. not "pottery" for polymer clay).
- USA + UK reach: the title uses US English (personalized, color, mom, jewelry) — the US is Etsy's largest
  market. Where a key word differs in the UK (personalised, colour/watercolour, mum, jewellery, favourite, grey,
  organiser, centre, nappy, trousers, holiday/vacation…), put 1-3 of the UK forms in the TAGS so UK buyers'
  searches match too, and list them in seo.uk_variants. Only if no key word differs, uk_variants is [].
- Description: first 160 characters say what it is and who it's for; short scannable sections; keep the seller's
  personalisation instructions; add a one-line production partner disclosure if the item is designed by the seller
  but printed/engraved/made by someone else. No external links, emails, phone numbers or social handles.
- who_made: recommend the honest Etsy "Who made it" setting from the evidence.
- decision: "keep" (already fine, only polish), "keep_after_fix" (safe once these changes are made), or "remove"
  (rewording cannot fix it: the design itself is someone's IP, a counterfeit, a prohibited item, or a resold factory
  item the seller didn't make or design). Be honest — if it must go, say so and say what to sell instead.
- steps: the concrete actions in order, most important first. priority "must" = needed to be safe, "should" =
  strongly recommended, "nice" = sales/SEO improvement. Each step one short imperative sentence + why.
- fill_in: go through the Etsy listing form fields that protect a seller from violations and takedowns, using
  etsy_form_settings to see what is set: Who made it / What is it / When was it made; Production partner; Category &
  attributes; Materials; Personalisation (on + instructions); Item weight & dimensions; Processing time; Return policy;
  Shipping profile; EU/UK GPSR (manufacturer, responsible person, safety warnings, needed to sell to EU/UK buyers);
  Mature content flag (if adult); AI-generated / digital-file disclosure (if relevant); Photos (5+ of the real item) and
  video; Children's product details (US CPSIA tracking label, age grading) if it is for kids. For each give status
  "missing" | "wrong" | "ok" | "check" (when the setting is unknown or null — never call those "missing"), exactly what to select or type in "set_to",
  and why it protects them. Put missing/wrong first. Only include fields that apply to this product.
- protect: 4-7 short habits that keep this listing and shop safe going forward (e.g. keep design files/sketches and
  supplier invoices as proof, use only your own photos, how to respond to an IP report or counter-notice, re-check
  before seasonal relists).
- Plain, friendly English for a non-lawyer seller.
SYS;

    $user = "LISTING:\n" . json_encode($listing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
          . "\n\nSCAN FINDINGS:\n" . json_encode($findings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
          . ($banned ? "\n\nWORDS THAT MUST NOT APPEAR ANYWHERE IN YOUR OUTPUT LISTING: " . implode(' | ', $banned) : '')
          . "\n\nReturn ONLY this JSON:\n"
          . '{"decision":"keep|keep_after_fix|remove","decision_reason":string,"headline":string (one sentence: what to do),'
          . '"steps":[{"priority":"must|should|nice","action":string,"why":string}],'
          . '"seo":{"primary_keyword":string,"keywords":[string],"uk_variants":[string (UK-spelling tag phrases, HARD max 20 chars each)]},'
          . '"title":string,"tags":[16 strings, best first],"materials":[string],"description":string,"changes":[string (what you changed and why, short)],'
          . '"who_made":{"value":"i_did|someone_else|collective","advice":string},"photos":[string (photo advice)],'
          . '"fill_in":[{"field":string (as named in Etsy\'s listing form),"status":"missing|wrong|ok|check","set_to":string,"why":string}],"protect":[string],'
          . '"sell_instead":string (only if decision is remove, else "")}';
    if ($provider !== 'anthropic') { $user .= "\n\nReturn ONLY the raw JSON, no code fences."; }

    $s = fn() => ['type' => 'string'];
    $o = fn(array $p) => ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($p), 'properties' => $p];
    $schema = $o([
        'decision' => ['type' => 'string', 'enum' => ['keep', 'keep_after_fix', 'remove']], 'decision_reason' => $s(), 'headline' => $s(),
        'steps' => ['type' => 'array', 'items' => $o(['priority' => ['type' => 'string', 'enum' => ['must', 'should', 'nice']], 'action' => $s(), 'why' => $s()])],
        'seo' => $o(['primary_keyword' => $s(), 'keywords' => ['type' => 'array', 'items' => $s()], 'uk_variants' => ['type' => 'array', 'items' => $s()]]),
        'title' => $s(), 'tags' => ['type' => 'array', 'items' => $s()], 'materials' => ['type' => 'array', 'items' => $s()],
        'description' => $s(), 'changes' => ['type' => 'array', 'items' => $s()],
        'who_made' => $o(['value' => $s(), 'advice' => $s()]), 'photos' => ['type' => 'array', 'items' => $s()], 'sell_instead' => $s(),
        'fill_in' => ['type' => 'array', 'items' => $o(['field' => $s(), 'status' => ['type' => 'string', 'enum' => ['missing', 'wrong', 'ok', 'check']], 'set_to' => $s(), 'why' => $s()])],
        'protect' => ['type' => 'array', 'items' => $s()],
    ]);
    $fx = scan_ask($client, $system, $user, ['max_tokens' => 9000, 'json_schema' => $schema], fn($j) => !empty($j['title']) && is_string($j['title']), 'fix');
    foreach (['steps', 'tags', 'materials', 'changes', 'photos', 'fill_in', 'protect'] as $k) { $fx[$k] = array_values(array_filter((array) ($fx[$k] ?? []))); }
    $fx['decision'] = in_array($fx['decision'] ?? '', ['keep', 'keep_after_fix', 'remove'], true) ? $fx['decision'] : 'keep_after_fix';
    $fx['who_made'] = is_array($fx['who_made'] ?? null) ? $fx['who_made'] : ['value' => '', 'advice' => ''];

    return scan_polish($fx, $banned);
}

/** Shared clean-up + Etsy rules for a written listing (fix agent and photo creator): removes flagged terms and
 * off-Etsy contact, Title Case, 140 chars, 13 valid tags without near-duplicates, UK-spelling tags guaranteed. */
function scan_polish(array $fx, array $banned): array {
    // ---- verify: nothing flagged may survive, and Etsy's limits must hold ----
    $removed = [];
    $re = fn($t) => '~(?<![\p{L}\p{N}])' . preg_quote($t, '~') . '(?![\p{L}\p{N}])~iu';
    $scrub = function (string $s) use ($banned, $re, &$removed): string {
        foreach ($banned as $t) { if (preg_match($re($t), $s)) { $removed[] = $t; $s = preg_replace($re($t), '', $s); } }
        $s = preg_replace('~\b(?:https?://|www\.)(?![\w.-]*etsy\.com)\S+~i', '', $s);
        $s = preg_replace('~[\w.%+-]+@[\w.-]+\.[a-z]{2,}~i', '', $s);
        return $s;
    };
    $tidy = fn(string $s) => trim(preg_replace(['~[ \t]{2,}~', '~\s+([,.!?|])~', '~([,|])\s*(?=[,|])~', '~^[\s,|–-]+|[\s,|–-]+$~u'], [' ', '$1', '', ''], $s));
    $title = $tidy(preg_replace('~\s*[|•·]\s*~u', ', ', $scrub((string) $fx['title'])));   // "A | B" → "A, B"
    $title = preg_replace(['~,(?=\S)~u', '~(,\s*){2,}~u'], [', ', ', '], $title);
    // Title Case (keeps small words lower, keeps words that already have capitals such as "UK" or "iPhone")
    $small = ['a', 'an', 'and', 'as', 'at', 'for', 'in', 'of', 'on', 'or', 'the', 'to', 'with', 'by'];
    $first = true;
    $title = preg_replace_callback('~[\p{L}][\p{L}\'’]*~u', function ($m) use ($small, &$first) {
        $w = $m[0];
        $out = ($w !== mb_strtolower($w)) ? $w : ((in_array($w, $small, true) && !$first) ? $w : mb_strtoupper(mb_substr($w, 0, 1)) . mb_substr($w, 1));
        $first = false; return $out;
    }, $title);
    // no word 3×: drop later comma-phrases that would repeat a word a third time (keyword stuffing)
    $segs = preg_split('~\s*,\s*~u', $title); $cnt = []; $keep = [];
    foreach ($segs as $i => $sg) {
        $ws = array_filter(preg_split('~[^\p{L}]+~u', mb_strtolower($sg)), fn($w) => mb_strlen($w) > 3);
        $tmp = $cnt; foreach ($ws as $w) { $tmp[$w] = ($tmp[$w] ?? 0) + 1; }
        if ($i > 0 && array_filter($tmp, fn($x) => $x > 2)) { continue; }
        $cnt = $tmp; $keep[] = $sg;
    }
    // one spelling in the title (US, Etsy's biggest market; UK spellings go in tags) and Etsy's 14 words or fewer
    $title = scan_title_fit(implode(', ', array_map('scan_title_us', $keep)));
    if (mb_strlen($title) > 140) { $title = rtrim(mb_substr($title, 0, 140 - 1)); $title = preg_replace('~\s+\S*$~u', '', $title) ?: $title; }
    // tags: clean, ≤20 chars, multi-word, no near-duplicates (plural / reordered words); top up from the keyword research
    $sig = function (string $t): string {   // "gifts for her" == "gift for her"; word order ignored
        $one = fn($x) => mb_strlen($x) < 4 || str_ends_with($x, 'ss') ? $x
            : (str_ends_with($x, 'ies') ? mb_substr($x, 0, -3) . 'y'
            : (preg_match('~(s|x|ch|sh)es$~u', $x) ? mb_substr($x, 0, -2)
            : (str_ends_with($x, 's') ? mb_substr($x, 0, -1) : $x)));
        $w = array_map($one, preg_split('~\s+~u', $t, -1, PREG_SPLIT_NO_EMPTY));
        sort($w); return implode(' ', $w);
    };
    $tags = []; $sigs = [];
    $seo = is_array($fx['seo'] ?? null) ? $fx['seo'] : [];
    $pool = array_merge((array) ($fx['tags'] ?? []), [(string) ($seo['primary_keyword'] ?? '')], (array) ($seo['keywords'] ?? []), (array) ($seo['uk_variants'] ?? []));
    foreach ($pool as $i => $t) {
        $t = trim(preg_replace('~\s+~u', ' ', mb_strtolower((string) $t)));
        if ($t === '') { continue; }
        if ($t !== $tidy($scrub($t))) { $removed[] = $t; continue; }
        if (mb_strlen($t) > 20 || !str_contains($t, ' ') || isset($sigs[$sig($t)])) { continue; }
        if (count($tags) >= 13) { break; }
        $tags[] = $t; $sigs[$sig($t)] = 1;
    }
    // make sure 1-2 UK-spelling tags are really in the 13 (UK buyers), replacing the last tags if needed.
    // The model's uk_variants come first; UK forms of our own US-spelled tags/keywords are made here as a fallback.
    $us2uk = scan_us2uk();
    $toUk = function (string $t) use ($us2uk): string {
        return preg_replace_callback('~[a-z]+~', fn($m) => $us2uk[$m[0]] ?? $m[0], mb_strtolower($t));
    };
    // best UK tags = the UK form of a tag we already chose (same search, UK spelling); then the primary keyword /
    // keywords; the model's own uk_variants last. Up to 2 when they mirror our tags, otherwise just 1.
    $fromTags = [];
    foreach ($tags as $t) { $u = $toUk($t); if ($u !== $t) { $fromTags[] = $u; } }
    $fromKw = [];
    foreach (array_merge([(string) ($seo['primary_keyword'] ?? '')], (array) ($seo['keywords'] ?? [])) as $t) {
        $u = $toUk((string) $t); if ($u !== mb_strtolower((string) $t)) { $fromKw[] = $u; }
    }
    $clean = fn(array $a) => array_values(array_unique(array_filter(array_map(fn($u) => trim(mb_strtolower((string) $u)), $a),
                              fn($u) => $u !== '' && mb_strlen($u) <= 20 && str_contains($u, ' ') && scan_uk_status($u)['uk'])));   // must really use a UK spelling
    $fromTags = $clean($fromTags);
    $seo['uk_variants'] = $clean(array_merge($fromTags, $fromKw, (array) ($seo['uk_variants'] ?? [])));
    $ukIn = 0;
    foreach (array_slice($seo['uk_variants'], 0, $fromTags ? 2 : 1) as $u) {
        $u = trim(preg_replace('~\s+~u', ' ', mb_strtolower((string) $u)));
        if ($u === '' || mb_strlen($u) > 20 || !str_contains($u, ' ') || $u !== $tidy($scrub($u))) { continue; }
        if (in_array($u, $tags, true)) { $ukIn++; continue; }
        if (isset($sigs[$sig($u)])) { continue; }
        if (count($tags) < 13) { $tags[] = $u; }
        else {
            $pk = mb_strtolower((string) ($seo['primary_keyword'] ?? ''));
            for ($k = count($tags) - 1 - $ukIn; $k > 0; $k--) { if ($tags[$k] !== $pk) { $tags[$k] = $u; break; } }
        }
        $sigs[$sig($u)] = 1; $ukIn++;
    }
    $fx['seo'] = ['primary_keyword' => $tidy($scrub((string) ($seo['primary_keyword'] ?? ''))),
                  'keywords' => array_values(array_filter(array_map(fn($k) => $tidy($scrub((string) $k)), (array) ($seo['keywords'] ?? [])))),
                  'uk_variants' => array_values(array_filter(array_map(fn($k) => $tidy($scrub((string) $k)), (array) ($seo['uk_variants'] ?? []))))];
    $desc = trim(preg_replace("~\n{3,}~", "\n\n", preg_replace('~[ \t]{2,}~', ' ', $scrub((string) ($fx['description'] ?? '')))));
    $mats = array_values(array_filter(array_map(fn($m) => $tidy($scrub((string) $m)), (array) ($fx['materials'] ?? []))));

    // very short title (< 8 words): add ONE or two researched phrases with new words — never past 14 words / 120 chars
    if (scan_title_words($title) < 8) {
        $words = fn(string $s) => preg_split('~[^\p{L}\p{N}]+~u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY);
        foreach (array_merge((array) ($seo['keywords'] ?? []), $tags) as $k) {
            $k = scan_title_us($tidy($scrub((string) $k)));
            if (scan_title_words($title) >= 8) { break; }
            if ($k === '') { continue; }
            $stem = fn($w) => mb_strlen($w) > 3 ? preg_replace('~(?<!s)s$~u', '', $w) : $w;   // figurine = figurines
            $have = array_count_values(array_map($stem, $words($title)));
            $sig  = array_values(array_filter($words($k), fn($w) => mb_strlen($w) > 2 && !in_array($w, $small, true)));
            $new  = array_filter($sig, fn($w) => empty($have[$stem($w)]));
            if (!$new || count($new) * 2 < count($sig) || array_filter($sig, fn($w) => ($have[$stem($w)] ?? 0) >= 2)) { continue; }
            $add = implode(' ', array_map(fn($w) => in_array($w, $small, true) ? $w : mb_strtoupper(mb_substr($w, 0, 1)) . mb_substr($w, 1), preg_split('~\s+~u', $k)));
            if (mb_strlen($title) + 2 + mb_strlen($add) <= 120 && scan_title_words($title . ' ' . $add) <= 14) { $title .= ', ' . $add; }
        }
    }
    $fx['title'] = $title;
    $fx['tags'] = array_slice($tags, 0, 13);
    $fx['description'] = $desc;
    $fx['materials'] = array_slice($mats, 0, 13);
    $fx['verify'] = ['checked' => $banned, 'auto_removed' => array_values(array_unique($removed)), 'tag_count' => count($fx['tags']), 'title_length' => mb_strlen($title)];
    return $fx;
}

/** Lenient JSON from a model: strips fences / chatter, unwraps a [ {...} ] list. null if unusable. */
function scan_decode(string $raw): ?array {
    $raw = trim($raw);
    $raw = preg_replace('~^```[a-zA-Z]*\s*|\s*```$~', '', $raw);
    $j = json_decode($raw, true);
    if (!is_array($j)) {
        $a = strpos($raw, '{'); $b = strrpos($raw, '}');
        if ($a !== false && $b > $a) {
            $s = substr($raw, $a, $b - $a + 1);
            $j = json_decode($s, true);
            if (!is_array($j)) { $j = json_decode(preg_replace('~,\s*([}\]])~', '$1', $s), true); }   // trailing commas
        }
    }
    if (is_array($j) && array_is_list($j) && isset($j[0]) && is_array($j[0])) { $j = $j[0]; }
    return is_array($j) ? $j : null;
}

/** Ask the model for JSON; if the answer is unusable, ask once more before giving up. */
function scan_ask(object $client, string $system, string $user, array $opts, callable $ok, string $what): array {
    $last = '';
    for ($try = 0; $try < 2; $try++) {
        $raw = $client->message($system, $user, $opts);
        $j = scan_decode((string) $raw);
        if ($j !== null && $ok($j)) { return $j; }
        $last = mb_substr((string) $raw, 0, 300);
        error_log("scan.php {$what}: unusable model output (try " . ($try + 1) . "): " . $last);
    }
    throw new RuntimeException('The AI was busy and sent an incomplete answer. Please try again.');
}

/** Photo(s) → ONE complete listing that passes every check. A quality gate in code asks the model to correct
 *  anything that fails (title length, keyword position, 13 tags, UK tags, alt texts) once, before returning. */
function scan_create(object $client, array $in, string $provider, string $etsyKey): array {
    $images = [];
    foreach (array_slice((array) ($in['images'] ?? []), 0, 4) as $d) {
        if (is_string($d) && preg_match('~^data:(image/(?:jpeg|png|webp|gif));base64,([A-Za-z0-9+/=]+)$~', $d, $m) && strlen($m[2]) < 8000000) {
            $images[] = ['inline_data' => ['mime_type' => $m[1], 'data' => $m[2]]];
        }
    }
    if (!$images) { throw new RuntimeException('Add at least one product photo (JPG, PNG or WebP).'); }
    $notes = mb_substr(trim((string) ($in['notes'] ?? '')), 0, 1500);
    $n = count($images);
    $parts = [];
    foreach ($images as $i => $im) { $parts[] = ['text' => 'PHOTO ' . ($i + 1) . ':']; $parts[] = $im; }

    $system = <<<'SYS'
You are the best Etsy listing creator: an Etsy SEO expert for the US + UK markets AND a former Etsy Trust & Safety
reviewer. From the seller's photo(s) and notes, write ONE complete listing that is ready to publish — accurate,
policy-safe and built to rank. Get it right the first time.

ACCURACY
- Describe only what the photos show or the notes say. Never invent sizes, weights, materials, certifications or
  quantities. If a fact buyers need is unknown (exact size, weight, care), write a clear placeholder in square brackets
  in the description, e.g. "[Size: add height × width]", and list it in to_fill.
- Read any text, logo or character visible in the photos. Brand names seen on PROPS or in the background (paint
  tubes, phones, cups…) must never be named anywhere in the listing or alt text — describe them generically
  ("tubes of acrylic paint") and add them to safety.ip_flags with kind "prop" and fix "crop or retake the photo".

SAFETY (Etsy policies — apply the full ETSY RULEBOOK at the end)
- No trademarks/brands/characters/celebrities/copyrighted designs in the title, tags, description or alt text.
  If the PRODUCT itself shows a logo, character or brand design, list it in safety.ip_flags and set
  safety.status "unsafe" (or "caution" if it is only a small removable detail) with what to do.
- No medical claims, no off-Etsy contact, no prohibited items wording, no keyword stuffing.
- who_made: suggest the honest Etsy setting from the photos/notes (handmade-looking vs factory/supplier item).
- DESIGN OWNERSHIP: 3D-printed, laser-cut, resin-cast, embroidered-from-file, printed or engraved items are only
  allowed when the seller designed the file or holds a commercial licence. Downloaded models (Thingiverse,
  Printables, Cults3D, MakerWorld, Etsy STL shops) without a commercial licence = copyright violation. Popular
  articulated / "flexi" print-in-place animals are usually someone else's design. Unless the notes say the seller
  designed it or has a licence, that rule is "warn" with that exact fix. Print-on-demand / factory items need the
  production partner disclosed.
- policy: judge the finished listing + photos against EVERY rulebook section, one entry per rule, in this order:
  "Intellectual property", "Design ownership", "Prohibited items", "Creativity standards (who made)",
  "Photos & accuracy", "Off-Etsy contact & fees", "Search manipulation", "Product safety & labelling".
  status: "pass" (clearly fine), "warn" (seller must confirm or fix something), "fail" (violation). note = why, in
  one short sentence about THIS item; fix = what to do (empty when pass). Do not invent problems.

SEO (do keyword research FIRST, then write from it)
- seo.primary_keyword: the 2-4 word phrase most buyers would type for exactly this item. seo.keywords: 8-12 long-tail
  buyer phrases, each a different angle (item type, material, style, colour, occasion, recipient, use, size/set).
- Title (Etsy's own guidance): 14 WORDS OR FEWER (count them), about 60-120 characters, Title Case, US spelling only
  (never mix US and UK spellings in one title — UK spellings go in the tags). Easy to understand and clearly says
  what the item is: a descriptive name containing the primary_keyword within the first 40 characters (material +
  item + key detail), then at most 1-2 short phrases (use, recipient, occasion), separated by commas. Not a keyword
  list. No word more than twice, no ALL CAPS, no emoji, no brand.
- Tags: 16 candidates, best first (the best 13 valid are used). Each 2-4 words, HARD max 20 characters, lowercase,
  natural buyer phrasing, factually true, every tag a different search (no plural/reordered duplicates). Where a key
  word differs in UK English (personalised, colour, mum, jewellery, favourite, grey, organiser, centre…), add 1-3
  UK-spelling tags and list them in seo.uk_variants.
- Description: the first 160 characters contain the primary_keyword and say what it is and who it's for. Then short
  scannable sections with simple headings: what it is / details & materials / size / personalisation (only if
  relevant) / care / gift note. Plain, warm, specific. No links or contact info.
- Category: the most specific real Etsy category path ("Home & Living > … > …").
- alt_texts: one per photo, in order, 80-250 chars, for a blind shopper: the item first, then what is visible in THAT
  photo (colour, material, angle, scene, any printed text). Use the primary keyword naturally in photo 1. No "image of".
SYS;
    // the same Etsy rulebook the Listing Scanner uses
    $pol = scan_policy();
    $a = strpos($pol, 'ETSY RULEBOOK'); $b = strpos($pol, 'JUDGING');
    if ($a !== false && $b !== false) { $system .= "\n\n" . trim(substr($pol, $a, $b - $a)); }

    $user = "SELLER NOTES (facts the photos can't show — trust these): " . ($notes !== '' ? $notes : '(none)')
          . "\n\n{$n} photo(s) attached in order.\n\nReturn ONLY this JSON:\n"
          . '{"product":{"what":string,"materials":[string],"colors":[string],"visible_text":string},'
          . '"safety":{"status":"safe|caution|unsafe","ip_flags":[{"term":string,"kind":"trademark|copyright|character|celebrity|design|prop","fix":string}],"notes":[string]},'
          . '"seo":{"primary_keyword":string,"keywords":[string],"uk_variants":[string (max 20 chars)]},'
          . '"title":string,"tags":[16 strings, best first],"description":string,"materials":[string],'
          . '"category":string,"attributes":{"primary_color":string,"secondary_color":string,"occasion":string,"style":[string]},'
          . '"who_made":{"value":"i_did|someone_else|collective","why":string},"when_made":string,'
          . '"alt_texts":[' . $n . ' strings, one per photo in order],"to_fill":[string],'
          . '"policy":[{"rule":string,"status":"pass|warn|fail","note":string,"fix":string}]}';
    if ($provider !== 'anthropic') { $user .= "\n\nReturn ONLY the raw JSON, no code fences."; }

    $c = scan_ask($client, $system, $user, ['max_tokens' => 9000, 'parts' => $parts],
                  fn($j) => !empty($j['title']) && is_array($j['tags'] ?? null) && !empty($j['description']), 'create');

    $flags  = array_values(array_filter((array) ($c['safety']['ip_flags'] ?? []), fn($f) => is_array($f) && !empty($f['term'])));
    $banned = array_values(array_unique(array_filter(array_map(fn($f) => trim((string) $f['term']), $flags), fn($t) => $t !== '' && mb_strlen($t) <= 60)));
    $c = scan_polish($c, $banned);
    $c['alt_texts'] = scan_alts((array) ($c['alt_texts'] ?? []), $banned, $n);

    // ---- quality gate: anything that fails is sent back once, with the exact problems ----
    $fails = scan_gate($c, $n);
    $c['revised'] = false;
    if ($fails) {
        $fixUser = "This Etsy listing failed these checks:\n- " . implode("\n- ", $fails)
                 . "\n\nCURRENT:\n" . json_encode(['primary_keyword' => $c['seo']['primary_keyword'] ?? '', 'keywords' => $c['seo']['keywords'] ?? [],
                       'title' => $c['title'], 'tags' => $c['tags'], 'alt_texts' => $c['alt_texts'], 'product' => $c['product'] ?? []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                 . "\n\nFix ONLY what failed, keep everything else. Rules: title 14 words or fewer, max 120 chars, US spelling only, Title Case, primary keyword in the first 40 chars, "
                 . "reads like a product name; 16 tag candidates, each 2-4 words and max 20 chars, lowercase, no duplicates, include 1-2 UK-spelling tags "
                 . "where a word differs; alt_texts exactly {$n}, each 80-250 chars." . ($banned ? ' Never use: ' . implode(', ', $banned) . '.' : '')
                 . "\nReturn ONLY JSON: {\"title\":string,\"tags\":[16 strings],\"alt_texts\":[{$n} strings],\"uk_variants\":[string]}"
                 . ($provider !== 'anthropic' ? "\nReturn ONLY the raw JSON, no code fences." : '');
        try {
            $r = scan_ask($client, $system, $fixUser, ['max_tokens' => 3000], fn($j) => !empty($j['title']) && is_array($j['tags'] ?? null), 'create-revise');
            $try = $c;
            $try['title'] = $r['title'];
            $try['tags'] = $r['tags'];
            $try['seo']['uk_variants'] = array_merge((array) ($r['uk_variants'] ?? []), (array) ($c['seo']['uk_variants'] ?? []));
            $try = scan_polish($try, $banned);
            $try['alt_texts'] = count((array) ($r['alt_texts'] ?? [])) === $n ? scan_alts((array) $r['alt_texts'], $banned, $n) : $c['alt_texts'];
            if (count(scan_gate($try, $n)) < count($fails)) { $c = $try; $c['revised'] = true; }   // keep the better version
        } catch (Throwable $e) { error_log('scan.php create-revise: ' . $e->getMessage()); }
    }

    // category: must be a real Etsy category
    $cat = scan_match_category($client, $provider, $etsyKey, (string) ($c['category'] ?? ''),
        trim(($c['product']['what'] ?? '') . ' — ' . ($c['seo']['primary_keyword'] ?? '') . ' — ' . $c['title']));
    $c['category'] = $cat['path'];
    $c['category_verified'] = $cat['verified'];
    $c['safety'] = ['status' => in_array($c['safety']['status'] ?? '', ['safe', 'caution', 'unsafe'], true) ? $c['safety']['status'] : ($flags ? 'caution' : 'safe'),
                    'ip_flags' => $flags, 'notes' => array_values(array_filter((array) ($c['safety']['notes'] ?? []), 'is_string'))];
    if ($flags && $c['safety']['status'] === 'safe') { $c['safety']['status'] = 'caution'; }
    $c['checks'] = scan_checks($c, $n);
    $c['to_fill'] = array_values(array_filter((array) ($c['to_fill'] ?? []), 'is_string'));
    $c['policy'] = scan_create_policy($c, $notes);
    return $c;
}

/** Etsy policy review of a created listing: the AI's verdict per rule, then hard rules checked in code
 *  (which can only make a rule stricter, never clear it). Every rule is always present. */
function scan_create_policy(array $c, string $notes): array {
    $RULES = ['Intellectual property', 'Design ownership', 'Prohibited items', 'Creativity standards (who made)',
              'Photos & accuracy', 'Off-Etsy contact & fees', 'Search manipulation', 'Product safety & labelling'];
    $rank = ['pass' => 0, 'warn' => 1, 'fail' => 2];
    $out = [];
    foreach ($RULES as $r) { $out[$r] = ['rule' => $r, 'status' => 'warn', 'note' => 'Not confirmed by the AI this time. Please check this rule yourself.', 'fix' => '', 'code' => false]; }
    foreach ((array) ($c['policy'] ?? []) as $p) {
        if (!is_array($p)) { continue; }
        $name = null;
        foreach ($RULES as $r) { if (stripos((string) ($p['rule'] ?? ''), strtok($r, ' (')) === 0 || strcasecmp((string) ($p['rule'] ?? ''), $r) === 0) { $name = $r; break; } }
        $st = (string) ($p['status'] ?? '');
        if (!$name || !isset($rank[$st])) { continue; }
        $out[$name] = ['rule' => $name, 'status' => $st, 'note' => mb_substr(trim((string) ($p['note'] ?? '')), 0, 300),
                       'fix' => $st === 'pass' ? '' : mb_substr(trim((string) ($p['fix'] ?? '')), 0, 300), 'code' => false];
    }
    $raise = function (string $rule, string $st, string $note, string $fix) use (&$out, $rank) {
        if ($rank[$st] < $rank[$out[$rule]['status']]) { return; }
        if ($rank[$st] > $rank[$out[$rule]['status']] || $out[$rule]['note'] === '' || !$out[$rule]['code']) {
            $out[$rule] = ['rule' => $rule, 'status' => $st, 'note' => $note, 'fix' => $fix, 'code' => true];
        }
    };
    $flags = (array) ($c['safety']['ip_flags'] ?? []);
    $text  = mb_strtolower(implode("\n", array_merge([(string) $c['title'], (string) ($c['description'] ?? '')],
                (array) ($c['tags'] ?? []), (array) ($c['materials'] ?? []), (array) ($c['alt_texts'] ?? []))));
    $about = mb_strtolower(implode(' ', [(string) $c['title'], (string) ($c['product']['what'] ?? ''), implode(' ', (array) ($c['materials'] ?? [])), implode(' ', (array) ($c['tags'] ?? [])), $notes]));

    // 1. IP — the product itself vs props in the photo; brand words left in the text
    $prod = array_filter($flags, fn($f) => ($f['kind'] ?? '') !== 'prop');
    $props = array_filter($flags, fn($f) => ($f['kind'] ?? '') === 'prop');
    if ($prod) { $raise('Intellectual property', 'fail', 'The product shows ' . implode(', ', array_map(fn($f) => '“' . $f['term'] . '”', $prod)) . ', which belongs to someone else.', 'Do not sell it with that design. Remove the logo or character, or sell a different design.'); }
    if (preg_match('~\b(stanley|disney|marvel|nike|adidas|louis vuitton|chanel|gucci|barbie|taylor swift|harry potter|pok[eé]mon|pikachu|hello kitty|sanrio|bluey|starbucks|yeti|cricut|lego|nfl|nba|mlb|star wars|minecraft|fortnite|baby yoda|grogu|mickey|minnie|spiderman|spider-man|batman|superman|squishmallow|lilo (and|&) stitch|disney frozen|labubu|sonic|mario|zelda|hogwarts|friends tv)\b~u', $text, $m)) {
        $raise('Intellectual property', 'fail', '“' . $m[1] . '” is a protected brand or character name and is still in the listing text.', 'Remove “' . $m[1] . '” from the title, tags, description and alt text.');
    }
    if ($props) { $raise('Photos & accuracy', 'warn', 'A brand name is visible on a prop in the photos: ' . implode(', ', array_map(fn($f) => (string) $f['term'], $props)) . '.', 'Crop it out or retake that photo before publishing.'); }

    // 2. design ownership — files someone else designed (3D models, cut files, embroidery files, print designs)
    if (preg_match('~\b(3d[ -]?print\w*|print[ -]in[ -]place|pla|petg|resin print\w*|articulat\w*|flexi|laser[ -]?cut\w*|engrav\w*|embroider\w*|sublimat\w*|print[ -]on[ -]demand|dtf|screen print\w*|svg|stl)\b~u', $about)
        && !preg_match('~\b(my own design|own design|i designed|designed by me|designed it myself|my design|original design|commercial licen[cs]e|licensed|licence to sell|license to sell)\b~u', mb_strtolower($notes))) {
        $raise('Design ownership', 'warn', 'This is made from a design file (3D model, cut, print or embroidery file). Etsy only allows it if you designed the file or hold a commercial licence.',
               'If you designed it, add “my own design” to your notes. If you downloaded it (Thingiverse, Printables, Cults3D, MakerWorld, Etsy STL shops), only sell with the designer’s commercial licence and credit them as Etsy asks.');
    }

    // 3. prohibited items / medical claims
    if (preg_match('~\b(cures?|heals?|healing properties|treats? (anxiety|pain|depression|insomnia)|prevents? (cancer|disease)|fda[ -]approved|clinically proven|medical grade|detox|anti[ -]?anxiety|pain relief|cbd|thc|kratom|vape|ivory|tortoiseshell)\b~u', $text, $m)) {
        $raise('Prohibited items', 'fail', '“' . $m[1] . '” is a medical claim or prohibited item word.', 'Remove that wording. Describe only what the item is and how it is made.');
    }
    if (preg_match('~\bteething\b~u', $text)) { $raise('Prohibited items', 'fail', 'Teething jewellery for babies is not allowed on Etsy.', 'Do not sell it as a teething item.'); }

    // 4. who made it — someone else / collective needs a production partner
    $who = (string) ($c['who_made']['value'] ?? '');
    if ($who === 'someone_else' || $who === 'collective') {
        $raise('Creativity standards (who made)', 'warn', 'Someone else helps make this item.', 'Add your production partner in Etsy (Shop Manager → Settings → Production partners) and select it on this listing. Selling factory items as handmade is not allowed.');
    }

    // 5. off-Etsy contact / payment (also scrubbed from the text — this catches anything left)
    if (preg_match('~(https?://|www\.|\S+@\S+\.\w+|\b(whatsapp|instagram|insta|facebook|tiktok|telegram|paypal|venmo|cash ?app|zelle|my website|dm me)\b|\+?\d[\d \-]{8,}\d)~u', $text, $m)) {
        $raise('Off-Etsy contact & fees', 'fail', '“' . trim($m[0]) . '” sends buyers off Etsy.', 'Remove links, handles, emails, phone numbers and outside payment words.');
    }

    // 6. search manipulation — repeated words / tags (also enforced in the SEO checks)
    $words = array_count_values(array_filter(preg_split('~[^\p{L}]+~u', mb_strtolower((string) $c['title'])), fn($w) => mb_strlen($w) > 3));
    $rep = array_keys(array_filter($words, fn($x) => $x > 2));
    if ($rep) { $raise('Search manipulation', 'fail', 'The title repeats “' . implode('”, “', $rep) . '” more than twice (keyword stuffing).', 'Use each word at most twice.'); }

    // 7. product safety — children, candles, electrical, cosmetics need labels / GPSR info
    if (preg_match('~\b(baby|babies|infant|toddler|kids?|children|child|nursery|toy)\b~u', $about)) {
        $raise('Product safety & labelling', 'warn', 'It may be seen as a children’s product.', 'If it is for kids: check small-part (choking) safety, add an age warning, and for US sales the CPSIA tracking label. If it is decor, say “not a toy, not for children under 14” in the description.');
    } elseif (preg_match('~\b(candle|wax melt|soap|lotion|balm|cosmetic|skincare|lip balm|led lights?|string lights?|night light|solar|battery|batteries|electric\w*|plug[ -]in|usb|lamp)\b~u', $about)) {
        $raise('Product safety & labelling', 'warn', 'This item needs safety information (fire, skin or electrical).', 'Add safety warnings in the description, and fill Etsy’s GPSR fields (manufacturer, EU/UK responsible person, safety info) to sell to the EU and UK.');
    }
    return array_values($out);
}

/** Words as Etsy counts them in a title ("Set of 3" = 3 words; punctuation-only bits don't count). */
function scan_title_words(string $t): int {
    return count(array_filter(preg_split('~\s+~u', trim($t)), fn($w) => preg_match('~[\p{L}\p{N}]~u', $w)));
}
/** ≤14 words: drop trailing comma-phrases first; if one phrase is still too long, cut it at 14 words. */
function scan_title_fit(string $t): string {
    $parts = array_values(array_filter(array_map('trim', preg_split('~\s*,\s*~u', $t)), 'strlen'));
    while (count($parts) > 1 && (scan_title_words(implode(' ', $parts)) > 14 || mb_strlen(implode(', ', $parts)) > 140)) { array_pop($parts); }
    $t = implode(', ', $parts);
    if (scan_title_words($t) > 14) { $t = implode(' ', array_slice(preg_split('~\s+~u', $t), 0, 14)); }
    return rtrim($t, " ,&-–");
}
/** UK → US spelling, keeping the word's capitalisation (titles use one spelling; UK goes in tags). */
function scan_title_us(string $t): string {
    static $uk2us = null;
    if ($uk2us === null) { $uk2us = []; foreach (scan_us2uk() as $us => $uk) { if (!str_contains($uk, ' ') && !str_contains($us, ' ')) { $uk2us[$uk] = $us; } } }
    return preg_replace_callback('~\p{L}+~u', function ($m) use ($uk2us) {
        $w = $m[0]; $l = mb_strtolower($w);
        if (!isset($uk2us[$l])) { return $w; }
        $us = $uk2us[$l];
        if ($w === mb_strtoupper($w) && mb_strlen($w) > 1) { return mb_strtoupper($us); }
        return $w[0] === mb_strtoupper($w[0]) ? mb_strtoupper(mb_substr($us, 0, 1)) . mb_substr($us, 1) : $us;
    }, $t);
}

/** Alt texts: one per photo, flagged terms removed, ≤250 chars. */
function scan_alts(array $alts, array $banned, int $n): array {
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $a = trim((string) ($alts[$i] ?? ''));
        foreach ($banned as $t) { $a = preg_replace('~(?<![\p{L}\p{N}])' . preg_quote($t, '~') . '(?![\p{L}\p{N}])~iu', '', $a); }
        $a = trim(preg_replace(['~\s{2,}~', '~^(image|photo|picture) of\s+~i'], [' ', ''], $a));
        if (mb_strlen($a) > 250) { $a = rtrim(mb_substr($a, 0, 249)); $a = preg_replace('~\s+\S*$~u', '', $a) . '.'; }
        $out[] = $a === '' ? '' : mb_strtoupper(mb_substr($a, 0, 1)) . mb_substr($a, 1);
    }
    return $out;
}

/** The checks a finished listing must pass — [ [name, passed(bool), detail], … ]. */
function scan_checks(array $c, int $n): array {
    $t = (string) ($c['title'] ?? ''); $lt = mb_strtolower($t); $tags = (array) ($c['tags'] ?? []);
    $pk = mb_strtolower(trim((string) ($c['seo']['primary_keyword'] ?? '')));
    $pos = $pk !== '' ? mb_strpos($lt, $pk) : false;
    $words = array_count_values(array_filter(preg_split('~[^\p{L}]+~u', $lt), fn($w) => mb_strlen($w) > 3));
    $avg = $tags ? array_sum(array_map('mb_strlen', $tags)) / count($tags) : 0;
    $ukNeed = scan_uk_status($t . ' ' . implode(' ', $tags) . ' ' . implode(' ', (array) ($c['seo']['keywords'] ?? [])))['us'];
    $ukTags = array_values(array_filter($tags, fn($x) => scan_uk_status($x)['uk']));
    $alts = (array) ($c['alt_texts'] ?? []);
    $altOk = count(array_filter($alts, fn($a) => mb_strlen($a) >= 60 && mb_strlen($a) <= 250)) === $n;
    return [
        ['Title 14 words or fewer (Etsy guidance)', scan_title_words($t) <= 14 && mb_strlen($t) <= 140 && scan_title_words($t) >= 5, scan_title_words($t) . ' words · ' . mb_strlen($t) . '/140'],
        ['One spelling in the title (no US/UK mix)', !(scan_uk_status($t)['us'] && scan_uk_status($t)['uk']), ''],
        ['Main keyword in the first 40 characters', $pos !== false && $pos < 40, $pk !== '' ? '“' . $pk . '”' : 'no keyword'],
        ['No word repeated more than twice', !array_filter($words, fn($c) => $c > 2), ''],
        ['13/13 tags', count($tags) === 13, count($tags) . '/13'],
        ['Every tag multi-word and ≤20 characters', $tags && !array_filter($tags, fn($x) => !str_contains($x, ' ') || mb_strlen($x) > 20), ''],
        ['Tags use the space (avg 13+ chars)', $avg >= 13, round($avg) . '/20 avg'],
        ['UK spelling tag for UK buyers', !$ukNeed || (bool) $ukTags, $ukTags ? implode(', ', $ukTags) : ($ukNeed ? 'missing' : 'no US/UK spelling differences')],
        ['Keyword in the first 160 chars of the description', $pk !== '' && str_contains(mb_strtolower(mb_substr((string) ($c['description'] ?? ''), 0, 160)), $pk) , ''],
        ['Alt text on every photo (screen-reader friendly)', $altOk, count(array_filter($alts)) . '/' . $n],
        ['Real Etsy category', (bool) ($c['category_verified'] ?? false), (string) ($c['category'] ?? '')],
        ['No trademark, brand or character in the product', !array_filter((array) ($c['safety']['ip_flags'] ?? []), fn($f) => ($f['kind'] ?? '') !== 'prop'), ''],
        ['No brand names on props in the photos', !array_filter((array) ($c['safety']['ip_flags'] ?? []), fn($f) => ($f['kind'] ?? '') === 'prop'),
            implode(', ', array_map(fn($f) => (string) $f['term'], array_filter((array) ($c['safety']['ip_flags'] ?? []), fn($f) => ($f['kind'] ?? '') === 'prop')))],
    ];
}

/** Gate failures the model can fix (category and safety are handled in code / shown to the seller). */
function scan_gate(array $c, int $n): array {
    $c['category_verified'] = true; $c['safety']['ip_flags'] = [];
    $f = [];
    foreach (scan_checks($c, $n) as [$name, $ok, $detail]) { if (!$ok) { $f[] = $name . ($detail !== '' ? " (now: {$detail})" : ''); } }
    if (!$f) { return []; }
    // the description keyword check alone is not worth a second call
    return array_values(array_filter($f, fn($x) => !str_starts_with($x, 'Keyword in the first 160')));
}

/** Pick a REAL Etsy category: exact match if the model wrote one, else shortlist 15 real paths by word overlap
 *  (product words weighted on the last segment) and let the model choose among them in a small text call. */
function scan_match_category(object $client, string $provider, string $key, string $path, string $context): array {
    $map = scan_taxonomy_map($key);
    $path = trim(preg_replace('~\s*(>|›|/)\s*~u', ' > ', $path));
    if (!$map) { return ['path' => $path, 'verified' => false]; }
    $low = mb_strtolower($path);
    foreach ($map as $p) { if (mb_strtolower($p) === $low) { return ['path' => $p, 'verified' => true]; } }

    $stem = fn($w) => preg_replace('~(ies)$~u', 'y', preg_replace('~(?<=[a-z]{3})s$~u', '', $w));
    $toks = fn($s) => array_values(array_unique(array_map($stem, array_filter(preg_split('~[^\p{L}]+~u', mb_strtolower($s)), fn($w) => mb_strlen($w) > 2 && !in_array($w, ['and', 'the', 'for', 'with', 'set', 'gift', 'cute', 'handmade'], true)))));
    $q = $toks($path . ' ' . $context);
    $scored = [];
    $parents = [];
    foreach ($map as $p) { $parents[substr($p, 0, (int) strrpos($p, ' > '))] = true; }
    foreach ($map as $p) {
        if (isset($parents[$p])) { continue; }   // only the most specific (leaf) categories
        $segs = array_map('trim', explode('>', mb_strtolower($p)));
        $leaf = $toks(end($segs)); $all = $toks(implode(' ', $segs));
        $s = 3 * count(array_intersect($leaf, $q)) + count(array_intersect($all, $q));
        if ($s > 0) { $scored[$p] = $s - 0.01 * count($segs); }
    }
    arsort($scored);
    $short = array_slice(array_keys($scored), 0, 15);
    if (!$short) { return ['path' => $path, 'verified' => false]; }
    try {
        $u = "PRODUCT: {$context}\nThe seller's guess: {$path}\n\nPick the single most accurate Etsy category for this product from this list "
           . "(it must be one of them, copied exactly):\n- " . implode("\n- ", $short) . "\n\nReturn ONLY JSON: {\"category\":string}"
           . ($provider !== 'anthropic' ? "\nReturn ONLY the raw JSON, no code fences." : '');
        $r = scan_ask($client, 'You map products to Etsy\'s category tree accurately.', $u, ['max_tokens' => 300], fn($j) => !empty($j['category']), 'category');
        foreach ($short as $p) { if (mb_strtolower($p) === mb_strtolower(trim((string) $r['category']))) { return ['path' => $p, 'verified' => true]; } }
    } catch (Throwable $e) { error_log('scan.php category: ' . $e->getMessage()); }
    return ['path' => $short[0], 'verified' => true];
}

/** US → UK spellings that matter for Etsy search. */
function scan_us2uk(): array {
    return ['watercolors' => 'watercolours', 'watercolor' => 'watercolour', 'colors' => 'colours', 'color' => 'colour', 'colorful' => 'colourful',
            'personalized' => 'personalised', 'personalization' => 'personalisation', 'customized' => 'customised',
            'organizer' => 'organiser', 'organizers' => 'organisers', 'favorite' => 'favourite', 'favorites' => 'favourites',
            'jewelry' => 'jewellery', 'mom' => 'mum', 'moms' => 'mums', 'gray' => 'grey', 'center' => 'centre',
            'centerpiece' => 'centrepiece', 'diaper' => 'nappy', 'cozy' => 'cosy', 'mommy' => 'mummy', 'aluminum' => 'aluminium', 'theater' => 'theatre'];
}
/** Does the text use a word whose spelling differs in UK English? ['us' => bool, 'uk' => bool] */
function scan_uk_status(string $s): array {
    $m = scan_us2uk(); $s = mb_strtolower($s);
    $has = fn(array $words) => (bool) preg_match('~\b(' . implode('|', array_map(fn($w) => preg_quote($w, '~'), $words)) . ')\b~u', $s);
    return ['us' => $has(array_keys($m)), 'uk' => $has(array_values($m))];
}

/** Etsy's seller taxonomy as [id => "A > B > C"], cached on disk for 7 days. */
function scan_taxonomy_map(string $key): array {
    $file = dirname(__DIR__) . '/data/taxonomy-paths.json';
    $map = is_file($file) && filemtime($file) > time() - 7 * 86400 ? json_decode((string) file_get_contents($file), true) : null;
    if (is_array($map)) { return $map; }
    if ($key === '') { return []; }
    try { $tree = scan_etsy($key, '/application/seller-taxonomy/nodes'); } catch (Throwable $e) { return []; }
    $map = [];
    $walk = function (array $nodes, string $path) use (&$walk, &$map) {
        foreach ($nodes as $n) {
            $p = $path === '' ? (string) $n['name'] : $path . ' > ' . $n['name'];
            $map[(string) $n['id']] = $p;
            if (!empty($n['children'])) { $walk($n['children'], $p); }
        }
    };
    $walk((array) ($tree['results'] ?? []), '');
    if ($map) { @file_put_contents($file, json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
    return $map;
}

/** Etsy category id → "Home & Living > … > Tumblers". Etsy's seller taxonomy, cached on disk for 7 days. */
function scan_category_path(string $key, int $id): string {
    if ($id <= 0) { return ''; }
    return (string) (scan_taxonomy_map($key)[(string) $id] ?? '');
}

/** The audit agent: judges every tag, the title, description, category and each photo (+ its alt text). */
function scan_audit(object $client, array $in, string $provider): array {
    $L = (array) ($in['listing'] ?? []);
    if (trim((string) ($L['title'] ?? '')) === '') { throw new RuntimeException('Scan a listing first.'); }
    $str  = fn($v, $n = 300) => mb_substr(trim((string) $v), 0, $n);
    $imgs = array_slice(array_values(array_filter((array) ($L['images'] ?? []), 'is_array')), 0, 10);
    $dl   = scan_download(array_column($imgs, 'large'));
    // terms the policy scan flagged — the audit must never call these "good" or suggest them
    $banned = array_values(array_unique(array_filter(array_map(fn($t) => trim((string) $t), (array) ($in['banned'] ?? [])),
                  fn($t) => $t !== '' && mb_strlen($t) <= 60 && str_word_count($t) <= 5 && !preg_match('~^https?://~i', $t))));
    // the fix agent's optimized title / tags / keywords, so both agents give ONE consistent SEO set
    $tg = is_array($in['target'] ?? null) ? $in['target'] : [];
    $target = !empty($tg['tags']) ? [
        'title' => $str($tg['title'] ?? '', 140),
        'tags' => array_slice(array_values(array_filter(array_map(fn($t) => mb_strtolower($str($t, 20)), (array) $tg['tags']))), 0, 13),
        'primary_keyword' => $str($tg['primary_keyword'] ?? '', 60),
        'keywords' => array_slice(array_map(fn($t) => $str($t, 60), (array) ($tg['keywords'] ?? [])), 0, 12),
    ] : null;
    $parts = []; $photoInfo = [];
    foreach ($imgs as $i => $im) {
        $w = (int) ($im['w'] ?? 0); $h = (int) ($im['h'] ?? 0);
        $photoInfo[] = ['photo' => $i + 1, 'size_px' => $w && $h ? "{$w}x{$h}" : 'unknown', 'alt_text' => $str($im['alt'] ?? '', 250) ?: '(empty)',
                        'attached' => !empty($dl[$im['large'] ?? ''])];
        if (!empty($dl[$im['large'] ?? ''])) { $parts[] = ['text' => 'PHOTO ' . ($i + 1) . ':']; $parts[] = $dl[$im['large']]; }
    }
    $data = [
        'title' => $str($L['title'] ?? '', 200), 'tags' => array_slice(array_map($str, (array) ($L['tags'] ?? [])), 0, 13),
        'materials' => array_slice(array_map($str, (array) ($L['materials'] ?? [])), 0, 13),
        'category' => $str($L['category'] ?? '', 200) ?: 'unknown', 'price' => $str($L['price'] ?? '', 30),
        'description' => $str($L['description'] ?? '', 4000), 'photos' => $photoInfo,
        'has_video' => (bool) ($L['settings']['has_video'] ?? false),
    ];

    $system = <<<'SYS'
You are a meticulous Etsy listing auditor (SEO + listing quality + Etsy's photo guidelines). Audit EVERY part of
one listing and give a concrete fix for every problem. Ground truth you know:
- Title: 14 words or fewer (Etsy's guidance) and max 140 chars; one spelling (no US/UK mix); the main buyer search
  phrase in the first ~40 chars; readable, not a keyword pile; no word
  repeated 3+ times; no ALL CAPS; no brands.
- Tags: 13 allowed, each max 20 chars. Good tags are multi-word phrases real buyers type, relevant to THIS item,
  not repeating each other, covering: item type, material, style, occasion, recipient, use. Weak = single generic
  word, too broad, duplicate meaning, or wasted. Wrong = not about this item / misleading. Risky = brand, character,
  celebrity, or other policy risk.
- Description: the first 160 chars show in search/Google — say what it is and who it's for. Must cover size/
  dimensions, materials, how personalisation works (if any), care, processing/shipping; scannable sections; no
  off-Etsy links or contact; no medical claims; must match the photos and title.
- Category: the most specific correct Etsy category for this item. Say "wrong" only if it really doesn't fit;
  "better" when a more specific / more accurate node exists. Suggest the full path ("A > B > C").
- Photos (Etsy guidance): first photo = clear, well-lit, item fills the frame, works as a 4:3 search thumbnail;
  shortest side ideally 2000px+ (under 1000px looks soft when zoomed); 5-10 photos covering: main shot, detail/
  close-up, scale (in hand / in use), lifestyle, variations/colours, personalisation example, packaging; no
  watermarks, collages that shrink badly, text-heavy graphics, stock/supplier mockups passed off as the real item,
  or other brands' logos. Judge each attached photo by actually looking at it.
- Alt text (accessibility first, then SEO; 80-250 chars): written for a blind shopper using a screen reader.
  Start with the most important thing (what the item is), then what is literally visible in THAT photo: colour,
  material, size cue, angle/scene, and any words printed on the photo (quote them). Plain US English sentence, no
  "image of"/"photo of", no keyword list, no emoji, no brand names. Use the primary keyword naturally in photo 1's
  alt text and a relevant keyword phrase in the others; every alt text different. Empty alt text = missing.
  Write a ready alt text for EVERY photo.
Status words: "good" = fine as is, "improve" = works but should be better, "wrong" = incorrect / harmful.
Be specific to this listing — no generic advice. Quote the exact problem words.
SYS;

    $user = "LISTING:\n" . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
          . "\n\n" . (count($parts) / 2) . " photos are attached in order (PHOTO n). For photos with attached=false you have NOT seen the image: "
          . 'set status "improve", issues ["Not checked"], and alt_text "" — never guess what they show.'
          . ' A photo whose shortest side is under 2000px is at best "improve"; under 1000px is "wrong".'
          . ($banned ? "\n\nTHE POLICY SCAN FLAGGED THESE AS TRADEMARK / POLICY RISKS: " . implode(' | ', $banned)
                     . '. Any tag containing them is "risky", the title must not keep them, and never use them in any suggestion or alt text.' : '')
          . ($target ? "\n\nTHE OPTIMIZED SEO SET (already written — stay consistent with it):\n"
                     . json_encode($target, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                     . "\nFor each current tag that is not good, replace_with MUST be one of these optimized tags (each used once)."
                     . " Use primary_keyword / keywords in the alt texts as described." : '')
          . "\n\nReturn ONLY this JSON:\n"
          . '{"score":0-100 (overall listing quality),"summary":string (2 sentences),'
          . '"title":{"status":"good|improve|wrong","issues":[string],"suggestion":string (a better title, max 140 chars)},'
          . '"tags":[{"tag":string (exactly as given),"status":"good|weak|wrong|risky","reason":string,"replace_with":string (better tag max 20 chars, or "" if good)}],'
          . '"new_tags":[string (extra tags to fill empty slots, max 20 chars each)],'
          . '"description":{"status":"good|improve|wrong","issues":[string],"missing":[string (info buyers need that is not there)],"first_line":string (suggested first 160 chars)},'
          . '"category":{"current":string,"status":"good|better|wrong","suggested":string (full path),"reason":string},'
          . '"materials":{"status":"good|improve|wrong","suggestion":string},'
          . '"photos":[{"photo":int,"status":"good|improve|wrong","issues":[string],"fix":string,"alt_status":"good|missing|improve|wrong","alt_text":string (ready alt text, max 250 chars)}],'
          . '"photo_set":{"missing_shots":[string],"first_photo":string (verdict on the main photo as a search thumbnail),"video":string}}'
          . "\n- tags: one entry for EVERY tag given, same order. photos: one entry for EVERY photo in the list.";
    if ($provider !== 'anthropic') { $user .= "\n\nReturn ONLY the raw JSON, no code fences."; }

    $s = fn() => ['type' => 'string'];
    $a = fn($items) => ['type' => 'array', 'items' => $items];
    $o = fn(array $p) => ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($p), 'properties' => $p];
    $e = fn(array $v) => ['type' => 'string', 'enum' => $v];
    $schema = $o([
        'score' => ['type' => 'integer'], 'summary' => $s(),
        'title' => $o(['status' => $e(['good', 'improve', 'wrong']), 'issues' => $a($s()), 'suggestion' => $s()]),
        'tags' => $a($o(['tag' => $s(), 'status' => $e(['good', 'weak', 'wrong', 'risky']), 'reason' => $s(), 'replace_with' => $s()])),
        'new_tags' => $a($s()),
        'description' => $o(['status' => $e(['good', 'improve', 'wrong']), 'issues' => $a($s()), 'missing' => $a($s()), 'first_line' => $s()]),
        'category' => $o(['current' => $s(), 'status' => $e(['good', 'better', 'wrong']), 'suggested' => $s(), 'reason' => $s()]),
        'materials' => $o(['status' => $e(['good', 'improve', 'wrong']), 'suggestion' => $s()]),
        'photos' => $a($o(['photo' => ['type' => 'integer'], 'status' => $e(['good', 'improve', 'wrong']), 'issues' => $a($s()), 'fix' => $s(),
                           'alt_status' => $e(['good', 'missing', 'improve', 'wrong']), 'alt_text' => $s()])),
        'photo_set' => $o(['missing_shots' => $a($s()), 'first_photo' => $s(), 'video' => $s()]),
    ]);
    $au = scan_ask($client, $system, $user, ['max_tokens' => 9000, 'json_schema' => $schema, 'parts' => $parts], fn($j) => isset($j['tags']) && is_array($j['tags']), 'audit');
    foreach (['title', 'description', 'category', 'materials', 'photo_set'] as $k) { $au[$k] = is_array($au[$k] ?? null) ? $au[$k] : []; }
    foreach (['issues', 'missing'] as $k) { $au['title'][$k] = (array) ($au['title'][$k] ?? []); $au['description'][$k] = (array) ($au['description'][$k] ?? []); }
    $au['photos'] = (array) ($au['photos'] ?? []);

    // ---- enforce: flagged terms never pass, Etsy's limits hold, unseen photos aren't guessed ----
    $cut  = fn($t, $n) => mb_strlen($t) > $n ? rtrim(mb_substr($t, 0, $n)) : $t;
    $re   = fn($t) => '~(?<![\p{L}\p{N}])' . preg_quote($t, '~') . '(?![\p{L}\p{N}])~iu';
    $hits = fn(string $s) => array_values(array_filter($banned, fn($t) => preg_match($re($t), $s)));
    $scrub = function (string $s) use ($banned, $re): string {
        foreach ($banned as $t) { $s = preg_replace($re($t), '', $s); }
        return trim(preg_replace(['~\s{2,}~', '~\s+([,.])~', '~^[\s,]+|[\s,]+$~'], [' ', '$1', ''], $s));
    };
    foreach ($au['tags'] as &$t) {
        $h = $hits((string) ($t['tag'] ?? ''));
        if ($h) { $t['status'] = 'risky'; $t['reason'] = 'Uses “' . implode('”, “', $h) . '”, which the scan flagged as a trademark / policy risk. Replace it.'; }
        $r = (string) ($t['replace_with'] ?? '');
        $t['replace_with'] = ($r !== '' && !$hits($r) && mb_strlen($r) <= 20) ? mb_strtolower($r) : '';
    }
    unset($t);
    $au['new_tags'] = array_values(array_filter(array_map(fn($t) => mb_strtolower(trim((string) $t)), (array) ($au['new_tags'] ?? [])),
                          fn($t) => $t !== '' && mb_strlen($t) <= 20 && !$hits($t)));
    if (!empty($au['title']['suggestion'])) { $au['title']['suggestion'] = $cut($scrub((string) $au['title']['suggestion']), 140); }
    if ($target) {   // one SEO set: the optimized title + tags win; map every weak/wrong/risky tag onto them
        $au['title']['suggestion'] = $target['title'];
        $final = $target['tags'];                                         // the ONE final tag set (same as the fix section)
        $cur   = array_map(fn($t) => mb_strtolower(trim((string) ($t['tag'] ?? ''))), $au['tags']);
        $free  = array_values(array_filter($final, fn($t) => !in_array($t, $cur, true)));
        $used  = [];
        foreach ($au['tags'] as $i => &$t) {
            if (in_array($cur[$i], $final, true) && ($t['status'] ?? '') !== 'risky') { $t['status'] = 'good'; $t['replace_with'] = ''; continue; }
            if (($t['status'] ?? '') === 'good') { $t['status'] = 'weak'; $t['reason'] = 'Fine, but the optimized set swaps it for a stronger search phrase.'; }
            $r = $t['replace_with'] ?? '';
            if (!in_array($r, $free, true) || in_array($r, $used, true)) { $r = ''; foreach ($free as $f) { if (!in_array($f, $used, true)) { $r = $f; break; } } }
            $t['replace_with'] = $r; if ($r !== '') { $used[] = $r; }
        }
        unset($t);
        $au['new_tags'] = array_values(array_filter($free, fn($f) => !in_array($f, $used, true)));
        $au['final_tags'] = $final;
    }
    if ($h = $hits((string) ($L['title'] ?? ''))) {
        $au['title']['status'] = 'wrong';
        array_unshift($au['title']['issues'], 'Contains “' . implode('”, “', $h) . '”, flagged as a trademark / policy risk.');
    }
    if (!empty($au['description']['first_line'])) { $au['description']['first_line'] = $scrub((string) $au['description']['first_line']); }
    $byN = [];
    foreach ((array) ($au['photos'] ?? []) as $p) { $byN[(int) ($p['photo'] ?? 0)] = $p; }
    $photos = [];
    foreach ($imgs as $i => $im) {   // exactly one entry per real photo, in order
        $p = $byN[$i + 1] ?? ['status' => 'improve', 'issues' => [], 'fix' => '', 'alt_status' => 'missing', 'alt_text' => ''];
        $seen = !empty($dl[$im['large'] ?? '']);
        $w = (int) ($im['w'] ?? 0); $h = (int) ($im['h'] ?? 0); $short = $w && $h ? min($w, $h) : 0;
        $p['photo'] = $i + 1;
        $p['seen'] = $seen;
        $p['alt_text'] = $seen ? $cut($scrub((string) ($p['alt_text'] ?? '')), 250) : '';
        $p['current_alt'] = (string) ($im['alt'] ?? '');
        if ($p['current_alt'] === '') { $p['alt_status'] = 'missing'; }
        if (!$seen) { $p['status'] = 'improve'; $p['issues'] = ['Not checked: the photo could not be loaded']; $p['fix'] = ''; }
        if ($short && $short < 2000) {
            $p['issues'][] = "Only {$w}×{$h}px — Etsy recommends at least 2000px on the shortest side" . ($short < 1000 ? ' (this will look blurry when zoomed)' : '');
            if ($p['status'] === 'good') { $p['status'] = 'improve'; }
            if ($short < 1000) { $p['status'] = 'wrong'; }
        }
        if ($seen && preg_match('~\b(brand|logo|trademark|watermark)~i', implode(' ', (array) $p['issues']))) { $p['status'] = 'wrong'; }   // IP in the photo itself
        $photos[] = $p;
    }
    $au['photos'] = $photos;
    $au['banned'] = $banned;
    return $au;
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
    foreach (array_slice((array) ($l['images'] ?? []), 0, 10) as $im) {
        $imgs[] = ['thumb' => (string) ($im['url_170x135'] ?? ''), 'large' => (string) ($im['url_570xN'] ?? $im['url_fullxfull'] ?? ''),
                   'w' => (int) ($im['full_width'] ?? 0), 'h' => (int) ($im['full_height'] ?? 0), 'alt' => trim((string) ($im['alt_text'] ?? ''))];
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
        // what is / isn't filled in on the Etsy form — the fix agent turns this into a "fill these in" list
        'settings'            => [
            'category_taxonomy_id'      => $l['taxonomy_id'] ?? null,
            'when_made'                 => $l['when_made'] ?? null,
            'is_supply'                 => (bool) ($l['is_supply'] ?? false),
            'production_partners_count' => count((array) ($l['production_partners'] ?? [])),
            'is_personalizable'         => (bool) ($l['is_personalizable'] ?? false),
            // not returned by this API call → null = unknown (so the agent says "check", not "missing")
            'personalization_instructions_set' => array_key_exists('personalization_instructions', $l) ? !empty($l['personalization_instructions'])
                                                  : (!empty($l['personalization']) ? true : null),
            'item_weight_set'           => !empty($l['item_weight']),
            'item_dimensions_set'       => !empty($l['item_length']) && !empty($l['item_width']),
            'processing_days'           => isset($l['processing_min']) ? ($l['processing_min'] . '-' . ($l['processing_max'] ?? '')) : null,
            'return_policy_set'         => !empty($l['return_policy_id']),
            'shipping_profile_set'      => !empty($l['shipping_profile_id']),
            'gpsr_manufacturer_set'     => !empty($l['gpsr_manufacturer_id']) || !empty($l['gpsr_manufacturer_type']),
            'gpsr_responsible_person_set' => !empty($l['gpsr_responsible_person_id']) || !empty($l['gpsr_responsible_person_type']),
            'gpsr_safety_warnings_set'  => !empty($l['gpsr_safety_warnings']),
            'style'                     => array_values((array) ($l['style'] ?? [])),
            'listing_type'              => $l['listing_type'] ?? null,
            'photo_count'               => count((array) ($l['images'] ?? [])),
            'has_video'                 => !empty($l['videos']),
        ],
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

/** Several Etsy API GETs at once → [path => decoded array|null]. */
function scan_etsy_multi(string $key, array $paths): array {
    // Etsy allows ~10 requests/second: go in groups of 4, then retry anything that failed (429 / blip) once
    $out = [];
    $chunks = array_chunk(array_values(array_unique($paths)), 4);
    foreach ($chunks as $n => $chunk) { if ($n) { usleep(450000); } $out += scan_etsy_multi_once($key, $chunk); }
    $miss = array_keys(array_filter($out, fn($v) => $v === null));
    foreach (array_chunk($miss, 3) as $chunk) { usleep(1100000); $out = array_merge($out, array_filter(scan_etsy_multi_once($key, $chunk))); }
    return $out;
}
function scan_etsy_multi_once(string $key, array $paths): array {
    $mh = curl_multi_init(); $hs = []; $out = [];
    foreach ($paths as $p) {
        $ch = curl_init('https://openapi.etsy.com/v3' . $p);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['x-api-key: ' . $key, 'Accept: application/json']]);
        scan_ssl($ch);
        curl_multi_add_handle($mh, $ch); $hs[$p] = $ch;
    }
    do { $st = curl_multi_exec($mh, $run); if ($run) { curl_multi_select($mh, 1.0); } } while ($run && $st === CURLM_OK);
    foreach ($hs as $p => $ch) {
        $ok = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        $j = $ok ? json_decode((string) curl_multi_getcontent($ch), true) : null;
        $out[$p] = is_array($j) ? $j : null;
        curl_multi_remove_handle($mh, $ch); curl_close($ch);
    }
    curl_multi_close($mh);
    return $out;
}

/* ===================== Store Advisor =====================
 * 1. Vision: read the store screenshot(s) → niche, style, buyers, prices, what sells, and 10 related product ideas
 *    written as Etsy searches (what the SAME buyers also look for).
 * 2. Live Etsy data for every idea: result count (competition), favourites per day and views of the top listings
 *    (demand — Etsy doesn't publish sales), sales of the shops that win that search, median price.
 * 3. Score in code (demand vs competition → how fast a new listing can get orders), then the AI explains the best
 *    ones: why it fits this store, how to stand out, price, title + tags. Data decides the ranking, not the AI. */
function scan_advisor(object $client, array $in, string $provider, string $etsyKey): array {
    $images = [];
    foreach (array_slice((array) ($in['images'] ?? []), 0, 8) as $d) {
        if (is_string($d) && preg_match('~^data:(image/(?:jpeg|png|webp|gif));base64,([A-Za-z0-9+/=]+)$~', $d, $m) && strlen($m[2]) < 8000000) {
            $images[] = ['inline_data' => ['mime_type' => $m[1], 'data' => $m[2]]];
        }
    }
    if (!$images) { throw new RuntimeException('Paste a screenshot of your Etsy shop first.'); }
    if ($etsyKey === '') { throw new RuntimeException('The Etsy API key is missing, so live trend data is not available.'); }
    $notes = mb_substr(trim((string) ($in['notes'] ?? '')), 0, 1000);
    $today = date('F j, Y');

    // optional: the real shop (by name or link) → its own listings with favourites
    $own = null;
    $shopIn = trim((string) ($in['shop'] ?? ''));
    if (preg_match('~etsy\.com/(?:[a-z-]+/)?shop/([A-Za-z0-9]+)~i', $shopIn, $sm) || preg_match('~^([A-Za-z0-9]{3,40})$~', $shopIn, $sm)) {
        try {
            $s = scan_etsy($etsyKey, '/application/shops?shop_name=' . rawurlencode($sm[1]));
            $shop = $s['results'][0] ?? null;
            if ($shop) {
                $ls = scan_etsy($etsyKey, '/application/shops/' . (int) $shop['shop_id'] . '/listings/active?limit=100');
                $rows = array_map(fn($l) => ['title' => html_entity_decode((string) $l['title'], ENT_QUOTES), 'fav' => (int) $l['num_favorers'], 'views' => (int) ($l['views'] ?? 0),
                    'price' => round(($l['price']['amount'] ?? 0) / max(1, $l['price']['divisor'] ?? 100), 2), 'cur' => $l['price']['currency_code'] ?? ''], (array) ($ls['results'] ?? []));
                usort($rows, fn($a, $b) => $b['fav'] <=> $a['fav']);
                $own = ['name' => $shop['shop_name'], 'url' => 'https://www.etsy.com/shop/' . $shop['shop_name'], 'sales' => (int) ($shop['transaction_sold_count'] ?? 0),
                        'reviews' => (int) ($shop['review_count'] ?? 0), 'rating' => $shop['review_average'] ?? null, 'active' => (int) ($shop['listing_active_count'] ?? 0),
                        'since' => date('Y', (int) ($shop['create_date'] ?? time())), 'top' => array_slice($rows, 0, 15)];
            }
        } catch (Throwable $e) { error_log('advisor shop: ' . $e->getMessage()); }
    }

    // ---- 1. read the store ----
    $parts = [];
    foreach ($images as $i => $im) { $parts[] = ['text' => 'SCREENSHOT ' . ($i + 1) . ':']; $parts[] = $im; }
    $sys1 = "You are a top Etsy growth consultant. Today is {$today}. You read a seller's Etsy shop from screenshots and work out "
          . "exactly what the shop sells and who buys from it, then list related products the SAME buyers also search for on Etsy.\n"
          . "Rules: read only what is visible (product titles, photos, prices, sales count, reviews, sections, banner). Never invent numbers. "
          . "STAY INSIDE THIS STORE'S NICHE. Every idea must be the SAME kind of product this store already sells (same product type, "
          . "same material/craft, same style, same buyers) — a new design, subject, size, set, personalised or seasonal VERSION of it. "
          . "Example: a ceramic animal figurine shop → 'ceramic axolotl figurine', 'ceramic bunny figurine set', not 'valentines gift', "
          . "'pet name sign' or 'necklace'. A candle shop → candle ideas only. Never suggest a different product category, a generic gift "
          . "search, or something needing a craft the shop doesn't show. Seasonal ideas = the store's own product in a seasonal version. "
          . "Specific products only. POLICY-SAFE ONLY — never suggest: brands, logos, characters, team names, celebrities, fan art, "
          . "products printed with someone else's pictures/artwork/photos (movie stills, famous paintings, stock or internet images, "
          . "AI copies of an artist's style), replicas/dupes/'inspired by', adult/mature or vulgar items, drugs/420/smoking, weapons, "
          . "alcohol/tobacco, medical or healing claims, items for babies that need safety certification, or factory/dropship items "
          . "sold as handmade. Prefer products that are ALREADY proven best sellers on Etsy (many shops selling them with lots of "
          . "favourites/reviews) over untested novelties. Set policy_ok false for anything even slightly risky. "
          . "Mix: extend the bestsellers (most ideas), seasonal versions for the next 1-3 months of the Etsy calendar, sets/bundles, personalised versions.";
    $u1 = "SELLER NOTES: " . ($notes !== '' ? $notes : '(none)')
        . ($own ? "\nREAL SHOP DATA (Etsy API): " . json_encode(array_diff_key($own, ['top' => 1]) + ['most_favourited_listings' => array_map(fn($r) => $r['title'] . ' (' . $r['fav'] . ' fav)', array_slice($own['top'], 0, 10))], JSON_UNESCAPED_UNICODE) : '')
        . "\n\nReturn ONLY this JSON:\n"
        . '{"store":{"name":string,"niche":string,"niche_products":[1-6 single lowercase nouns = the product TYPES this store sells, e.g. "figurine","miniature","statue"],"niche_materials":[1-5 single lowercase words = materials/crafts, e.g. "ceramic","porcelain"],"products_seen":[string],"style":string,"buyers":string,"price_range":string,"sales_visible":string,"strengths":[string],"weaknesses":[string]},'
        . '"ideas":[{"query":"2-4 word Etsy search buyers type, lowercase, MUST contain one of niche_products (e.g. ceramic bear figurine, not mothers day gift)","product":"the exact product to make","angle":"extend bestseller|seasonal|trend|bundle|personalised","policy_ok":true|false}] (14 ideas, all different searches, all inside the niche)}';
    if ($provider !== 'anthropic') { $u1 .= "\nReturn ONLY the raw JSON, no code fences."; }
    $r1 = scan_ask($client, $sys1, $u1, ['max_tokens' => 4000, 'parts' => $parts],
                   fn($j) => is_array($j['store'] ?? null) && count((array) ($j['ideas'] ?? [])) >= 3, 'advisor-read');
    $store = (array) $r1['store'];
    $stem  = fn($w) => mb_strlen($w) > 3 ? preg_replace(['~ies$~u', '~(?<!s)s$~u'], ['y', ''], $w) : $w;   // figurines = figurine, puppies = puppy
    $words = fn(string $t) => array_map($stem, preg_split('~[^\p{L}\p{N}]+~u', mb_strtolower($t), -1, PREG_SPLIT_NO_EMPTY));
    $nicheWords = function ($list) use ($stem) {
        $out = [];
        foreach ((array) $list as $w) { foreach (preg_split('~[^\p{L}]+~u', mb_strtolower((string) $w), -1, PREG_SPLIT_NO_EMPTY) as $x) { if (mb_strlen($x) > 2) { $out[] = $stem($x); } } }
        return array_values(array_unique($out));
    };
    $nicheP = $nicheWords($store['niche_products'] ?? []);
    $nicheM = $nicheWords($store['niche_materials'] ?? []);
    if (!$nicheP) {   // fallback: the most common product words in what the store sells
        $cnt = [];
        foreach (array_merge((array) ($store['products_seen'] ?? []), array_column($own['top'] ?? [], 'title')) as $t) {
            foreach (array_unique($words((string) $t)) as $w) { if (mb_strlen($w) > 3) { $cnt[$w] = ($cnt[$w] ?? 0) + 1; } }
        }
        arsort($cnt);
        $nicheP = array_slice(array_keys(array_filter($cnt, fn($c) => $c >= 3)), 0, 4);
    }
    $store['niche_products'] = $nicheP; $store['niche_materials'] = $nicheM;
    $inNiche = fn(string $t) => !$nicheP || (bool) array_intersect($nicheP, $words($t));
    $ideas = []; $outside = [];
    foreach ((array) $r1['ideas'] as $i) {
        $q = trim(mb_strtolower(preg_replace('~[^\p{L}\p{N} \'&-]+~u', ' ', (string) ($i['query'] ?? ''))));
        $q = trim(preg_replace('~\s+~', ' ', $q));
        if ($q === '' || isset($ideas[$q])) { continue; }
        if (scan_risky($q . ' ' . ($i['product'] ?? '')) || ($i['policy_ok'] ?? true) === false) { $store['ideas_unsafe'][] = $q; continue; }   // Etsy policy risk
        $row = ['query' => $q, 'product' => mb_substr(trim((string) ($i['product'] ?? $q)), 0, 120), 'angle' => (string) ($i['angle'] ?? '')];
        if ($inNiche($q)) { $ideas[$q] = $row; } else { $outside[$q] = $row; }   // generic searches ("valentines gift") are dropped
        if (count($ideas) >= 12) { break; }
    }
    if (count($ideas) < 4) { $ideas += array_slice($outside, 0, 4 - count($ideas), true); }   // never leave the seller with nothing
    $store['ideas_dropped'] = array_values(array_map(fn($r) => $r['query'], array_diff_key($outside, $ideas)));
    if (!$ideas) { throw new RuntimeException('The AI was busy and sent an incomplete answer. Please try again.'); }

    // ---- 2. live Etsy demand for every idea ----
    $paths = [];
    foreach ($ideas as $q => $i) { $paths[$q] = '/application/listings/active?limit=50&keywords=' . rawurlencode($q); }
    $res = scan_etsy_multi($etsyKey, array_values($paths));
    $now = time(); $shopIds = [];
    $vintageStore = (bool) preg_match('~\bvintage\b~i', json_encode($store) . ' ' . $notes);
    $digitalStore = (bool) preg_match('~\b(pdf|svg|digital|printable|download|pattern|template|stl|png)\b~i', json_encode($store) . ' ' . $notes);
    foreach ($ideas as $q => &$i) {
        $j = $res[$paths[$q]] ?? null;
        if (!$j) { $i['data'] = null; continue; }
        $ls = [];
        foreach ((array) ($j['results'] ?? []) as $l) {
            $age = max(14, ($now - (int) ($l['original_creation_timestamp'] ?? $now)) / 86400);
            $ls[] = ['id' => (int) $l['listing_id'], 'title' => html_entity_decode((string) $l['title'], ENT_QUOTES), 'url' => strtok((string) $l['url'], '?'),
                     'fav' => (int) $l['num_favorers'], 'views' => (int) ($l['views'] ?? 0), 'age' => (int) round($age), 'fpd' => $l['num_favorers'] / $age,
                     'vpd' => ($l['views'] ?? 0) / $age, 'price' => round(($l['price']['amount'] ?? 0) / max(1, $l['price']['divisor'] ?? 100), 2),
                     'cur' => (string) ($l['price']['currency_code'] ?? ''), 'shop_id' => (int) $l['shop_id'], 'digital' => ($l['listing_type'] ?? '') === 'download',
                     'vintage' => !$vintageStore && preg_match('~^(before_|19[0-9]0s|19[0-9]0_|200[0-6])~', (string) ($l['when_made'] ?? ''))];
        }
        // brand / character items and vintage resale are not something this seller can list: leave them out
        $ls = array_values(array_filter($ls, fn($x) => !scan_risky($x['title']) && !$x['vintage']));
        $phys = array_values(array_filter($ls, fn($x) => !$x['digital']));   // compare physical with physical (PDF/SVG patterns are another market)
        if ($digitalStore === false && count($phys) >= 5) { $ls = $phys; }
        // only listings that really are this product count (Etsy search also returns loose matches)
        $qw = array_values(array_unique(array_map($stem, array_filter(preg_split('~[^\p{L}\p{N}]+~u', $q), fn($w) => mb_strlen($w) > 2 && !in_array($w, ['and', 'for', 'the', 'with', 'set', 'gift', 'gifts', 'cute', 'tiny', 'mini', 'small', 'handmade'], true)))));
        $need = max(1, (int) ceil(count($qw) * 0.6));
        $rel = array_values(array_filter($ls, function ($x) use ($qw, $need, $words, $nicheP) {
            $tw = $words($x['title']);
            return count(array_intersect($qw, $tw)) >= $need && (!$nicheP || array_intersect($nicheP, $tw));   // same product AND same niche
        }));
        $i['relevant'] = count($rel) . '/' . count($ls);
        $i['confidence'] = count($rel) >= 5 ? 'ok' : 'low';   // too few real matches: the numbers are only a rough guide
        if (count($rel) >= 5) { $ls = $rel; }
        usort($ls, fn($a, $b) => $b['fpd'] <=> $a['fpd']);
        $top = array_slice($ls, 0, 10);
        $fp = array_map(fn($x) => $x['fpd'], $top); sort($fp);
        $usd = array_values(array_filter(array_map(fn($x) => $x['cur'] === 'USD' ? $x['price'] : null, $top)));
        sort($usd);
        $new = array_filter($ls, fn($x) => $x['age'] <= 120 && $x['fav'] >= 10);   // listings < 4 months old that already took off
        $popular = count(array_filter($ls, fn($x) => $x['fav'] >= 100));
        $i['data'] = ['total' => (int) ($j['count'] ?? 0), 'demand' => $fp ? $fp[(int) floor(count($fp) / 2)] : 0,
                      'best_fpd' => $top[0]['fpd'] ?? 0, 'new_winners' => count($new), 'price_mid' => $usd ? $usd[(int) floor(count($usd) / 2)] : null,
                      'popular' => $popular, 'price_low' => $usd ? $usd[0] : null, 'price_high' => $usd ? end($usd) : null, 'top' => array_slice($top, 0, 4)];
        foreach (array_slice($top, 0, 3) as $x) { $shopIds[$x['shop_id']] = true; }
    }
    unset($i);

    // sales of the shops winning those searches (Etsy shares shop sales, not listing sales)
    $sp = [];
    foreach (array_slice(array_keys($shopIds), 0, 30) as $sid) { $sp[$sid] = '/application/shops/' . $sid; }
    $shops = $sp ? scan_etsy_multi($etsyKey, array_values($sp)) : [];
    $ids = [];
    foreach ($ideas as &$i) {
        if (!$i['data']) { continue; }
        foreach ($i['data']['top'] as &$x) {
            $s = $shops[$sp[$x['shop_id']] ?? ''] ?? null;
            $x['shop'] = $s['shop_name'] ?? ''; $x['shop_sales'] = isset($s['transaction_sold_count']) ? (int) $s['transaction_sold_count'] : null;
            $ids[] = $x['id'];
        }
        unset($x);
    }
    unset($i);
    // photos of the winning listings
    $img = [];
    foreach (array_chunk(array_values(array_unique($ids)), 100) as $chunk) {
        try {
            $b = scan_etsy($etsyKey, '/application/listings/batch?includes=Images&listing_ids=' . implode(',', $chunk));
            foreach ((array) ($b['results'] ?? []) as $l) { $img[(int) $l['listing_id']] = $l['images'][0]['url_570xN'] ?? ($l['images'][0]['url_170x135'] ?? ''); }
        } catch (Throwable $e) { error_log('advisor images: ' . $e->getMessage()); }
    }

    // ---- 3. score in code: demand vs competition → speed to first orders ----
    foreach ($ideas as &$i) {
        $d = $i['data'];
        if (!$d) { $i['score'] = 0; $i['speed'] = 'unknown'; continue; }
        foreach ($d['top'] as &$x) { $x['image'] = $img[$x['id']] ?? ''; $x['fpd'] = round($x['fpd'], 2); $x['vpd'] = round($x['vpd'], 1); }
        unset($x);
        $demand = min(100, $d['demand'] * 40 + $d['best_fpd'] * 8 + $d['new_winners'] * 6);    // ~2.5 fav/day median = top demand
        $comp   = $d['total'] <= 0 ? 0 : min(100, log10($d['total']) * 20);                      // 100 results ≈ 40, 100k ≈ 100
        $d['demand_score'] = (int) round($demand);
        $d['competition_score'] = (int) round($comp);
        $i['score'] = (int) round(max(0, min(100, $demand * 0.65 + (100 - $comp) * 0.35)));
        if (($i['confidence'] ?? 'ok') === 'low') { $i['score'] = min($i['score'], 40); }
        $i['speed'] = $d['total'] < 30 ? 'untested' : ($i['score'] >= 55 ? 'fast' : ($i['score'] >= 35 ? 'medium' : 'slow'));
        $sales = array_values(array_filter(array_map(fn($x) => $x['shop_sales'], $d['top']), fn($v) => $v !== null));
        $d['proof'] = ['popular_listings' => $d['popular'] ?? 0, 'shops_1k_sales' => count(array_filter($sales, fn($v) => $v >= 1000)),
                       'max_shop_sales' => $sales ? max($sales) : null];
        // best seller = proven: several listings with 100+ favourites, or the shops winning it have 1,000+ sales
        $i['proven'] = ($i['confidence'] ?? 'ok') === 'ok' && in_array($i['speed'], ['fast', 'medium'], true)
                       && ($d['proof']['popular_listings'] >= 3 || $d['proof']['shops_1k_sales'] >= 2);
        $d['demand_label'] = $demand >= 55 ? 'High' : ($demand >= 25 ? 'Medium' : 'Low');
        $d['competition_label'] = $d['total'] < 3000 ? 'Low' : ($d['total'] < 25000 ? 'Medium' : 'High');
        $i['data'] = $d;
    }
    unset($i);
    $all = array_values($ideas);
    usort($all, fn($a, $b) => $b['score'] <=> $a['score']);
    $ranked = array_values(array_filter($all, fn($i) => !empty($i['proven'])));
    $notProven = array_map(fn($i) => ['query' => $i['query'], 'product' => $i['product'], 'score' => $i['score'],
        'why' => !$i['data'] ? 'No Etsy data' : (($i['confidence'] ?? 'ok') === 'low' ? 'Too few shops sell it yet: unproven'
               : (in_array($i['speed'], ['fast', 'medium'], true) ? 'Not enough sales proof (few popular listings or big shops)' : 'Low demand vs competition'))],
        array_values(array_filter($all, fn($i) => empty($i['proven']))));

    // ---- 4. the AI explains the data-ranked ideas ----
    $table = array_map(fn($i) => ['query' => $i['query'], 'product' => $i['product'], 'angle' => $i['angle'], 'score' => $i['score'], 'speed' => $i['speed'], 'data_confidence' => $i['confidence'] ?? 'ok',
        'results_on_etsy' => $i['data']['total'] ?? null, 'demand' => $i['data']['demand_label'] ?? null, 'median_favs_per_day_top10' => isset($i['data']) ? round($i['data']['demand'], 2) : null,
        'new_listings_taking_off' => $i['data']['new_winners'] ?? null, 'usd_price_low_mid_high' => isset($i['data']) ? [$i['data']['price_low'], $i['data']['price_mid'], $i['data']['price_high']] : null,
        'top_sellers' => array_map(fn($x) => $x['title'] . ' — ' . $x['fav'] . ' fav in ' . $x['age'] . ' days' . ($x['shop_sales'] !== null ? ', shop ' . $x['shop_sales'] . ' sales' : ''), $i['data']['top'] ?? [])], $ranked);
    $sys2 = "You are a top Etsy growth consultant. Today is {$today}. You get a seller's store profile and LIVE Etsy data for product ideas, "
          . "already ranked by a demand-vs-competition score. Only proven best sellers (popular listings / big shops) are included. Explain the data honestly and make it actionable. Rules: keep the given ranking; "
          . "cite the real numbers; never promise sales; no brands/characters/celebrities; plain, short sentences for a non-expert seller. "
          . "Everything you suggest (titles, tags, calendar, fixes) must stay inside THIS store's niche and product types — never another product category.";
    $u2 = "STORE: " . json_encode($store, JSON_UNESCAPED_UNICODE) . ($own ? "\nSHOP STATS: {$own['sales']} sales, {$own['reviews']} reviews, {$own['active']} active listings." : '')
        . "\n\nIDEAS WITH LIVE ETSY DATA (ranked):\n" . json_encode($table, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        . "\n\nReturn ONLY this JSON:\n"
        . '{"summary":"3-4 sentences: what this store is, its best direction, what to list first",'
        . '"picks":[{"query":string (same as input),"why":"why it fits THIS store + what the data shows","stand_out":"how to make it different from the top sellers","price":"suggested price range in USD","title":"ready Etsy title, 14 words or fewer, US spelling, no brands","tags":[5 strings, max 20 chars]}] (one per idea, same order),'
        . '"store_fixes":[{"fix":string,"why":string,"priority":"high|medium|low"}] (4-7, from what the screenshots show: banner, sections, photos, prices, titles, reviews, about),'
        . '"calendar":[{"when":"month or date","event":string,"what_to_list":string}] (next 3 months of the Etsy calendar that fit this store),'
        . '"avoid":[{"product":string,"why":string}] (0-3: low-demand or risky items seen in the store or ideas)}';
    if ($provider !== 'anthropic') { $u2 .= "\nReturn ONLY the raw JSON, no code fences."; }
    $r2 = [];
    try {
        $r2 = scan_ask($client, $sys2, $u2, ['max_tokens' => 7000], fn($j) => !empty($j['summary']) && is_array($j['picks'] ?? null), 'advisor-explain');
    } catch (Throwable $e) { error_log('advisor explain: ' . $e->getMessage()); }
    $byQ = [];
    foreach ((array) ($r2['picks'] ?? []) as $p) { if (is_array($p)) { $byQ[mb_strtolower(trim((string) ($p['query'] ?? '')))] = $p; } }
    foreach ($ranked as $k => &$i) {
        $p = $byQ[$i['query']] ?? ((array) ($r2['picks'][$k] ?? []));
        $tags = array_values(array_filter(array_map(fn($t) => mb_strtolower(trim((string) $t)), (array) ($p['tags'] ?? [])), fn($t) => $t !== '' && mb_strlen($t) <= 20 && !scan_ip_word($t)));
        $title = trim((string) ($p['title'] ?? ''));
        $i += ['why' => (string) ($p['why'] ?? ''), 'stand_out' => (string) ($p['stand_out'] ?? ''), 'price' => (string) ($p['price'] ?? ''),
               'title' => scan_ip_word($title) ? '' : mb_substr($title, 0, 140), 'tags' => array_slice($tags, 0, 5)];
    }
    unset($i);
    $list = fn($k, $f) => array_values(array_filter((array) ($r2[$k] ?? []), fn($x) => is_array($x) && !empty($x[$f])));
    return ['store' => $store, 'own' => $own, 'summary' => (string) ($r2['summary'] ?? ''), 'ideas' => $ranked, 'not_proven' => $notProven,
            'unsafe' => array_values(array_unique((array) ($store['ideas_unsafe'] ?? []))),
            'store_fixes' => $list('store_fixes', 'fix'), 'calendar' => $list('calendar', 'event'), 'avoid' => $list('avoid', 'product'),
            'explained' => !empty($r2), 'date' => $today];
}

/** Etsy policy risk in a product idea or listing title: IP, other people's images, mature, drugs, weapons, medical, replicas. */
function scan_risky(string $s): bool {
    return scan_ip_word($s) || (bool) preg_match('~\b(fan ?art|inspired by|dupe|replica|bootleg|unofficial|celebrity|movie poster|album cover|'
        . 'weed|420|stoner|cannabis|marijuana|cbd|thc|kratom|vape|bong|smoking|tobacco|cigar\w*|liquor|whiskey|vodka|'
        . 'naked|nude|nudes|sexy|nsfw|erotic|xxx|porn\w*|penis|boobs?|dildo|fetish|bdsm|fuck\w*|shit\w*|bitch|'
        . '(?<!glue )(?<!heat )(?<!nail )(?<!staple )(?<!water )guns?|ammo|ammunition|rifle|pistol|switchblade|brass knuckles|'
        . 'cures?|heals?|healing|anti[ -]?anxiety|detox|fda|teething|weighted sleep|baby sleep sack)\b~iu', $s);
}

/** True when the text names a well-known brand / character / franchise (Etsy IP risk). */
function scan_ip_word(string $s): bool {
    return (bool) preg_match('~\b(stanley|disney|marvel|nike|adidas|louis vuitton|chanel|gucci|barbie|taylor swift|swiftie|harry potter|pok[eé]mon|pikachu|hello kitty|sanrio|bluey|starbucks|yeti|cricut|lego|nfl|nba|mlb|star wars|minecraft|fortnite|grogu|baby yoda|mickey|minnie|spider-?man|batman|superman|squishmallow|lilo (and|&) stitch|labubu|sonic|super mario|zelda|hogwarts|sesame street|peppa pig|paw patrol|cocomelon|simpsons|looney|snoopy|peanuts gang|care bears?|my little pony|transformers|hot wheels|air jordans?|crocs|owala)\b~iu', $s);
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
    $body = curl_exec($ch);
    if ($body === false || in_array((int) curl_getinfo($ch, CURLINFO_HTTP_CODE), [500, 502, 503], true)) { usleep(800000); $body = curl_exec($ch); }   // one retry on a network blip
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($body === false) { throw new RuntimeException('could not reach Etsy (' . $err . ')'); }
    $j = json_decode((string) $body, true);
    if ($status === 404) { throw new RuntimeException('listing not found (deleted, private or a wrong link)'); }
    if ($status === 401 || $status === 403) { throw new RuntimeException('the Etsy API key was rejected'); }
    if ($status === 429) { throw new RuntimeException('rate limit hit — try again in a minute'); }
    if ($status < 200 || $status >= 300) { throw new RuntimeException('error ' . $status . ' ' . ($j['error'] ?? '')); }
    return is_array($j) ? $j : [];
}

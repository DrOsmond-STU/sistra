<?php
declare(strict_types=1);

/**
 * Sebaran penayangan: di media berita mana saja sebuah naskah dimuat (nama + URL), di akun medsos apa saja
 * (X, Instagram, Facebook, TikTok, YouTube, Threads — jumlah dan rincian akun), serta di kanal web 39 wilayah.
 * Satu bentuk respons untuk satu naskah maupun agregat (per isu/provinsi/periode) agar dipakai di semua fitur berinfo tayang.
 */
const SPREAD_PLATFORMS = ['x' => 'X', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'threads' => 'Threads'];
const SPREAD_MEDIA_TYPES = ['daring' => 'Daring', 'cetak' => 'Cetak', 'tv' => 'Televisi', 'radio' => 'Radio'];
const SPREAD_LINKS_PER_ITEM = 5;

function migrate_spread(): void
{
    db()->exec(<<<SQL
CREATE TABLE IF NOT EXISTS media_pickups (id INTEGER PRIMARY KEY, draft_id INTEGER NOT NULL, partner_id INTEGER NOT NULL, url TEXT NOT NULL DEFAULT '', headline TEXT NOT NULL DEFAULT '',
  published_at TEXT, source TEXT NOT NULL DEFAULT 'manual', created_by INTEGER, created_at TEXT NOT NULL, UNIQUE (draft_id, partner_id));
CREATE INDEX IF NOT EXISTS ix_pickups_draft ON media_pickups(draft_id);
CREATE INDEX IF NOT EXISTS ix_pickups_partner ON media_pickups(partner_id);
SQL);
    add_col('media_partners', 'url', "TEXT NOT NULL DEFAULT ''");
}

function spread_slug(string $s, int $max = 60): string
{
    $s = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '-', $s), '-'));
    return $s === '' ? 'berita' : rtrim(substr($s, 0, $max), '-');
}

function spread_http(?string $u): ?string { return $u !== null && preg_match('#^https?://[^\s]+$#i', $u) ? $u : null; }

// ------------------------------------------------------------------------------------------------ data contoh
/** Melengkapi data contoh sebaran penayangan; aman diulang dan hanya menambah yang belum ada. */
function seed_spread(): void
{
    $nowTs = microtime(true);
    $op = (int)(val("SELECT id FROM users WHERE username = 'operator'") ?: val('SELECT MIN(id) FROM users'));
    $ed = (int)(val("SELECT id FROM users WHERE username = 'redaktur'") ?: $op);

    // 1. alamat situs media mitra
    $used = array_column(all("SELECT url FROM media_partners WHERE url <> ''"), 'url', 'url');
    foreach (all("SELECT id, name FROM media_partners WHERE url IS NULL OR url = '' ORDER BY id") as $m) {
        $slug = spread_slug((string)preg_replace('/\s*\(contoh\)\s*/i', '', (string)$m['name']), 50);
        $u = "https://$slug.contoh.invalid";
        if (isset($used[$u])) $u = "https://$slug-{$m['id']}.contoh.invalid";
        $used[$u] = $u;
        q('UPDATE media_partners SET url = ? WHERE id = ?', [$u, $m['id']]);
    }

    // 2. distribusi kanal web: naskah ditarik → distribusinya ikut ditarik; naskah tayang selalu punya penayangan di kanal
    q("UPDATE distributions SET status = 'ditarik',
         taken_down_at = COALESCE(taken_down_at, (SELECT d.updated_at FROM drafts d WHERE d.id = distributions.draft_id)),
         takedown_reason = CASE WHEN takedown_reason IS NULL OR takedown_reason = '' THEN 'Naskah ditarik dari penayangan (contoh)' ELSE takedown_reason END
       WHERE status = 'terkirim' AND draft_id IN (SELECT id FROM drafts WHERE status = 'ditarik')");
    $chan = all("SELECT id, code, type, province_code, health FROM channels WHERE active = 1 AND type IN ('nasional', 'provinsi') ORDER BY id");
    $nas = null; $chProv = []; $provList = [];
    foreach ($chan as $c) { if ($c['type'] === 'nasional') $nas ??= $c; else { $chProv[$c['province_code']] = $c; $provList[] = $c; } }
    $tayang = all("SELECT id, title, published_at, province_code, issue_id FROM drafts WHERE status = 'tayang' ORDER BY id");
    if ($nas) foreach ($tayang as $d) {
        if (val("SELECT 1 FROM distributions WHERE draft_id = ? AND status = 'terkirim'", [$d['id']])) continue;
        $pick = [$nas];
        if ($d['province_code'] && isset($chProv[$d['province_code']])) $pick[] = $chProv[$d['province_code']];
        elseif ($provList) for ($k = 0, $n = 3 + $d['id'] % 9; $k < $n; $k++) $pick[] = $provList[($d['id'] * 7 + $k * 3) % count($provList)];
        $sentTs = min($nowTs - 120, (float)ts_from_iso((string)($d['published_at'] ?: now_iso())));
        foreach ($pick as $c) {
            if (val('SELECT 1 FROM distributions WHERE draft_id = ? AND channel_id = ?', [$d['id'], $c['id']])) continue;
            $fail = $c['health'] === 'gangguan' && $d['id'] % 2 === 0;
            $views = $fail ? 0 : (($c['type'] === 'nasional' ? 8 : 1) * (400 + ($d['id'] * 131 + $c['id'] * 57) % 6600));
            insert('distributions', ['draft_id' => $d['id'], 'channel_id' => $c['id'], 'status' => $fail ? 'gagal' : 'terkirim', 'sent_at' => $fail ? null : iso_from_ts($sentTs + 30 + $c['id'] * 7),
                'error' => $fail ? 'Kanal tidak merespons (gangguan)' : null, 'url' => $fail ? null : 'https://contoh.invalid/' . strtolower($c['code']) . "/naskah-{$d['id']}", 'views' => $views,
                'clicks' => intdiv($views * (15 + $d['id'] % 45), 1000), 'shares' => intdiv($views * (2 + $d['id'] % 8), 1000), 'created_by' => $op, 'created_at' => iso_from_ts($sentTs),
                'sync_ms' => $fail ? null : 600 + ($d['id'] * 37) % 4000, 'uniques' => (int)($views * 0.7), 'avg_time_sec' => 40 + ($d['id'] * 13) % 130, 'comments' => intdiv($views, 500)]);
        }
    }

    // 3. unggahan medsos resmi: setiap naskah tayang tersebar ke 3–7 akun di berbagai platform
    $accs = all('SELECT id, platform, scope, province_code FROM social_accounts WHERE active = 1 ORDER BY id');
    $nasP = []; $provP = []; $allP = [];
    foreach ($accs as $a) {
        $allP[$a['platform']][] = $a;
        if ($a['scope'] === 'nasional') $nasP[$a['platform']][] = $a;
        elseif ($a['province_code']) $provP[$a['province_code']][$a['platform']][] = $a;
    }
    $plats = array_keys(SPREAD_PLATFORMS);
    foreach ($tayang as $d) {
        $have = array_column(all("SELECT account_id FROM post_tasks WHERE draft_id = ? AND status = 'diunggah'", [$d['id']]), 'account_id', 'account_id');
        $target = 3 + $d['id'] % 5; $n = count($have);
        $pubTs = (float)ts_from_iso((string)($d['published_at'] ?: now_iso()));
        for ($k = 0; $k < count($plats) * 2 && $n < $target; $k++) {
            $p = $plats[($d['id'] + $k) % count($plats)];
            $pool = $d['province_code'] ? ($provP[$d['province_code']][$p] ?? $nasP[$p] ?? []) : (array_merge($nasP[$p] ?? [], $allP[$p] ?? []));
            if (!$pool) continue;
            $a = $pool[($d['id'] * 5 + $k) % count($pool)];
            if (isset($have[$a['id']])) continue;
            $have[$a['id']] = $a['id']; $n++;
            $at = min($nowTs - 120, $pubTs + 600 * ($n + 1) + ($a['id'] % 17) * 60);
            $reach = (3 + ($d['id'] * 17 + $k * 31) % 250) * 1000;
            insert('post_tasks', ['draft_id' => $d['id'], 'account_id' => $a['id'], 'planned_at' => iso_from_ts($at - 300), 'caption' => $d['title'], 'status' => 'diunggah', 'assignee_id' => $op,
                'posted_url' => "https://contoh.invalid/post/s{$d['id']}-$n", 'posted_at' => iso_from_ts($at), 'posted_by' => $op, 'reach' => $reach, 'engagement' => intdiv($reach * (20 + ($d['id'] + $k) % 70), 1000),
                'impressions' => (int)($reach * 1.6), 'created_by' => $ed, 'created_at' => iso_from_ts($at - 3600)]);
        }
    }

    // 4. kolaborasi mitra/KOL ditautkan ke naskah tayang satu isu dengan kampanyenya
    $byIssue = [];
    foreach ($tayang as $d) $byIssue[$d['issue_id']][] = $d['id'];
    $allIds = array_column($tayang, 'id');
    foreach (all('SELECT c.id, cp.issue_id FROM partner_collabs c LEFT JOIN campaigns cp ON cp.id = c.campaign_id WHERE c.draft_id IS NULL ORDER BY c.id') as $i => $c) {
        $list = ($c['issue_id'] && !empty($byIssue[$c['issue_id']])) ? $byIssue[$c['issue_id']] : $allIds;
        if ($list) q('UPDATE partner_collabs SET draft_id = ? WHERE id = ?', [$list[$i % count($list)], $c['id']]);
    }

    // 5. pemuatan di media berita (nama + URL) — pengunduh paket pers lebih dulu, sisanya dari pantauan media
    $partners = all("SELECT id, name, type, province_code, url FROM media_partners WHERE active = 1 AND url <> '' ORDER BY id");
    if (!$partners) return;
    $pById = array_column($partners, null, 'id'); $pByProv = [];
    foreach ($partners as $m) if ($m['province_code']) $pByProv[$m['province_code']][] = $m;
    $dl = [];
    foreach (all('SELECT DISTINCT k.draft_id, x.partner_id FROM press_downloads x JOIN press_packs k ON k.id = x.pack_id WHERE x.partner_id IS NOT NULL ORDER BY x.id') as $r) $dl[$r['draft_id']][] = (int)$r['partner_id'];
    $pre = ['tv' => 'Laporan: ', 'radio' => 'Info Siaran: ', 'cetak' => 'Hari Ini: ', 'daring' => ''];
    foreach ($tayang as $d) {
        if (val('SELECT 1 FROM media_pickups WHERE draft_id = ?', [$d['id']])) continue;
        $want = $d['province_code'] ? 2 + $d['id'] % 4 : 3 + $d['id'] % 6;
        $chosen = [];
        foreach ($dl[$d['id']] ?? [] as $pid) if (isset($pById[$pid]) && count($chosen) < $want) $chosen[$pid] = 'paket_pers';
        $pool = ($d['province_code'] ? array_merge($pByProv[$d['province_code']] ?? [], $partners) : $partners);
        for ($k = 0, $m = count($pool); count($chosen) < $want && $k < $m * 2; $k++) {
            $c = $pool[($d['id'] * 13 + $k * ($d['province_code'] ? 1 : 7)) % $m];
            $chosen[$c['id']] ??= 'pantauan';
        }
        $pubTs = (float)ts_from_iso((string)($d['published_at'] ?: now_iso()));
        $k = 0;
        foreach ($chosen as $pid => $src) {
            $m = $pById[$pid]; $k++;
            $at = iso_from_ts(min($nowTs - 300, $pubTs + 3600 * (1 + $k * 3 + $d['id'] % 5)));
            insert('media_pickups', ['draft_id' => $d['id'], 'partner_id' => $pid, 'url' => rtrim((string)$m['url'], '/') . '/berita/' . spread_slug((string)$d['title']) . '-' . $d['id'],
                'headline' => mb_substr(($pre[$m['type']] ?? '') . $d['title'], 0, 300), 'published_at' => $at, 'source' => $src, 'created_by' => $op, 'created_at' => $at]);
        }
    }
}

// ------------------------------------------------------------------------------------------------ kueri
/** Himpunan naskah yang dihitung: satu naskah (draft_id) atau semua naskah tayang menurut isu/provinsi/periode. @return array{0:string,1:array} */
function spread_scope(): array
{
    $w = []; $p = [];
    $did = qparam('draft_id') !== null ? qint('draft_id', 0, 1, PHP_INT_MAX) : 0;
    if ($did) { $w[] = 'd.id = ?'; $p[] = $did; }
    else {
        $w[] = "d.status = 'tayang'";
        if (qparam('issue_id') !== null) { $w[] = 'd.issue_id = ?'; $p[] = qint('issue_id', 0, 1, PHP_INT_MAX); }
        if (($pv = (string)qparam('province', '')) !== '') { if (!isset(PROVINCES[$pv])) fail(422, 'Kode provinsi tidak dikenal'); $w[] = 'd.province_code = ?'; $p[] = $pv; }
        if (($days = qint('days', 0, 0, 3650)) > 0) { $w[] = 'd.published_at >= ?'; $p[] = iso_from_ts(microtime(true) - $days * 86400); }
        foreach (['since' => '>=', 'until' => '<='] as $k => $op) {
            $v = (string)qparam($k, '');
            if ($v === '') continue;
            if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $v)) fail(422, "Parameter $k harus berupa tanggal");
            $w[] = "d.published_at $op ?"; $p[] = $k === 'until' && strlen($v) === 10 ? $v . 'T23:59:59.999999Z' : $v;
        }
    }
    return ['SELECT d.id FROM drafts d WHERE ' . implode(' AND ', $w), $p];
}

function spread_group(array $rows, string $key, int $max = SPREAD_LINKS_PER_ITEM): array
{
    $out = [];
    foreach ($rows as $r) { $k = $r[$key]; if (count($out[$k] ?? []) < $max) $out[$k][] = ['url' => spread_http($r['url'] ?? null), 'headline' => $r['headline'] ?? null, 'at' => $r['at'] ?? null,
        'draft_id' => (int)$r['draft_id'], 'draft_title' => $r['title'] ?? null, 'reach' => isset($r['reach']) ? (int)$r['reach'] : null, 'views' => isset($r['views']) ? (int)$r['views'] : null]; }
    return $out;
}

function spread_data(string $sc, array $sp): array
{
    $draftN = (int)val("SELECT COUNT(*) FROM ($sc)", $sp);

    // media berita
    $tot = one("SELECT COUNT(DISTINCT partner_id) media, COUNT(*) pickups FROM media_pickups WHERE draft_id IN ($sc)", $sp) ?: ['media' => 0, 'pickups' => 0];
    $types = array_column(all("SELECT m.type, COUNT(DISTINCT m.id) media, COUNT(*) pickups FROM media_pickups p JOIN media_partners m ON m.id = p.partner_id WHERE p.draft_id IN ($sc) GROUP BY m.type", $sp), null, 'type');
    $mrows = all("SELECT m.id, m.name, m.type, m.province_code, m.url, COUNT(*) pickups, MAX(p.published_at) last_at FROM media_pickups p JOIN media_partners m ON m.id = p.partner_id
                  WHERE p.draft_id IN ($sc) GROUP BY m.id ORDER BY pickups DESC, m.name LIMIT 300", $sp);
    $mlinks = spread_group(all("SELECT p.partner_id, p.url, p.headline, p.published_at at, p.draft_id, d.title FROM media_pickups p JOIN drafts d ON d.id = p.draft_id
                                WHERE p.draft_id IN ($sc) ORDER BY p.published_at DESC LIMIT 8000", $sp), 'partner_id');
    $media = [
        'count' => (int)$tot['media'], 'pickups' => (int)$tot['pickups'],
        'by_type' => array_map(fn($t, $l) => ['type' => $t, 'label' => $l, 'media' => (int)($types[$t]['media'] ?? 0), 'pickups' => (int)($types[$t]['pickups'] ?? 0)], array_keys(SPREAD_MEDIA_TYPES), SPREAD_MEDIA_TYPES),
        'items' => array_map(fn($m) => ['id' => (int)$m['id'], 'name' => $m['name'], 'type' => $m['type'], 'type_label' => SPREAD_MEDIA_TYPES[$m['type']] ?? $m['type'], 'province_name' => $m['province_code'] ? province_name($m['province_code']) : null,
            'url' => spread_http($m['url']), 'pickups' => (int)$m['pickups'], 'last_at' => $m['last_at'], 'links' => $mlinks[$m['id']] ?? []], $mrows),
    ];

    // media sosial: akun resmi (post_tasks diunggah) + mitra/KOL (partner_collabs)
    $arows = all("SELECT a.id, a.platform, a.handle, a.name, a.url, a.followers, a.province_code, COUNT(*) posts, MAX(t.posted_at) last_at, COALESCE(SUM(t.reach), 0) reach
                  FROM post_tasks t JOIN social_accounts a ON a.id = t.account_id WHERE t.status = 'diunggah' AND t.draft_id IN ($sc) GROUP BY a.id ORDER BY posts DESC, a.followers DESC LIMIT 1500", $sp);
    $alinks = spread_group(all("SELECT t.account_id, t.posted_url url, t.posted_at at, t.reach, t.draft_id, d.title FROM post_tasks t JOIN drafts d ON d.id = t.draft_id
                                WHERE t.status = 'diunggah' AND t.draft_id IN ($sc) ORDER BY t.posted_at DESC LIMIT 8000", $sp), 'account_id');
    $krows = all("SELECT p.id, p.platform, p.handle, p.name, p.followers, p.province_code, COUNT(*) posts, MAX(c.posted_at) last_at, COALESCE(SUM(c.reach), 0) reach
                  FROM partner_collabs c JOIN partners p ON p.id = c.partner_id WHERE c.draft_id IN ($sc) GROUP BY p.id ORDER BY posts DESC, p.followers DESC LIMIT 800", $sp);
    $klinks = spread_group(all("SELECT c.partner_id, c.url, c.posted_at at, c.reach, c.draft_id, d.title FROM partner_collabs c JOIN drafts d ON d.id = c.draft_id
                                WHERE c.draft_id IN ($sc) ORDER BY c.posted_at DESC LIMIT 4000", $sp), 'partner_id');
    $by = [];
    foreach (SPREAD_PLATFORMS as $k => $l) $by[$k] = ['platform' => $k, 'label' => $l, 'posts' => 0, 'accounts' => 0, 'official' => 0, 'partner' => 0, 'reach' => 0, 'items' => []];
    foreach ($arows as $a) {
        if (!isset($by[$a['platform']])) continue;
        $b = &$by[$a['platform']]; $b['posts'] += (int)$a['posts']; $b['accounts']++; $b['official']++; $b['reach'] += (int)$a['reach'];
        $b['items'][] = ['key' => 'a' . $a['id'], 'kind' => 'resmi', 'handle' => $a['handle'], 'name' => $a['name'], 'url' => spread_http($a['url']), 'followers' => (int)$a['followers'],
            'province_name' => $a['province_code'] ? province_name($a['province_code']) : null, 'posts' => (int)$a['posts'], 'reach' => (int)$a['reach'], 'last_at' => $a['last_at'], 'links' => $alinks[$a['id']] ?? []];
        unset($b);
    }
    foreach ($krows as $a) {
        if (!isset($by[$a['platform']])) continue;
        $b = &$by[$a['platform']]; $b['posts'] += (int)$a['posts']; $b['accounts']++; $b['partner']++; $b['reach'] += (int)$a['reach'];
        $b['items'][] = ['key' => 'k' . $a['id'], 'kind' => 'mitra', 'handle' => $a['handle'], 'name' => $a['name'], 'url' => null, 'followers' => (int)$a['followers'],
            'province_name' => $a['province_code'] ? province_name($a['province_code']) : null, 'posts' => (int)$a['posts'], 'reach' => (int)$a['reach'], 'last_at' => $a['last_at'], 'links' => $klinks[$a['id']] ?? []];
        unset($b);
    }
    foreach ($by as &$b) usort($b['items'], fn($x, $y) => [$y['posts'], $y['followers']] <=> [$x['posts'], $x['followers']]);
    unset($b);
    $social = ['posts' => array_sum(array_column($by, 'posts')), 'accounts' => array_sum(array_column($by, 'accounts')), 'reach' => array_sum(array_column($by, 'reach')), 'by_platform' => array_values($by)];

    // kanal web 39 wilayah
    $wt = one("SELECT COUNT(DISTINCT channel_id) channels, COUNT(*) deliveries, COALESCE(SUM(views), 0) views FROM distributions WHERE status = 'terkirim' AND draft_id IN ($sc)", $sp) ?: ['channels' => 0, 'deliveries' => 0, 'views' => 0];
    $wrows = all("SELECT c.id, c.code, c.name, c.type, c.province_code, c.url, COUNT(*) deliveries, COALESCE(SUM(x.views), 0) views, MAX(x.sent_at) last_at FROM distributions x JOIN channels c ON c.id = x.channel_id
                  WHERE x.status = 'terkirim' AND x.draft_id IN ($sc) GROUP BY c.id ORDER BY deliveries DESC, c.name LIMIT 100", $sp);
    $wlinks = spread_group(all("SELECT x.channel_id, x.url, x.sent_at at, x.views, x.draft_id, d.title FROM distributions x JOIN drafts d ON d.id = x.draft_id
                                WHERE x.status = 'terkirim' AND x.draft_id IN ($sc) ORDER BY x.sent_at DESC LIMIT 6000", $sp), 'channel_id');
    $web = ['channels' => (int)$wt['channels'], 'deliveries' => (int)$wt['deliveries'], 'views' => (int)$wt['views'],
        'items' => array_map(fn($c) => ['id' => (int)$c['id'], 'code' => $c['code'], 'name' => $c['name'], 'type' => $c['type'], 'province_name' => $c['province_code'] ? province_name($c['province_code']) : null,
            'url' => spread_http($c['url']), 'deliveries' => (int)$c['deliveries'], 'views' => (int)$c['views'], 'last_at' => $c['last_at'], 'links' => $wlinks[$c['id']] ?? []], $wrows)];
    return ['drafts' => $draftN, 'media' => $media, 'social' => $social, 'web' => $web];
}

function register_routes_spread(Router $r): void
{
    $r->add('GET', '/api/spread', function () {
        current_user();
        [$sc, $sp] = spread_scope();
        send_json(spread_data($sc, $sp));
    });
    // hitungan ringkas untuk daftar naskah: /api/spread/counts?ids=1,2,3
    $r->add('GET', '/api/spread/counts', function () {
        current_user();
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)qparam('ids', ''))), fn($i) => $i > 0))), 0, 200);
        if (!$ids) { send_json((object)[]); return; }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        foreach ($ids as $i) $out[$i] = ['media' => 0, 'web' => 0, 'social_total' => 0, 'social' => array_fill_keys(array_keys(SPREAD_PLATFORMS), 0)];
        foreach (all("SELECT draft_id, COUNT(*) n FROM media_pickups WHERE draft_id IN ($in) GROUP BY draft_id", $ids) as $x) $out[$x['draft_id']]['media'] = (int)$x['n'];
        foreach (all("SELECT draft_id, COUNT(*) n FROM distributions WHERE status = 'terkirim' AND draft_id IN ($in) GROUP BY draft_id", $ids) as $x) $out[$x['draft_id']]['web'] = (int)$x['n'];
        foreach (all("SELECT t.draft_id, a.platform, COUNT(*) n FROM post_tasks t JOIN social_accounts a ON a.id = t.account_id WHERE t.status = 'diunggah' AND t.draft_id IN ($in) GROUP BY t.draft_id, a.platform", $ids) as $x) {
            if (isset($out[$x['draft_id']]['social'][$x['platform']])) { $out[$x['draft_id']]['social'][$x['platform']] += (int)$x['n']; $out[$x['draft_id']]['social_total'] += (int)$x['n']; }
        }
        foreach (all("SELECT c.draft_id, p.platform, COUNT(*) n FROM partner_collabs c JOIN partners p ON p.id = c.partner_id WHERE c.draft_id IN ($in) GROUP BY c.draft_id, p.platform", $ids) as $x) {
            if (isset($out[$x['draft_id']]['social'][$x['platform']])) { $out[$x['draft_id']]['social'][$x['platform']] += (int)$x['n']; $out[$x['draft_id']]['social_total'] += (int)$x['n']; }
        }
        send_json($out);
    });
}

/** Bagian "Sebaran penayangan" untuk berkas DOCX laporan berkala pada rentang [$from, $to). */
function spread_report_docx(string $from, string $to): string
{
    $s = spread_data("SELECT d.id FROM drafts d WHERE d.status = 'tayang' AND d.published_at >= ? AND d.published_at < ?", [$from, $to]);
    $n = fn($v) => number_format((int)$v, 0, ',', '.');
    $xml = docx_p('Sebaran penayangan', true, 26)
        . docx_p("Dari {$n($s['drafts'])} naskah tayang pada periode ini: dimuat di {$n($s['media']['count'])} media berita ({$n($s['media']['pickups'])} pemuatan), "
            . "{$n($s['social']['posts'])} unggahan di {$n($s['social']['accounts'])} akun media sosial, dan {$n($s['web']['channels'])} kanal web ({$n($s['web']['deliveries'])} penayangan).")
        . docx_table(['Media sosial', 'Akun', 'Unggahan'], array_map(fn($p) => [$p['label'], $n($p['accounts']), $n($p['posts'])], $s['social']['by_platform']))
        . docx_table(['Jenis media berita', 'Media', 'Pemuatan'], array_map(fn($t) => [$t['label'], $n($t['media']), $n($t['pickups'])], $s['media']['by_type']));
    if ($s['media']['items'])
        $xml .= docx_p('Media berita yang memuat (30 teratas)', true, 22)
            . docx_table(['Media', 'Jenis', 'Alamat situs', 'Pemuatan'], array_map(fn($m) => [$m['name'], $m['type_label'], (string)($m['url'] ?? '-'), $n($m['pickups'])], array_slice($s['media']['items'], 0, 30)));
    return $xml;
}

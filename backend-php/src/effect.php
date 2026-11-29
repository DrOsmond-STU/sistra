<?php
declare(strict_types=1);

/**
 * Laporan efektivitas & dampak sebaran konten: jangkauan, keterlibatan, dan efektivitas per kanal (web, medsos per platform,
 * mitra/KOL, media berita), per isu, per format, dan per wilayah, tren harian, naskah terbaik, serta temuan & rekomendasi.
 * Cakupan naskah mengikuti spread_scope() (isu/provinsi/periode); metrik berasal dari data pengiriman nyata di basis data.
 */
const EFFECT_METHOD = [
    'Jangkauan' => 'Pembaca unik kanal web + jangkauan unggahan akun resmi + jangkauan unggahan mitra/KOL. Media berita dilaporkan terpisah sebagai potensi jangkauan (perkiraan audiens, dapat tumpang tindih) dan tidak dijumlahkan.',
    'Keterlibatan' => 'Klik + bagikan + komentar kanal web, ditambah interaksi (suka, komentar, bagikan) unggahan akun resmi dan mitra/KOL.',
    'ER (tingkat keterlibatan)' => 'Keterlibatan dibagi jangkauan. CTR web = klik dibagi tayangan.',
    'IEKP' => '25% jangkauan (target 500 rb) + 20% keterlibatan (ER 5% = 100) + 25% sentimen + 15% kecepatan respons + 15% cakupan wilayah (metodologi S59).',
    'Sentimen' => 'Proporsi komentar positif/negatif pada isu yang sama; pergeseran dibandingkan periode sebelumnya dengan panjang sama (uji dua proporsi, S57). Komentar belum terhubung ke satu naskah/kanal, sehingga dilaporkan per isu.',
    'Catatan data' => 'Data contoh bersifat sintetis. Perkiraan audiens media berita adalah angka perkiraan, bukan hasil pengukuran.',
];

function migrate_effect(): void
{
    add_col('media_partners', 'audience', 'INTEGER NOT NULL DEFAULT 0');
}

/** Perkiraan audiens bulanan media contoh (deterministik per jenis dan nomor), sekali jalan. */
function seed_effect(): void
{
    $range = ['daring' => [60000, 2400000], 'cetak' => [8000, 320000], 'tv' => [150000, 3200000], 'radio' => [25000, 900000]];
    foreach (all('SELECT id, type FROM media_partners WHERE audience = 0') as $m) {
        [$lo, $hi] = $range[$m['type']] ?? [10000, 500000];
        $f = ((($m['id'] * 2654435761) >> 4) % 1000) / 1000; // sebaran merata deterministik
        q('UPDATE media_partners SET audience = ? WHERE id = ?', [(int)(round(($lo + ($hi - $lo) * $f * $f) / 1000) * 1000), $m['id']]);
    }
}

function effect_pct(float $x): float { return round($x * 100, 2); }

/** @return array{0:string,1:array} cakupan naskah; default 30 hari terakhir bila periode tidak ditentukan */
function effect_scope(): array
{
    if (qparam('days') === null && qparam('since') === null && qparam('until') === null) $_GET['days'] = '30';
    return spread_scope();
}

/**
 * @param array|null $opt {days,since,until,issue_id}; null = dibaca dari parameter permintaan (halaman Efektivitas & Dampak).
 *                        Laporan berkala memberi rentang eksplisit [since, until) agar tidak bergantung pada permintaan.
 */
function effect_data(string $sc, array $sp, ?array $opt = null): array
{
    static $schema = false;
    if (!$schema) { migrate_spread(); migrate_effect(); $schema = true; }
    $opt ??= ['days' => qint('days', 0, 0, 3650), 'since' => qparam('since'), 'until' => qparam('until'), 'issue_id' => qparam('issue_id') !== null ? qint('issue_id', 0, 1, PHP_INT_MAX) : null];
    $days = (int)($opt['days'] ?? 0);
    $since = null;
    if ($days > 0) $since = iso_from_ts(microtime(true) - $days * 86400);
    elseif (!empty($opt['since'])) $since = (string)$opt['since'];
    $until = !empty($opt['until']) ? (string)$opt['until'] . (strlen((string)$opt['until']) === 10 ? 'T23:59:59.999999Z' : '') : null;

    $drafts = all("SELECT id, title, format, issue_id, province_code, published_at FROM drafts WHERE id IN ($sc)", $sp);
    $D = [];
    foreach ($drafts as $d) $D[$d['id']] = $d + ['web_n' => 0, 'views' => 0, 'uniques' => 0, 'clicks' => 0, 'shares' => 0, 'comments' => 0, 'tv' => 0.0,
        'soc_n' => 0, 'soc_reach' => 0, 'soc_eng' => 0, 'kol_n' => 0, 'kol_reach' => 0, 'kol_eng' => 0, 'media_n' => 0, 'media_aud' => 0, 'platforms' => []];

    foreach (all("SELECT draft_id, COUNT(*) n, SUM(views) views, SUM(uniques) uniques, SUM(clicks) clicks, SUM(shares) shares, SUM(comments) comments, SUM(avg_time_sec * views) tv
                  FROM distributions WHERE status = 'terkirim' AND draft_id IN ($sc) GROUP BY draft_id", $sp) as $r)
        foreach (['views', 'uniques', 'clicks', 'shares', 'comments'] as $k) { $D[$r['draft_id']][$k] = (int)$r[$k]; $D[$r['draft_id']]['web_n'] = (int)$r['n']; $D[$r['draft_id']]['tv'] = (float)$r['tv']; }

    $plat = [];
    foreach (SPREAD_PLATFORMS as $k => $l) $plat[$k] = ['n' => 0, 'reach' => 0, 'eng' => 0, 'imp' => 0, 'accounts' => []];
    foreach (all("SELECT t.draft_id, t.account_id, a.platform, t.reach, t.engagement, t.impressions FROM post_tasks t JOIN social_accounts a ON a.id = t.account_id WHERE t.status = 'diunggah' AND t.draft_id IN ($sc)", $sp) as $r) {
        $x = &$D[$r['draft_id']]; $x['soc_n']++; $x['soc_reach'] += (int)$r['reach']; $x['soc_eng'] += (int)$r['engagement']; $x['platforms'][$r['platform']] = true; unset($x);
        if (isset($plat[$r['platform']])) { $p = &$plat[$r['platform']]; $p['n']++; $p['reach'] += (int)$r['reach']; $p['eng'] += (int)$r['engagement']; $p['imp'] += (int)$r['impressions']; $p['accounts'][$r['account_id']] = true; unset($p); }
    }
    $kol = ['n' => 0, 'reach' => 0, 'eng' => 0, 'partners' => []];
    foreach (all("SELECT c.draft_id, c.partner_id, p.platform, c.reach, c.engagement FROM partner_collabs c JOIN partners p ON p.id = c.partner_id WHERE c.draft_id IN ($sc)", $sp) as $r) {
        $x = &$D[$r['draft_id']]; $x['kol_n']++; $x['kol_reach'] += (int)$r['reach']; $x['kol_eng'] += (int)$r['engagement']; $x['platforms'][$r['platform']] = true; unset($x);
        $kol['n']++; $kol['reach'] += (int)$r['reach']; $kol['eng'] += (int)$r['engagement']; $kol['partners'][$r['partner_id']] = true;
    }
    $mtype = [];
    foreach (SPREAD_MEDIA_TYPES as $k => $l) $mtype[$k] = ['label' => $l, 'media' => [], 'pickups' => 0, 'potential' => 0];
    $mediaSeen = [];
    foreach (all("SELECT p.draft_id, p.partner_id, m.type, m.audience FROM media_pickups p JOIN media_partners m ON m.id = p.partner_id WHERE p.draft_id IN ($sc)", $sp) as $r) {
        $x = &$D[$r['draft_id']]; $x['media_n']++; $x['media_aud'] += (int)$r['audience']; unset($x);
        if (isset($mtype[$r['type']])) { $mtype[$r['type']]['pickups']++; $mtype[$r['type']]['media'][$r['partner_id']] = (int)$r['audience']; }
        $mediaSeen[$r['partner_id']] = (int)$r['audience'];
    }

    // ---- per naskah: jangkauan & keterlibatan
    foreach ($D as &$d) {
        $d['reach'] = $d['uniques'] + $d['soc_reach'] + $d['kol_reach'];
        $d['eng'] = $d['clicks'] + $d['shares'] + $d['comments'] + $d['soc_eng'] + $d['kol_eng'];
        $d['er'] = $d['reach'] > 0 ? $d['eng'] / $d['reach'] : 0.0;
    }
    unset($d);

    $sum = fn(string $k, ?array $rows = null) => array_sum(array_column($rows ?? $D, $k));
    $webReach = $sum('uniques'); $webEng = $sum('clicks') + $sum('shares') + $sum('comments');
    $socReach = $sum('soc_reach'); $socEng = $sum('soc_eng');
    $reach = $webReach + $socReach + $kol['reach']; $eng = $webEng + $socEng + $kol['eng'];
    $views = $sum('views'); $tvSum = $sum('tv');
    $potential = array_sum($mediaSeen);
    $share = fn(int $v) => $reach > 0 ? round($v / $reach, 4) : 0.0;

    $kpi = ['drafts' => count($D), 'reach' => $reach, 'engagement' => $eng, 'er' => $reach > 0 ? round($eng / $reach, 4) : 0.0,
        'web_views' => $views, 'web_uniques' => $webReach, 'web_ctr' => $views > 0 ? round($sum('clicks') / $views, 4) : 0.0, 'web_avg_time' => $views > 0 ? (int)round($tvSum / $views) : 0,
        'web_deliveries' => $sum('web_n'), 'social_posts' => $sum('soc_n'), 'social_reach' => $socReach, 'social_engagement' => $socEng,
        'social_er' => $socReach > 0 ? round($socEng / $socReach, 4) : 0.0, 'kol_posts' => $kol['n'], 'kol_reach' => $kol['reach'], 'kol_engagement' => $kol['eng'],
        'media_count' => count($mediaSeen), 'media_pickups' => $sum('media_n'), 'media_potential' => $potential,
        'drafts_with_media' => count(array_filter($D, fn($d) => $d['media_n'] > 0)), 'drafts_multichannel' => count(array_filter($D, fn($d) => $d['web_n'] > 0 && $d['soc_n'] > 0 && $d['media_n'] > 0))];

    // ---- per kanal
    $channels = [['key' => 'web', 'label' => 'Kanal web 39 wilayah', 'group' => 'web', 'items' => $sum('web_n'), 'unit' => 'penayangan', 'reach' => $webReach, 'engagement' => $webEng,
        'er' => $webReach > 0 ? round($webEng / $webReach, 4) : null, 'accounts' => null]];
    foreach (SPREAD_PLATFORMS as $k => $l) {
        $p = $plat[$k];
        $channels[] = ['key' => $k, 'label' => $l . ' (akun resmi)', 'group' => 'medsos', 'items' => $p['n'], 'unit' => 'unggahan', 'reach' => $p['reach'], 'engagement' => $p['eng'],
            'er' => $p['reach'] > 0 ? round($p['eng'] / $p['reach'], 4) : null, 'accounts' => count($p['accounts'])];
    }
    $channels[] = ['key' => 'kol', 'label' => 'Mitra / KOL', 'group' => 'mitra', 'items' => $kol['n'], 'unit' => 'unggahan', 'reach' => $kol['reach'], 'engagement' => $kol['eng'],
        'er' => $kol['reach'] > 0 ? round($kol['eng'] / $kol['reach'], 4) : null, 'accounts' => count($kol['partners'])];
    foreach ($channels as &$c) { $c['per_item'] = $c['items'] > 0 ? (int)round($c['reach'] / $c['items']) : 0; $c['share'] = $share($c['reach']); }
    unset($c);
    $mediaRows = array_map(fn($k, $t) => ['type' => $k, 'label' => $t['label'], 'media' => count($t['media']), 'pickups' => $t['pickups'], 'potential' => array_sum($t['media'])], array_keys($mtype), $mtype);

    // ---- per isu / format / wilayah
    $group = function (string $key) use ($D) {
        $g = [];
        foreach ($D as $d) {
            $k = (string)($d[$key] ?? '-');
            $g[$k] ??= ['drafts' => 0, 'reach' => 0, 'engagement' => 0, 'posts' => 0, 'media' => 0, 'web' => 0];
            $g[$k]['drafts']++; $g[$k]['reach'] += $d['reach']; $g[$k]['engagement'] += $d['eng']; $g[$k]['posts'] += $d['soc_n'] + $d['kol_n']; $g[$k]['media'] += $d['media_n']; $g[$k]['web'] += $d['web_n'];
        }
        foreach ($g as &$x) { $x['er'] = $x['reach'] > 0 ? round($x['engagement'] / $x['reach'], 4) : 0.0; $x['reach_per_draft'] = (int)round($x['reach'] / max(1, $x['drafts'])); }
        unset($x);
        return $g;
    };
    $issuesDays = $days > 0 ? $days : 30;
    $byIssue = [];
    foreach ($group('issue_id') as $iid => $g) {
        $i = one('SELECT id, code, name FROM issues WHERE id = ?', [(int)$iid]); if (!$i) continue;
        $k = iekp_for_issue((int)$i['id'], $issuesDays);
        $byIssue[] = ['code' => $i['code'], 'name' => $i['name'], 'iekp' => $k['score'], 'components' => $k['components'], 'negative_ratio' => $k['raw']['negative_ratio']] + $g;
    }
    usort($byIssue, fn($a, $b) => $b['reach'] <=> $a['reach']);
    $byFormat = [];
    foreach ($group('format') as $f => $g) $byFormat[] = ['format' => $f, 'label' => FORMAT_LABEL[$f] ?? $f] + $g;
    usort($byFormat, fn($a, $b) => $b['er'] <=> $a['er']);
    $byProv = [];
    foreach ($group('province_code') as $pc => $g) $byProv[] = ['code' => $pc === '' || $pc === '-' ? null : $pc, 'name' => $pc === '' || $pc === '-' ? 'Nasional (tanpa wilayah)' : (province_name((string)$pc) ?? $pc)] + $g;
    usort($byProv, fn($a, $b) => $b['reach'] <=> $a['reach']);

    // ---- tren harian
    $end = $until ? (float)ts_from_iso($until) : microtime(true);
    $span = $days > 0 ? $days : ($since && $until ? (int)ceil(($end - (float)ts_from_iso($since)) / 86400) : 30);
    $span = max(1, min(90, $span));
    if ($until && substr($until, 11, 8) === '00:00:00') $end -= 1; // batas akhir eksklusif (tengah malam): hari terakhir adalah hari sebelumnya
    $trend = [];
    for ($i = $span - 1; $i >= 0; $i--) $trend[gmdate('Y-m-d', (int)($end - $i * 86400))] = ['date' => gmdate('Y-m-d', (int)($end - $i * 86400)), 'reach' => 0, 'engagement' => 0];
    $add = function (?string $at, int $r, int $e) use (&$trend) { $d = $at ? substr($at, 0, 10) : null; if ($d && isset($trend[$d])) { $trend[$d]['reach'] += $r; $trend[$d]['engagement'] += $e; } };
    foreach (all("SELECT substr(sent_at,1,10) d, SUM(uniques) r, SUM(clicks + shares + comments) e FROM distributions WHERE status = 'terkirim' AND sent_at IS NOT NULL AND draft_id IN ($sc) GROUP BY 1", $sp) as $r) $add($r['d'], (int)$r['r'], (int)$r['e']);
    foreach (all("SELECT substr(posted_at,1,10) d, SUM(reach) r, SUM(engagement) e FROM post_tasks WHERE status = 'diunggah' AND posted_at IS NOT NULL AND draft_id IN ($sc) GROUP BY 1", $sp) as $r) $add($r['d'], (int)$r['r'], (int)$r['e']);
    foreach (all("SELECT substr(posted_at,1,10) d, SUM(reach) r, SUM(engagement) e FROM partner_collabs WHERE posted_at IS NOT NULL AND draft_id IN ($sc) GROUP BY 1", $sp) as $r) $add($r['d'], (int)$r['r'], (int)$r['e']);

    // ---- naskah terbaik / perlu perbaikan
    $row = fn(array $d) => ['id' => (int)$d['id'], 'title' => $d['title'], 'format' => FORMAT_LABEL[$d['format']] ?? $d['format'], 'province_name' => $d['province_code'] ? province_name($d['province_code']) : null,
        'published_at' => $d['published_at'], 'reach' => $d['reach'], 'engagement' => $d['eng'], 'er' => round($d['er'], 4), 'media' => $d['media_n'], 'web' => $d['web_n'], 'social' => $d['soc_n'] + $d['kol_n']];
    $list = array_values($D);
    usort($list, fn($a, $b) => $b['reach'] <=> $a['reach']);
    $top = array_map($row, array_slice($list, 0, 10));
    $reaches = array_column($list, 'reach'); sort($reaches);
    $q1 = $reaches ? $reaches[(int)floor(count($reaches) / 4)] : 0;
    $weak = array_filter($list, fn($d) => $d['reach'] >= $q1 && $d['reach'] > 0);
    usort($weak, fn($a, $b) => $a['er'] <=> $b['er']);
    $needs = array_map($row, array_slice($weak, 0, 5));

    // ---- sentimen (per isu dalam cakupan) dan pergeseran dibanding periode sebelumnya
    $issueIds = array_values(array_unique(array_map('intval', array_column($drafts, 'issue_id'))));
    $sent = ['n' => 0, 'positif' => 0, 'netral' => 0, 'negatif' => 0];
    if ($issueIds) {
        $w = 'issue_id IN (' . implode(',', $issueIds) . ') AND sentiment IS NOT NULL'; $p = [];
        if ($since) { $w .= ' AND at >= ?'; $p[] = $since; }
        foreach (all("SELECT sentiment s, COUNT(*) n FROM social_comments WHERE $w GROUP BY sentiment", $p) as $r) { $sent[$r['s']] = (int)$r['n']; $sent['n'] += (int)$r['n']; }
    }
    $shift = null;
    if ($since) $shift = sentiment_shift(!empty($opt['issue_id']) ? (int)$opt['issue_id'] : null, $since, $until ?? now_iso());

    $out = ['period' => ['days' => $days, 'since' => $since, 'until' => $until], 'kpi' => $kpi, 'channels' => $channels, 'media_types' => $mediaRows, 'by_issue' => $byIssue, 'by_format' => $byFormat,
        'by_province' => array_slice($byProv, 0, 15), 'provinces_covered' => count(array_filter($byProv, fn($x) => $x['code'])), 'trend' => array_values($trend), 'top' => $top, 'needs_work' => $needs,
        'sentiment' => $sent, 'sentiment_shift' => $shift, 'method' => EFFECT_METHOD];
    $out['findings'] = effect_findings($out);
    return $out;
}

function effect_findings(array $e): array
{
    $f = []; $k = $e['kpi'];
    $n = fn($v) => number_format((int)$v, 0, ',', '.');
    $pc = fn($v) => number_format($v * 100, 1, ',', '.') . '%';
    if ($k['drafts'] === 0) return [['tone' => 'info', 'title' => 'Belum ada naskah tayang', 'text' => 'Tidak ada naskah tayang pada cakupan ini; ubah periode, isu, atau wilayah.']];
    $f[] = ['tone' => 'info', 'title' => 'Ringkasan', 'text' => "{$n($k['drafts'])} naskah tayang menjangkau {$n($k['reach'])} orang dengan {$n($k['engagement'])} interaksi (ER {$pc($k['er'])}). "
        . "Naskah dimuat di {$n($k['media_count'])} media berita dan {$n($k['social_posts'])} unggahan akun resmi, dengan potensi jangkauan media sekitar {$n($k['media_potential'])} (perkiraan)."];
    $soc = array_values(array_filter($e['channels'], fn($c) => $c['group'] === 'medsos' && $c['items'] >= 5 && $c['er'] !== null));
    if (count($soc) >= 2) {
        usort($soc, fn($a, $b) => $b['er'] <=> $a['er']);
        $best = $soc[0]; $worst = $soc[count($soc) - 1];
        $f[] = ['tone' => 'good', 'title' => "Platform paling efektif: {$best['label']}", 'text' => "ER {$pc($best['er'])} dengan rata-rata {$n($best['per_item'])} jangkauan per unggahan ({$n($best['items'])} unggahan). Pertahankan frekuensi dan duplikasi pola konten yang dipakai di platform ini."];
        if ($worst['key'] !== $best['key']) $f[] = ['tone' => 'warn', 'title' => "Platform dengan keterlibatan terendah: {$worst['label']}", 'text' => "ER {$pc($worst['er'])} (selisih " . number_format(($best['er'] - $worst['er']) * 100, 1, ',', '.') . " poin dari yang terbaik). Kaji ulang format, caption, dan jam unggah; pertimbangkan memindahkan kuota unggahan ke platform lebih efektif."];
        usort($soc, fn($a, $b) => $b['per_item'] <=> $a['per_item']);
        if ($soc[0]['key'] !== $best['key']) $f[] = ['tone' => 'info', 'title' => "Jangkauan per unggahan terbesar: {$soc[0]['label']}", 'text' => "Rata-rata {$n($soc[0]['per_item'])} per unggahan, walau keterlibatannya tidak yang tertinggi; cocok untuk pesan yang butuh sebaran luas."];
    }
    if ($k['web_views'] > 0) {
        $ok = $k['web_ctr'] >= 0.03 && $k['web_avg_time'] >= 60;
        $f[] = ['tone' => $ok ? 'good' : 'warn', 'title' => 'Kanal web ' . ($ok ? 'berkinerja baik' : 'perlu ditingkatkan'),
            'text' => "CTR {$pc($k['web_ctr'])} dan rata-rata waktu baca {$k['web_avg_time']} detik dari {$n($k['web_views'])} tayangan. " . ($ok ? 'Judul dan ringkasan mendorong pembaca membuka dan membaca naskah.' : 'Pertimbangkan judul yang lebih spesifik, paragraf pembuka yang ringkas, dan tautan lanjutan di kanal web.')];
    }
    $fm = array_values(array_filter($e['by_format'], fn($x) => $x['drafts'] >= 3));
    if (count($fm) >= 2) {
        $b = $fm[0]; $w = $fm[count($fm) - 1];
        $f[] = ['tone' => 'good', 'title' => "Format paling efektif: {$b['label']}", 'text' => "ER {$pc($b['er'])} dengan rata-rata {$n($b['reach_per_draft'])} jangkauan per naskah ({$b['drafts']} naskah). Format terendah: {$w['label']} (ER {$pc($w['er'])})."];
    }
    $iss = array_values(array_filter($e['by_issue'], fn($x) => $x['drafts'] >= 1));
    if ($iss) {
        usort($iss, fn($a, $b) => $a['iekp'] <=> $b['iekp']);
        $lo = $iss[0]; $comp = $lo['components']; asort($comp); $weakComp = array_key_first($comp);
        $f[] = ['tone' => $lo['iekp'] < 50 ? 'warn' : 'info', 'title' => "IEKP terendah: {$lo['name']} ({$lo['iekp']})", 'text' => "Komponen terlemah: " . str_replace('_', ' ', (string)$weakComp) . " ({$comp[$weakComp]}/100). Fokuskan penguatan pada komponen ini pada naskah isu tersebut."];
        usort($iss, fn($a, $b) => $b['negative_ratio'] <=> $a['negative_ratio']);
        if ($iss[0]['negative_ratio'] >= 0.35) $f[] = ['tone' => 'warn', 'title' => "Sentimen negatif tinggi: {$iss[0]['name']}", 'text' => 'Proporsi komentar negatif ' . $pc($iss[0]['negative_ratio']) . ' (7 hari). Siapkan paket respons cepat dan klarifikasi tambahan.'];
    }
    $sh = $e['sentiment_shift'];
    if ($sh && ($sh['before']['n'] + $sh['after']['n']) > 0)
        $f[] = ['tone' => ($sh['significant'] && $sh['delta_neg'] < 0) ? 'good' : (($sh['significant'] && $sh['delta_neg'] > 0) ? 'warn' : 'info'), 'title' => 'Pergeseran sentimen dibanding periode sebelumnya', 'text' => (string)$sh['interpretation'] . ' Dasar: ' . $n($sh['before']['n']) . ' komentar periode sebelumnya vs ' . $n($sh['after']['n']) . ' komentar periode ini.'];
    $f[] = ['tone' => $k['drafts_with_media'] / max(1, $k['drafts']) >= 0.8 ? 'good' : 'warn', 'title' => 'Cakupan media berita',
        'text' => $k['drafts_with_media'] . ' dari ' . $k['drafts'] . ' naskah (' . $pc($k['drafts_with_media'] / max(1, $k['drafts'])) . ') dimuat setidaknya satu media; ' . $k['drafts_multichannel'] . ' naskah tersebar di web, medsos, dan media sekaligus.'];
    $uncovered = 38 - $e['provinces_covered'];
    if ($uncovered > 0) $f[] = ['tone' => 'info', 'title' => 'Naskah bermuatan lokal belum merata', 'text' => "Naskah bermuatan lokal pada periode ini mencakup {$e['provinces_covered']} dari 38 provinsi; {$uncovered} provinsi belum punya naskah lokal (tetap terjangkau kanal nasional)."];
    return $f;
}

function effect_docx(array $e): string
{
    $n = fn($v) => number_format((int)$v, 0, ',', '.');
    $pc = fn($v) => $v === null ? '-' : number_format($v * 100, 1, ',', '.') . '%';
    $k = $e['kpi'];
    $per = $e['period']['days'] ? 'Periode: ' . $e['period']['days'] . ' hari terakhir' : 'Periode: ' . substr((string)($e['period']['since'] ?? 'awal'), 0, 10) . ' s.d. ' . substr((string)($e['period']['until'] ?? 'sekarang'), 0, 10);
    $x = docx_p('SISTRA · Laporan Efektivitas & Dampak Sebaran Konten', true, 30) . docx_p($per . ' · ' . $n($k['drafts']) . ' naskah tayang · Data contoh bersifat sintetis', false, 18, '6F6E69')
        . docx_p('Indikator utama', true, 26)
        . docx_table(['Indikator', 'Nilai'], [['Jangkauan (pembaca unik + akun resmi + mitra)', $n($k['reach'])], ['Keterlibatan', $n($k['engagement'])], ['Tingkat keterlibatan (ER)', $pc($k['er'])],
            ['Kanal web: tayangan / CTR / waktu baca', $n($k['web_views']) . ' / ' . $pc($k['web_ctr']) . ' / ' . $k['web_avg_time'] . ' dtk'], ['Unggahan akun resmi (ER)', $n($k['social_posts']) . ' (' . $pc($k['social_er']) . ')'],
            ['Unggahan mitra/KOL', $n($k['kol_posts'])], ['Media berita memuat (pemuatan)', $n($k['media_count']) . ' (' . $n($k['media_pickups']) . ')'], ['Potensi jangkauan media (perkiraan)', $n($k['media_potential'])]])
        . docx_p('Temuan & rekomendasi', true, 26) . docx_p(implode("\n", array_map(fn($f) => '• ' . $f['title'] . ': ' . $f['text'], $e['findings'])))
        . docx_p('Efektivitas per kanal', true, 26)
        . docx_table(['Kanal', 'Unggahan/penayangan', 'Akun', 'Jangkauan', 'Keterlibatan', 'ER', 'Per unggahan'], array_map(fn($c) => [$c['label'], $n($c['items']), $c['accounts'] === null ? '-' : $n($c['accounts']), $n($c['reach']), $n($c['engagement']), $pc($c['er']), $n($c['per_item'])], $e['channels']))
        . docx_table(['Media berita', 'Media', 'Pemuatan', 'Potensi jangkauan (perkiraan)'], array_map(fn($m) => [$m['label'], $n($m['media']), $n($m['pickups']), $n($m['potential'])], $e['media_types']))
        . docx_p('Dampak per isu (IEKP)', true, 26)
        . docx_table(['Isu', 'Naskah', 'Jangkauan', 'ER', 'IEKP', 'Negatif'], array_map(fn($i) => [$i['name'], $n($i['drafts']), $n($i['reach']), $pc($i['er']), (string)$i['iekp'], $pc($i['negative_ratio'])], $e['by_issue']))
        . docx_p('Efektivitas per format', true, 26)
        . docx_table(['Format', 'Naskah', 'Jangkauan', 'ER', 'Jangkauan/naskah'], array_map(fn($i) => [$i['label'], $n($i['drafts']), $n($i['reach']), $pc($i['er']), $n($i['reach_per_draft'])], $e['by_format']))
        . docx_p('Per wilayah (15 teratas)', true, 26)
        . docx_table(['Wilayah', 'Naskah', 'Jangkauan', 'ER'], array_map(fn($i) => [$i['name'], $n($i['drafts']), $n($i['reach']), $pc($i['er'])], $e['by_province']))
        . docx_p('Sepuluh naskah dengan jangkauan tertinggi', true, 26)
        . docx_table(['Naskah', 'Format', 'Jangkauan', 'Keterlibatan', 'ER', 'Media'], array_map(fn($t) => [$t['title'], $t['format'], $n($t['reach']), $n($t['engagement']), $pc($t['er']), $n($t['media'])], $e['top']))
        . docx_p('Cara menghitung', true, 26) . docx_p(implode("\n", array_map(fn($k2, $v) => "• $k2: $v", array_keys($e['method']), $e['method'])), false, 18);
    return $x;
}

function register_routes_effect(Router $r): void
{
    $r->add('GET', '/api/effect', function () {
        current_user();
        [$sc, $sp] = effect_scope();
        send_json(effect_data($sc, $sp));
    });
    $r->add('GET', '/api/effect/docx', function () {
        $u = current_user();
        [$sc, $sp] = effect_scope();
        $data = build_docx(effect_docx(effect_data($sc, $sp)) . docx_p('Diunduh oleh ' . $u['full_name'] . ' (' . $u['username'] . ') · ' . now_iso(), false, 16, '6F6E69'));
        audit_record($u, 'laporan.efektivitas_docx', 'effect', '-');
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode('laporan-efektivitas-dampak-' . gmdate('Ymd') . '.docx'));
        header('Content-Length: ' . strlen($data));
        echo $data;
    });
}

// ------------------------------------------------------------------------------------------------ laporan berkala
/** Selisih indikator utama terhadap periode sebelumnya (persen untuk jumlah, poin untuk rasio). */
function effect_delta(array $cur, array $prev): array
{
    $pct = fn($a, $b) => $b > 0 ? round(($a - $b) / $b, 4) : null;
    return ['drafts' => $cur['drafts'] - $prev['drafts'], 'reach' => $pct($cur['reach'], $prev['reach']), 'engagement' => $pct($cur['engagement'], $prev['engagement']),
        'er' => round($cur['er'] - $prev['er'], 4), 'web_ctr' => round($cur['web_ctr'] - $prev['web_ctr'], 4), 'social_er' => round($cur['social_er'] - $prev['social_er'], 4),
        'media_pickups' => $pct($cur['media_pickups'], $prev['media_pickups'])];
}

/**
 * Efektivitas & dampak sebaran untuk satu periode laporan [$from, $to): naskah yang tayang pada periode itu, dibandingkan dengan
 * periode sebelumnya yang sama panjang. Ringkas agar muat di isi laporan.
 */
function effect_for_period(string $from, string $to): array
{
    $sc = "SELECT d.id FROM drafts d WHERE d.status = 'tayang' AND d.published_at >= ? AND d.published_at < ?";
    $cur = effect_data($sc, [$from, $to], ['days' => 0, 'since' => $from, 'until' => $to, 'issue_id' => null]);
    $len = (float)ts_from_iso($to) - (float)ts_from_iso($from);
    $pf = iso_from_ts((float)ts_from_iso($from) - $len);
    $prev = effect_data($sc, [$pf, $from], ['days' => 0, 'since' => $pf, 'until' => $from, 'issue_id' => null])['kpi'];
    $delta = effect_delta($cur['kpi'], $prev);
    $findings = $cur['findings'];
    if ($cur['kpi']['drafts'] > 0 && $prev['reach'] > 0 && $delta['reach'] !== null) {
        $up = $delta['reach'] >= 0;
        array_splice($findings, 1, 0, [['tone' => $up ? 'good' : 'warn', 'title' => 'Dibanding periode sebelumnya',
            'text' => 'Jangkauan ' . ($up ? 'naik ' : 'turun ') . number_format(abs($delta['reach']) * 100, 1, ',', '.') . '% (dari ' . number_format($prev['reach'], 0, ',', '.') . ' menjadi ' . number_format($cur['kpi']['reach'], 0, ',', '.')
                . '), tingkat keterlibatan ' . ($delta['er'] >= 0 ? 'naik ' : 'turun ') . number_format(abs($delta['er']) * 100, 2, ',', '.') . ' poin, dengan ' . $cur['kpi']['drafts'] . ' naskah tayang (sebelumnya ' . $prev['drafts'] . ').']]);
    }
    return ['snapshot' => true, 'computed_at' => now_iso(), 'period' => ['from' => $from, 'to' => $to], 'kpi' => $cur['kpi'], 'prev' => ['from' => $pf, 'to' => $from, 'kpi' => $prev], 'delta' => $delta,
        'channels' => $cur['channels'], 'media_types' => $cur['media_types'], 'by_issue' => array_slice($cur['by_issue'], 0, 8), 'by_format' => array_slice($cur['by_format'], 0, 6),
        'by_province' => array_slice($cur['by_province'], 0, 8), 'provinces_covered' => $cur['provinces_covered'], 'trend' => $cur['trend'], 'top' => array_slice($cur['top'], 0, 5),
        'needs_work' => array_slice($cur['needs_work'], 0, 3), 'sentiment' => $cur['sentiment'], 'sentiment_shift' => $cur['sentiment_shift'], 'findings' => $findings];
}

/** Bagian "Efektivitas & dampak sebaran" untuk berkas DOCX laporan berkala. */
function effect_docx_section(array $e): string
{
    $n = fn($v) => number_format((int)$v, 0, ',', '.');
    $pc = fn($v) => $v === null ? '-' : number_format($v * 100, 1, ',', '.') . '%';
    $chg = fn($v) => $v === null ? '-' : ($v >= 0 ? '+' : '−') . number_format(abs($v) * 100, 1, ',', '.') . '%';
    $pp = fn($v) => ($v >= 0 ? '+' : '−') . number_format(abs($v) * 100, 2, ',', '.') . ' poin';
    $k = $e['kpi']; $p = $e['prev']['kpi']; $d = $e['delta'];
    $x = docx_p('Efektivitas & dampak sebaran konten', true, 26)
        . docx_p(($e['snapshot'] ?? false) ? 'Dihitung saat laporan disusun dari naskah yang tayang pada periode ini; pembanding: periode sebelumnya yang sama panjang.' : 'Dihitung ulang saat laporan dibuka (laporan ini terbit sebelum fitur efektivitas).', false, 18, '6F6E69');
    if ($k['drafts'] === 0) return $x . docx_p('Tidak ada naskah tayang pada periode ini.');
    $x .= docx_table(['Indikator', 'Periode ini', 'Sebelumnya', 'Perubahan'], [
        ['Naskah tayang', $n($k['drafts']), $n($p['drafts']), ($d['drafts'] >= 0 ? '+' : '−') . abs($d['drafts'])],
        ['Jangkauan', $n($k['reach']), $n($p['reach']), $chg($d['reach'])], ['Keterlibatan', $n($k['engagement']), $n($p['engagement']), $chg($d['engagement'])],
        ['Tingkat keterlibatan (ER)', $pc($k['er']), $pc($p['er']), $pp($d['er'])], ['CTR kanal web', $pc($k['web_ctr']), $pc($p['web_ctr']), $pp($d['web_ctr'])],
        ['ER akun resmi', $pc($k['social_er']), $pc($p['social_er']), $pp($d['social_er'])], ['Pemuatan media berita', $n($k['media_pickups']), $n($p['media_pickups']), $chg($d['media_pickups'])]]);
    $x .= docx_p('Temuan & rekomendasi', true, 22) . docx_p(implode("\n", array_map(fn($f) => '• ' . $f['title'] . ': ' . $f['text'], $e['findings'])));
    $x .= docx_table(['Kanal', 'Unggahan/penayangan', 'Jangkauan', 'ER', 'Per unggahan'], array_map(fn($c) => [$c['label'], $n($c['items']), $n($c['reach']), $pc($c['er']), $n($c['per_item'])], $e['channels']));
    if ($e['by_issue']) $x .= docx_table(['Isu', 'Naskah', 'Jangkauan', 'ER', 'IEKP'], array_map(fn($i) => [$i['name'], $n($i['drafts']), $n($i['reach']), $pc($i['er']), (string)$i['iekp']], $e['by_issue']));
    if ($e['top']) $x .= docx_p('Naskah dengan jangkauan tertinggi', true, 22) . docx_table(['Naskah', 'Jangkauan', 'ER', 'Media'], array_map(fn($t) => [$t['title'], $n($t['reach']), $pc($t['er']), $n($t['media'])], $e['top']));
    return $x;
}

/** Isi laporan; laporan lama (terbit sebelum fitur efektivitas) dilengkapi hitungan ulang untuk periodenya dan ditandai bukan snapshot. */
function report_content_with_effect(array $report)
{
    $c = jdec($report['content'], new stdClass());
    if (is_array($c) && !isset($c['effect'])) { $c['effect'] = effect_for_period((string)$report['period_start'], (string)$report['period_end']); $c['effect']['snapshot'] = false; }
    return $c;
}

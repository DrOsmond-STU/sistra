<?php
declare(strict_types=1);

/**
 * Pengiriman email: klien SMTP ringkas (SSL/STARTTLS/tanpa enkripsi, AUTH LOGIN/PLAIN) dengan cadangan mail() bawaan server,
 * dipakai untuk mengirim laporan berkala ke email pimpinan. Pengaturan SMTP disimpan di mail.json (0600) di folder data,
 * kata sandinya tidak pernah dikembalikan oleh API. Penerima hanya akun SISTRA yang alamat emailnya terdaftar.
 */
const MAIL_DEFAULTS = ['enabled' => false, 'host' => '', 'port' => 465, 'security' => 'ssl', 'username' => '', 'password' => '', 'from_email' => '', 'from_name' => 'SISTRA', 'verify_cert' => true];
const MAIL_RESEND_GUARD = 300; // detik: tidak mengirim ulang laporan yang sama ke penerima yang sama

function migrate_mail(): void
{
    add_col('users', 'email', "TEXT NOT NULL DEFAULT ''");
    db()->exec(<<<SQL
CREATE TABLE IF NOT EXISTS report_emails (id INTEGER PRIMARY KEY, report_id INTEGER NOT NULL, sent_by INTEGER, sent_at TEXT NOT NULL, transport TEXT NOT NULL, subject TEXT NOT NULL DEFAULT '',
  note TEXT NOT NULL DEFAULT '', attach INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL, results TEXT NOT NULL DEFAULT '[]');
CREATE INDEX IF NOT EXISTS ix_report_emails ON report_emails(report_id, sent_at);
SQL);
}

// ------------------------------------------------------------------------------------------------ pengaturan
function mail_config_path(): string { return data_dir() . '/mail.json'; }
function mail_config(): array
{
    $c = MAIL_DEFAULTS;
    if (is_file(mail_config_path())) $c = array_merge($c, (array)json_decode((string)file_get_contents(mail_config_path()), true));
    return $c;
}
function mail_save_config(array $patch): void
{
    $new = array_merge(mail_config(), $patch);
    $tmp = mail_config_path() . '.tmp' . bin2hex(random_bytes(3));
    file_put_contents($tmp, json_encode($new));
    chmod($tmp, 0600);
    rename($tmp, mail_config_path());
}
function mail_smtp_ready(array $c): bool { return $c['enabled'] && $c['host'] !== '' && $c['from_email'] !== ''; }
/** Status tanpa rahasia: dipakai antarmuka untuk menampilkan jalur pengiriman dan peringatannya. */
function mail_status(): array
{
    $c = mail_config();
    $smtp = mail_smtp_ready($c);
    return ['smtp' => $smtp, 'transport' => $smtp ? 'smtp' : 'mail', 'host' => $c['host'], 'port' => (int)$c['port'], 'security' => $c['security'], 'username' => $c['username'], 'password_set' => $c['password'] !== '',
        'from_email' => $c['from_email'], 'from_name' => $c['from_name'], 'verify_cert' => (bool)$c['verify_cert'], 'enabled' => (bool)$c['enabled'],
        'warning' => $smtp ? null : 'SMTP belum diatur: email dikirim lewat fungsi mail() server hosting yang sering tidak sampai ke kotak masuk. Atur SMTP di Pengaturan Email.'];
}

function mail_valid_email(string $e): bool { return strlen($e) <= 254 && !preg_match('/[\r\n<>,;\s]/', $e) && (bool)filter_var($e, FILTER_VALIDATE_EMAIL); }
function mail_mask(string $e): string
{
    if (!str_contains($e, '@')) return '';
    [$l, $d] = explode('@', $e, 2);
    return mb_substr($l, 0, min(2, max(1, mb_strlen($l) - 1))) . '***@' . $d;
}
function mail_site_host(): ?string
{
    $root = basename((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    return preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/i', $root) ? strtolower($root) : null;
}
function mail_hdr(string $s): string { $s = trim((string)preg_replace('/[\r\n]+/', ' ', $s)); return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s; }
function mail_addr(string $email, string $name = ''): string { return $name === '' ? "<$email>" : mail_hdr($name) . " <$email>"; }

/** @return array{headers:string[],body:string} badan MIME multipart (teks + HTML + lampiran); To/Subject ditambahkan pengirim. */
function mail_build(array $cfg, string $text, string $html, array $attachments = []): array
{
    $b1 = 'sistra-' . bin2hex(random_bytes(8)); $b2 = 'alt-' . bin2hex(random_bytes(8));
    $chunk = fn(string $s) => rtrim(chunk_split(base64_encode($s), 76, "\r\n"));
    $nl = fn(string $s) => (string)preg_replace('/\r\n|\r|\n/', "\r\n", $s);
    $body = "--$b1\r\nContent-Type: multipart/alternative; boundary=\"$b2\"\r\n\r\n"
        . "--$b2\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $chunk($nl($text)) . "\r\n"
        . "--$b2\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $chunk($nl($html)) . "\r\n--$b2--\r\n";
    foreach ($attachments as $a) {
        $fn = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string)$a['filename']);
        $body .= "--$b1\r\nContent-Type: {$a['mime']}; name=\"$fn\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$fn\"\r\n\r\n" . $chunk((string)$a['data']) . "\r\n";
    }
    $body .= "--$b1--\r\n";
    $host = mail_site_host() ?? 'localhost';
    $headers = ['From: ' . mail_addr((string)$cfg['from_email'], (string)$cfg['from_name']), 'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000', 'Message-ID: <' . bin2hex(random_bytes(12)) . "@$host>",
        'MIME-Version: 1.0', "Content-Type: multipart/mixed; boundary=\"$b1\"", 'X-Auto-Response-Suppress: All'];
    return ['headers' => $headers, 'body' => $body];
}

// ------------------------------------------------------------------------------------------------ klien SMTP
function smtp_read($fp): array
{
    $text = ''; $code = 0;
    while (($line = fgets($fp, 2048)) !== false) {
        $text .= $line; $code = (int)substr($line, 0, 3);
        if (strlen($line) < 4 || $line[3] === ' ') break;
    }
    if ($text === '') return [0, 'Tidak ada balasan dari server email (waktu habis atau koneksi terputus)'];
    return [$code, trim($text)];
}
function smtp_cmd($fp, string $cmd, array $ok): array
{
    if ($cmd !== '') fwrite($fp, $cmd . "\r\n");
    [$code, $text] = smtp_read($fp);
    return [in_array($code, $ok, true), $code, $text];
}

/**
 * Kirim satu pesan ke satu penerima lewat SMTP.
 * @return array{ok:bool,error:?string}
 */
function smtp_send_one(array $cfg, string $to, string $subject, array $built): array
{
    $secure = $cfg['security'];
    $ctx = stream_context_create(['ssl' => ['verify_peer' => (bool)$cfg['verify_cert'], 'verify_peer_name' => (bool)$cfg['verify_cert'], 'allow_self_signed' => !$cfg['verify_cert'], 'SNI_enabled' => true, 'peer_name' => $cfg['host']]]);
    $addr = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $cfg['host'] . ':' . (int)$cfg['port'];
    $fp = @stream_socket_client($addr, $en, $es, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return ['ok' => false, 'error' => "Tidak dapat terhubung ke {$cfg['host']}:{$cfg['port']} ($es)"];
    stream_set_timeout($fp, 20);
    try {
        [$ok, , $t] = smtp_cmd($fp, '', [220]); if (!$ok) return ['ok' => false, 'error' => "Salam server ditolak: $t"];
        $me = mail_site_host() ?? 'localhost';
        [$ok, , $ehlo] = smtp_cmd($fp, "EHLO $me", [250]); if (!$ok) return ['ok' => false, 'error' => "EHLO ditolak: $ehlo"];
        if ($secure === 'starttls') {
            [$ok, , $t] = smtp_cmd($fp, 'STARTTLS', [220]); if (!$ok) return ['ok' => false, 'error' => "STARTTLS ditolak: $t"];
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return ['ok' => false, 'error' => 'Jabat tangan TLS gagal (periksa sertifikat server atau matikan verifikasi sertifikat)'];
            [$ok, , $ehlo] = smtp_cmd($fp, "EHLO $me", [250]); if (!$ok) return ['ok' => false, 'error' => "EHLO setelah TLS ditolak: $ehlo"];
        }
        if ($cfg['username'] !== '') {
            if (preg_match('/AUTH[^\r\n]*\bLOGIN\b/i', $ehlo) || !preg_match('/AUTH[^\r\n]*\bPLAIN\b/i', $ehlo)) {
                [$ok, , $t] = smtp_cmd($fp, 'AUTH LOGIN', [334]);
                if ($ok) [$ok, , $t] = smtp_cmd($fp, base64_encode($cfg['username']), [334]);
                if ($ok) [$ok, , $t] = smtp_cmd($fp, base64_encode($cfg['password']), [235]);
            } else [$ok, , $t] = smtp_cmd($fp, 'AUTH PLAIN ' . base64_encode("\0{$cfg['username']}\0{$cfg['password']}"), [235]);
            if (!$ok) return ['ok' => false, 'error' => 'Autentikasi SMTP gagal (periksa nama pengguna/kata sandi): ' . $t];
        }
        [$ok, , $t] = smtp_cmd($fp, 'MAIL FROM:<' . $cfg['from_email'] . '>', [250]); if (!$ok) return ['ok' => false, 'error' => "Pengirim ditolak: $t"];
        [$ok, , $t] = smtp_cmd($fp, "RCPT TO:<$to>", [250, 251]); if (!$ok) return ['ok' => false, 'error' => "Penerima ditolak server: $t"];
        [$ok, , $t] = smtp_cmd($fp, 'DATA', [354]); if (!$ok) return ['ok' => false, 'error' => "DATA ditolak: $t"];
        $msg = implode("\r\n", $built['headers']) . "\r\nTo: <$to>\r\nSubject: " . mail_hdr($subject) . "\r\n\r\n" . $built['body'];
        $msg = preg_replace('/^\./m', '..', $msg);
        fwrite($fp, $msg . "\r\n.\r\n");
        [$code, $t] = smtp_read($fp);
        if ($code !== 250) return ['ok' => false, 'error' => "Pesan ditolak server: $t"];
        smtp_cmd($fp, 'QUIT', [221]);
        return ['ok' => true, 'error' => null];
    } finally { @fclose($fp); }
}

/**
 * Kirim pesan yang sama ke tiap penerima (satu pesan per penerima, jadi alamat tidak saling terlihat dan kegagalan terpisah).
 * @param array<int,array{email:string,text:string,html:string}> $to
 * @return array{transport:string,results:array<string,array{ok:bool,error:?string}>}
 */
function mail_deliver(array $to, string $subject, array $attachments = []): array
{
    $cfg = mail_config(); $smtp = mail_smtp_ready($cfg);
    $res = [];
    foreach ($to as $r) {
        if (!mail_valid_email($r['email'])) { $res[$r['email']] = ['ok' => false, 'error' => 'Alamat email tidak valid']; continue; }
        $built = mail_build($smtp ? $cfg : ['from_email' => $cfg['from_email'] ?: 'no-reply@' . (mail_site_host() ?? 'localhost'), 'from_name' => $cfg['from_name']], $r['text'], $r['html'], $attachments);
        if ($smtp) { $res[$r['email']] = smtp_send_one($cfg, $r['email'], $subject, $built); continue; }
        if (!function_exists('mail')) { $res[$r['email']] = ['ok' => false, 'error' => 'Fungsi mail() tidak tersedia di server ini']; continue; }
        $ok = @mail($r['email'], mail_hdr($subject), $built['body'], implode("\r\n", $built['headers']));
        $res[$r['email']] = ['ok' => $ok, 'error' => $ok ? null : 'Server hosting menolak pengiriman lewat mail()'];
    }
    return ['transport' => $smtp ? 'smtp' : 'mail', 'results' => $res];
}

// ------------------------------------------------------------------------------------------------ isi email laporan berkala
function report_email_content(array $report, array $recipient, array $sender, string $note): array
{
    $c = report_content_with_effect($report);
    $e = is_array($c) ? ($c['effect'] ?? null) : null;
    $n = fn($v) => number_format((int)$v, 0, ',', '.');
    $pc = fn($v) => number_format($v * 100, 1, ',', '.') . '%';
    $host = mail_site_host();
    $link = $host ? "https://$host/laporan?id={$report['id']}" : null;
    $lines = [];
    foreach (($c['kpi'] ?? []) as $k) $lines[] = [(string)$k['label'], is_numeric($k['value']) ? $n($k['value']) : (string)$k['value']];
    $eff = [];
    if ($e && $e['kpi']['drafts'] > 0) {
        $d = $e['delta']; $k = $e['kpi'];
        $chg = fn($v) => $v === null ? '' : ' (' . ($v >= 0 ? '▲' : '▼') . ' ' . number_format(abs($v) * 100, 1, ',', '.') . '% dibanding periode sebelumnya)';
        $eff = [['Naskah tayang', $n($k['drafts'])], ['Jangkauan', $n($k['reach']) . $chg($d['reach'])], ['Keterlibatan', $n($k['engagement']) . $chg($d['engagement'])], ['Tingkat keterlibatan (ER)', $pc($k['er'])],
            ['Media berita memuat', $n($k['media_count']) . ' media / ' . $n($k['media_pickups']) . ' pemuatan']];
    }
    $finds = $e ? array_slice($e['findings'], 0, 4) : [];
    $alerts = array_slice($c['alerts'] ?? [], 0, 5);
    $when = substr((string)$report['period_start'], 0, 10) . ' s.d. ' . substr(iso_from_ts((float)ts_from_iso((string)$report['period_end']) - 1), 0, 10);

    $t = "Yth. {$recipient['full_name']},\r\n\r\n" . ($note !== '' ? $note . "\r\n\r\n" : '') . "Berikut {$report['title']}.\r\nPeriode: $when\r\n\r\nRINGKASAN EKSEKUTIF\r\n{$report['summary']}\r\n\r\nINDIKATOR UTAMA\r\n";
    foreach ($lines as [$l, $v]) $t .= "- $l: $v\r\n";
    if ($eff) { $t .= "\r\nEFEKTIVITAS & DAMPAK SEBARAN\r\n"; foreach ($eff as [$l, $v]) $t .= "- $l: $v\r\n"; }
    if ($finds) { $t .= "\r\nTEMUAN\r\n"; foreach ($finds as $f) $t .= "- {$f['title']}: {$f['text']}\r\n"; }
    if ($alerts) { $t .= "\r\nPERLU PERHATIAN\r\n"; foreach ($alerts as $a) $t .= "- $a\r\n"; }
    $t .= "\r\n" . ($link ? "Buka laporan lengkap di SISTRA: $link\r\n" : '') . "Laporan lengkap terlampir (DOCX).\r\n\r\nDikirim oleh {$sender['full_name']} melalui SISTRA pada " . gmdate('Y-m-d H:i') . " UTC.\r\nCatatan: data contoh bersifat sintetis.\r\n";

    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $tbl = fn(array $rows) => '<table style="border-collapse:collapse;width:100%;font-size:14px">' . implode('', array_map(fn($r) => '<tr><td style="padding:6px 10px;border-bottom:1px solid #e9ecef;color:#67748e">' . $h($r[0]) . '</td><td style="padding:6px 10px;border-bottom:1px solid #e9ecef;text-align:right"><b>' . $h($r[1]) . '</b></td></tr>', $rows)) . '</table>';
    $ul = fn(array $items) => '<ul style="margin:6px 0 0;padding-left:20px">' . implode('', array_map(fn($i) => '<li style="margin:4px 0">' . $i . '</li>', $items)) . '</ul>';
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;color:#344767;max-width:640px;margin:0 auto"><div style="background:#cb0c9f;background:linear-gradient(310deg,#7928ca,#ff0080);color:#fff;padding:16px 20px;border-radius:12px 12px 0 0"><b>SISTRA</b> · Laporan Berkala Komunikasi Publik</div>'
        . '<div style="border:1px solid #e9ecef;border-top:0;padding:20px;border-radius:0 0 12px 12px"><p>Yth. ' . $h($recipient['full_name']) . ',</p>' . ($note !== '' ? '<p>' . nl2br($h($note)) . '</p>' : '')
        . '<h2 style="margin:12px 0 2px;font-size:18px">' . $h($report['title']) . '</h2><div style="color:#8392ab;font-size:13px">Periode ' . $h($when) . '</div>'
        . '<h3 style="margin:18px 0 6px;font-size:15px">Ringkasan eksekutif</h3><p style="margin:0;line-height:1.5">' . nl2br($h($report['summary'])) . '</p>'
        . ($lines ? '<h3 style="margin:18px 0 6px;font-size:15px">Indikator utama</h3>' . $tbl($lines) : '')
        . ($eff ? '<h3 style="margin:18px 0 6px;font-size:15px">Efektivitas &amp; dampak sebaran</h3>' . $tbl($eff) : '')
        . ($finds ? '<h3 style="margin:18px 0 6px;font-size:15px">Temuan</h3>' . $ul(array_map(fn($f) => '<b>' . $h($f['title']) . '</b>: ' . $h($f['text']), $finds)) : '')
        . ($alerts ? '<h3 style="margin:18px 0 6px;font-size:15px">Perlu perhatian</h3>' . $ul(array_map($h, $alerts)) : '')
        . ($link ? '<p style="margin:20px 0"><a href="' . $h($link) . '" style="background:#cb0c9f;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:bold">Buka laporan lengkap</a></p>' : '')
        . '<p style="color:#8392ab;font-size:12px;margin-top:20px">Laporan lengkap terlampir (DOCX). Dikirim oleh ' . $h($sender['full_name']) . ' melalui SISTRA pada ' . gmdate('Y-m-d H:i') . ' UTC. Data contoh bersifat sintetis.</p></div></div>';
    return ['subject' => $report['title'], 'text' => $t, 'html' => $html];
}

// ------------------------------------------------------------------------------------------------ rute
const MAIL_SEND_ROLES = ['pimpinan', 'analis', 'redaktur', 'admin'];

function mail_recipients(): array
{
    return array_map(fn($u) => ['id' => (int)$u['id'], 'full_name' => $u['full_name'], 'unit' => val('SELECT name FROM units WHERE id = ?', [$u['unit_id']]), 'email' => (string)$u['email']],
        array_values(array_filter(all('SELECT * FROM users WHERE active = 1 ORDER BY full_name'), fn($u) => in_array('pimpinan', jdec($u['roles']), true))));
}

function register_routes_mail(Router $r): void
{
    $r->add('GET', '/api/mail/status', function () { current_user(); send_json(mail_status()); });
    $r->add('GET', '/api/mail/settings', function () { require_roles('admin'); send_json(mail_status()); });
    $r->add('PUT', '/api/mail/settings', function () {
        $u = require_roles('admin');
        $b = json_body(); $patch = [];
        if (array_key_exists('host', $b)) { $h = trim((string)$b['host']); if ($h !== '' && !preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/', $h)) fail(422, 'Nama server SMTP tidak valid'); $patch['host'] = $h; }
        if (array_key_exists('port', $b)) { $p = (int)$b['port']; if ($p < 1 || $p > 65535) fail(422, 'Port harus 1–65535'); $patch['port'] = $p; }
        if (array_key_exists('security', $b)) { if (!in_array($b['security'], ['ssl', 'starttls', 'none'], true)) fail(422, 'Enkripsi harus ssl, starttls, atau none'); $patch['security'] = $b['security']; }
        if (array_key_exists('username', $b)) $patch['username'] = mb_substr(trim((string)$b['username']), 0, 200);
        if (isset($b['password']) && $b['password'] !== '') $patch['password'] = (string)$b['password'];
        if (array_key_exists('from_email', $b)) { $f = trim((string)$b['from_email']); if ($f !== '' && !mail_valid_email($f)) fail(422, 'Alamat pengirim tidak valid'); $patch['from_email'] = $f; }
        if (array_key_exists('from_name', $b)) $patch['from_name'] = mb_substr(trim(preg_replace('/[\r\n]+/', ' ', (string)$b['from_name'])), 0, 100) ?: 'SISTRA';
        if (array_key_exists('verify_cert', $b)) $patch['verify_cert'] = (bool)$b['verify_cert'];
        if (array_key_exists('enabled', $b)) $patch['enabled'] = (bool)$b['enabled'];
        $new = array_merge(mail_config(), $patch);
        if (!empty($new['enabled']) && ($new['host'] === '' || $new['from_email'] === '')) fail(422, 'Isi server SMTP dan alamat pengirim sebelum mengaktifkan');
        if ($new['security'] === 'none' && $new['username'] !== '' && !in_array(strtolower($new['host']), ['localhost', '127.0.0.1', '::1'], true)) fail(422, 'Kata sandi tidak boleh dikirim tanpa enkripsi ke server selain localhost; pilih SSL atau STARTTLS');
        mail_save_config($patch);
        audit_record($u, 'email.pengaturan', 'mail', '-', ['kolom' => array_values(array_map(fn($k) => $k === 'password' ? 'password (diubah)' : $k, array_keys($patch)))]);
        send_json(mail_status());
    });
    $r->add('POST', '/api/mail/test', function () {
        $u = require_roles('admin');
        $me = (string)(val('SELECT email FROM users WHERE id = ?', [$u['id']]) ?: '');
        if (!mail_valid_email($me)) fail(422, 'Isi alamat email akun Anda dulu di halaman Pengguna; email uji hanya dikirim ke alamat akun sendiri');
        $res = mail_deliver([['email' => $me, 'text' => "Ini email uji dari SISTRA.\r\nJika Anda menerimanya, pengaturan email sudah benar.", 'html' => '<p>Ini email uji dari <b>SISTRA</b>.</p><p>Jika Anda menerimanya, pengaturan email sudah benar.</p>']], 'Email uji SISTRA');
        $ok = $res['results'][$me]['ok'];
        audit_record($u, 'email.uji', 'mail', '-', ['transport' => $res['transport'], 'ok' => $ok]);
        send_json(['ok' => $ok, 'transport' => $res['transport'], 'to' => mail_mask($me), 'error' => $res['results'][$me]['error']]);
    });
    $r->add('GET', '/api/reports/(\d+)/recipients', function ($id) {
        require_roles(...MAIL_SEND_ROLES);
        if (!one('SELECT id FROM reports WHERE id = ?', [(int)$id])) fail(404, 'Laporan tidak ditemukan');
        send_json(['status' => mail_status(), 'recipients' => array_map(fn($x) => ['id' => $x['id'], 'full_name' => $x['full_name'], 'unit' => $x['unit'], 'has_email' => mail_valid_email($x['email']), 'email_masked' => mail_mask($x['email'])], mail_recipients())]);
    });
    $r->add('POST', '/api/reports/(\d+)/email', function ($id) {
        $u = require_roles(...MAIL_SEND_ROLES);
        $x = one('SELECT * FROM reports WHERE id = ?', [(int)$id]); if (!$x) fail(404, 'Laporan tidak ditemukan');
        $b = json_body();
        $note = trim((string)($b['note'] ?? '')); if (mb_strlen($note) > 1000) fail(422, 'Catatan pengantar maksimal 1000 karakter');
        $attach = !array_key_exists('attach', $b) || (bool)$b['attach'];
        $want = isset($b['user_ids']) && is_array($b['user_ids']) ? array_map('intval', $b['user_ids']) : null;
        $pool = array_values(array_filter(mail_recipients(), fn($p) => $want === null || in_array($p['id'], $want, true)));
        $withMail = array_values(array_filter($pool, fn($p) => mail_valid_email($p['email'])));
        if (!$withMail) fail(422, $pool ? 'Penerima yang dipilih belum punya alamat email; isi di halaman Pengguna' : 'Tidak ada penerima berperan pimpinan yang aktif');
        // cegah kirim ganda (klik berulang)
        $recent = [];
        foreach (all('SELECT results FROM report_emails WHERE report_id = ? AND sent_at >= ?', [$x['id'], iso_from_ts(microtime(true) - MAIL_RESEND_GUARD)]) as $row)
            foreach (jdec($row['results'], []) as $rr) if (!empty($rr['ok'])) $recent[(int)$rr['user_id']] = true;
        $todo = array_values(array_filter($withMail, fn($p) => empty($recent[$p['id']])));
        $skipped = array_values(array_filter($withMail, fn($p) => !empty($recent[$p['id']])));
        if (!$todo) fail(429, 'Laporan ini sudah dikirim ke penerima tersebut dalam ' . intdiv(MAIL_RESEND_GUARD, 60) . ' menit terakhir');
        $atts = $attach ? [['filename' => 'laporan-' . $x['period'] . '-' . substr((string)$x['period_start'], 0, 10) . '.docx', 'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'data' => report_docx_bytes($x, $u, 'Dikirim lewat email oleh ')]] : [];
        $payload = [];
        foreach ($todo as $p) { $c = report_email_content($x, $p, $u, $note); $payload[] = ['email' => $p['email'], 'text' => $c['text'], 'html' => $c['html']]; $subject = $c['subject']; }
        $res = mail_deliver($payload, $subject, $atts);
        $rows = [];
        foreach ($todo as $p) { $rr = $res['results'][$p['email']]; $rows[] = ['user_id' => $p['id'], 'name' => $p['full_name'], 'email_masked' => mail_mask($p['email']), 'ok' => $rr['ok'], 'error' => $rr['error']]; }
        foreach ($skipped as $p) $rows[] = ['user_id' => $p['id'], 'name' => $p['full_name'], 'email_masked' => mail_mask($p['email']), 'ok' => false, 'error' => 'Dilewati: sudah dikirim dalam ' . intdiv(MAIL_RESEND_GUARD, 60) . ' menit terakhir', 'skipped' => true];
        $okN = count(array_filter($rows, fn($r2) => $r2['ok'])); $failN = count(array_filter($rows, fn($r2) => !$r2['ok'] && empty($r2['skipped'])));
        $status = $failN === 0 ? 'terkirim' : ($okN > 0 ? 'sebagian' : 'gagal');
        $logId = insert('report_emails', ['report_id' => $x['id'], 'sent_by' => $u['id'], 'sent_at' => now_iso(), 'transport' => $res['transport'], 'subject' => mb_substr((string)$subject, 0, 300), 'note' => $note, 'attach' => $attach ? 1 : 0,
            'status' => $status, 'results' => jenc($rows)]);
        audit_record($u, 'laporan.kirim_email', 'report', $x['id'], ['penerima' => array_column($todo, 'id'), 'terkirim' => $okN, 'gagal' => $failN, 'transport' => $res['transport']]);
        send_json(['id' => $logId, 'status' => $status, 'transport' => $res['transport'], 'results' => $rows, 'warning' => $res['transport'] === 'mail' ? mail_status()['warning'] : null]);
    });
    $r->add('GET', '/api/reports/(\d+)/emails', function ($id) {
        current_user();
        if (!one('SELECT id FROM reports WHERE id = ?', [(int)$id])) fail(404, 'Laporan tidak ditemukan');
        send_json(array_map(fn($e) => ['id' => (int)$e['id'], 'sent_at' => $e['sent_at'], 'sent_by' => user_name($e['sent_by'] ? (int)$e['sent_by'] : null), 'transport' => $e['transport'], 'status' => $e['status'], 'subject' => $e['subject'],
            'note' => $e['note'], 'attach' => (bool)$e['attach'], 'results' => jdec($e['results'], [])], all('SELECT * FROM report_emails WHERE report_id = ? ORDER BY id DESC LIMIT 30', [(int)$id])));
    });
}

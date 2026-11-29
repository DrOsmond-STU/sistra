import SpreadPanel from "../components/Spread";
import { useEffect, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { ReportEmailButton, ReportEmailHistory } from "../components/ReportEmail";
import { api, downloadFile } from "../api";
import { useAuth } from "../auth";
import { ModeChip, useBusy } from "../components/kit";
import { Msg, useLoad } from "../components/ui";
import { fmtDate, fmtDateTime, nf } from "../format";

interface RepItem { id: number; period: string; title: string; period_start: string; period_end: string; auto: boolean; ai_mode: string | null; created_at: string; author_name: string | null; empty?: boolean }
interface Rep extends RepItem { summary: string; content: { kpi: { label: string; value: number | string }[]; issues: (string | number)[][]; iekp: { issue: string; score: number }[]; channels_top: (string | number)[][]; alerts: string[]; decisions: string[]; effect?: ReportEffect } }

interface RChan { key: string; label: string; items: number; reach: number; engagement: number; er: number | null; per_item: number; share: number }
interface RKpi { drafts: number; reach: number; engagement: number; er: number; web_ctr: number; web_avg_time: number; social_er: number; media_pickups: number; media_count: number; social_posts: number }
export interface ReportEffect {
  snapshot: boolean; computed_at: string; kpi: RKpi; prev: { kpi: RKpi };
  delta: { drafts: number; reach: number | null; engagement: number | null; er: number; web_ctr: number; social_er: number; media_pickups: number | null };
  channels: RChan[]; by_issue: { code: string; name: string; drafts: number; reach: number; er: number; iekp: number }[];
  top: { id: number; title: string; format: string; reach: number; er: number; media: number }[];
  findings: { tone: "good" | "warn" | "info"; title: string; text: string }[];
}
const pc = (v: number | null | undefined, d = 1) => (v === null || v === undefined ? "-" : `${(v * 100).toLocaleString("id-ID", { maximumFractionDigits: d })}%`);
const compact = (v: number) => new Intl.NumberFormat("id-ID", { notation: "compact", maximumFractionDigits: 1 }).format(v);
function Delta({ v, pts = false }: { v: number | null; pts?: boolean }) {
  if (v === null || v === undefined) return <span className="muted small">–</span>;
  const up = v >= 0;
  return <span className="small" style={{ color: up ? "var(--ok-text)" : "var(--danger)", fontWeight: 700 }}>{up ? "▲" : "▼"} {(Math.abs(v) * 100).toLocaleString("id-ID", { maximumFractionDigits: pts ? 2 : 1 })}{pts ? " poin" : "%"}</span>;
}
const TONE: Record<string, string> = { good: "st-ok", warn: "status-warn", info: "muted" };
const TONE_LABEL: Record<string, string> = { good: "Baik", warn: "Perhatian", info: "Info" };

/** Bagian efektivitas & dampak sebaran pada laporan berkala (snapshot saat laporan terbit, atau dihitung ulang untuk laporan lama). */
function EffectSection({ e }: { e: ReportEffect }) {
  const k = e.kpi; const d = e.delta;
  return (
    <div className="stack" style={{ gap: 10 }}>
      <div className="row between" style={{ flexWrap: "wrap", gap: 8 }}>
        <h3 style={{ margin: 0 }}>Efektivitas &amp; dampak sebaran konten</h3>
        <Link to="/efektivitas" className="btn sm no-print">Laporan efektivitas lengkap →</Link>
      </div>
      <div className="small muted">{e.snapshot ? `Dihitung saat laporan terbit (${fmtDateTime(e.computed_at)}) dari naskah yang tayang pada periode ini; pembanding: periode sebelumnya yang sama panjang.` : "Dihitung ulang saat laporan dibuka (laporan ini terbit sebelum fitur efektivitas); pembanding: periode sebelumnya yang sama panjang."}</div>
      {k.drafts === 0 ? <div className="empty">Tidak ada naskah tayang pada periode ini.</div> : (
        <>
          <div className="grid g3">
            {([["Jangkauan", compact(k.reach), <Delta key="d" v={d.reach} />], ["Keterlibatan", compact(k.engagement), <Delta key="d" v={d.engagement} />], ["Tingkat keterlibatan (ER)", pc(k.er), <Delta key="d" v={d.er} pts />],
              ["CTR kanal web", pc(k.web_ctr), <Delta key="d" v={d.web_ctr} pts />], ["Pemuatan media berita", nf.format(k.media_pickups), <Delta key="d" v={d.media_pickups} />],
              ["Naskah tayang", nf.format(k.drafts), <span key="d" className="small muted">{d.drafts >= 0 ? "+" : "−"}{Math.abs(d.drafts)} vs sebelumnya</span>]] as [string, string, React.ReactNode][]).map(([l, v, dd]) => (
              <div key={l} className="tile"><div className="label">{l}</div><div className="value num">{v}</div><div className="foot">{dd}</div></div>
            ))}
          </div>
          <div className="stack" style={{ gap: 6 }}>
            {e.findings.slice(0, 6).map((f, i) => <div key={i} className="eff-finding"><span className={`chip ${TONE[f.tone]}`}>{TONE_LABEL[f.tone]}</span><div><b>{f.title}</b><div className="small muted">{f.text}</div></div></div>)}
          </div>
          <div className="table-wrap"><h3>Efektivitas per kanal</h3>
            <table><thead><tr><th>Kanal</th><th className="num">Unggahan/penayangan</th><th className="num">Jangkauan</th><th className="num">ER</th><th className="num">Per unggahan</th></tr></thead>
              <tbody>{e.channels.map((c) => <tr key={c.key}><td>{c.label}</td><td className="num">{nf.format(c.items)}</td><td className="num">{compact(c.reach)} <span className="muted small">({pc(c.share)})</span></td><td className="num">{pc(c.er)}</td><td className="num">{nf.format(c.per_item)}</td></tr>)}</tbody></table></div>
          {!!e.by_issue.length && <div className="table-wrap"><h3>Dampak per isu</h3>
            <table><thead><tr><th>Isu</th><th className="num">Naskah</th><th className="num">Jangkauan</th><th className="num">ER</th><th className="num">IEKP</th></tr></thead>
              <tbody>{e.by_issue.map((i) => <tr key={i.code}><td>{i.name}</td><td className="num">{i.drafts}</td><td className="num">{compact(i.reach)}</td><td className="num">{pc(i.er)}</td><td className="num"><b>{i.iekp}</b></td></tr>)}</tbody></table></div>}
          {!!e.top.length && <div><h3>Naskah dengan jangkauan tertinggi</h3>
            <ol className="eff-top">{e.top.map((t) => <li key={t.id}><div><Link to={`/editorial?id=${t.id}`}><b>{t.title}</b></Link><div className="small muted">{t.format} · media {t.media}</div></div><div className="num small"><b>{compact(t.reach)}</b> jangkauan<br />ER {pc(t.er)}</div></li>)}</ol></div>}
        </>
      )}
    </div>
  );
}

function Slides({ r, onClose }: { r: Rep; onClose: () => void }) {
  const [i, setI] = useState(0);
  const slides = [
    <div className="slide" key="t"><div className="small" style={{ opacity: 0.7 }}>SISTRA · Laporan Berkala</div><h1>{r.title}</h1><div style={{ opacity: 0.8 }}>{r.auto ? "Terbit otomatis" : "Disusun manual"} · {fmtDateTime(r.created_at)}</div></div>,
    <div className="slide" key="s"><h1>Ringkasan eksekutif</h1><div style={{ whiteSpace: "pre-wrap", fontSize: "clamp(16px,1.8vw,24px)", lineHeight: 1.5 }}>{r.summary}</div></div>,
    <div className="slide" key="k"><h1>Indikator utama</h1><div className="grid g3">{r.content.kpi.map((k) => <div key={k.label}><div style={{ opacity: 0.7 }}>{k.label}</div><div className="big">{typeof k.value === "number" ? nf.format(k.value) : k.value}</div></div>)}</div></div>,
    ...(r.content.effect && r.content.effect.kpi.drafts > 0 ? [<div className="slide" key="e"><h1>Efektivitas & dampak sebaran</h1>
      <div className="grid g3">{([["Jangkauan", compact(r.content.effect.kpi.reach)], ["Keterlibatan", compact(r.content.effect.kpi.engagement)], ["ER", pc(r.content.effect.kpi.er)]] as [string, string][]).map(([l, v]) => <div key={l}><div style={{ opacity: 0.7 }}>{l}</div><div className="big">{v}</div></div>)}</div>
      <ul style={{ fontSize: "clamp(15px,1.6vw,22px)", marginTop: 16 }}>{r.content.effect.findings.slice(0, 4).map((f) => <li key={f.title}><b>{f.title}:</b> {f.text}</li>)}</ul></div>] : []),
    <div className="slide" key="i"><h1>Isu prioritas & IEKP</h1><table><thead><tr><th>Isu</th><th>Naskah</th><th>Tayang</th><th>Negatif</th></tr></thead><tbody>{r.content.issues.slice(0, 7).map((x) => <tr key={String(x[0])}><td>{x[0]}</td><td>{x[1]}</td><td>{x[2]}</td><td>{x[4]}</td></tr>)}</tbody></table>
      <div style={{ marginTop: 16 }}>{r.content.iekp.map((k) => <div key={k.issue}>IEKP {k.issue}: <b>{k.score}</b></div>)}</div></div>,
    <div className="slide" key="a"><h1>Perlu perhatian & keputusan</h1><ul style={{ fontSize: "clamp(16px,1.8vw,24px)" }}>{r.content.alerts.map((a) => <li key={a}>{a}</li>)}</ul>
      {!!r.content.decisions.length && <><h2 style={{ color: "#fff" }}>Menunggu keputusan</h2><ul>{r.content.decisions.map((d) => <li key={d}>{d}</li>)}</ul></>}</div>,
  ];
  useEffect(() => {
    const k = (e: KeyboardEvent) => { if (e.key === "ArrowRight" || e.key === " ") setI((x) => Math.min(slides.length - 1, x + 1)); if (e.key === "ArrowLeft") setI((x) => Math.max(0, x - 1)); if (e.key === "Escape") onClose(); };
    window.addEventListener("keydown", k); document.documentElement.requestFullscreen?.().catch(() => undefined);
    return () => { window.removeEventListener("keydown", k); if (document.fullscreenElement) document.exitFullscreen().catch(() => undefined); };
  }, []); // eslint-disable-line react-hooks/exhaustive-deps
  return (
    <div className="slide-deck" role="dialog" aria-label="Mode presentasi">
      {slides[i]}
      <div className="bar"><button onClick={onClose}>✕ Keluar (Esc)</button><span>{i + 1} / {slides.length}</span>
        <span className="row"><button onClick={() => setI(Math.max(0, i - 1))}>‹</button><button onClick={() => setI(Math.min(slides.length - 1, i + 1))}>›</button></span></div>
    </div>
  );
}

/** S61: laporan berkala otomatis harian/mingguan/bulanan, ekspor DOCX & PDF, mode presentasi. */
export default function ReportsPage() {
  const { hasRole } = useAuth();
  const list = useLoad(() => api<RepItem[]>("/reports"), []);
  const [params] = useSearchParams();
  const [sel, setSel] = useState<number | null>(Number(params.get("id")) || null);
  const [hv, setHv] = useState(0);
  const rep = useLoad(() => (sel ? api<Rep>(`/reports/${sel}`) : Promise.resolve(null)), [sel]);
  const [busy, run] = useBusy();
  const [msg, setMsg] = useState<{ kind: "ok" | "error" | "warn"; text: string } | null>(null);
  const [present, setPresent] = useState(false);
  const [sim, setSim] = useState(() => { try { return localStorage.getItem("sistra.laporan.simulasi") === "1"; } catch { return false; } });
  const changeSim = (v: boolean) => { setSim(v); try { localStorage.setItem("sistra.laporan.simulasi", v ? "1" : "0"); } catch { /* penyimpanan tidak tersedia */ } };
  const [retry, setRetry] = useState<string | null>(null); // periode yang gagal karena SISTRA AGENT; tawarkan mode simulasi
  const AGENT_FALLBACK = "SISTRA AGENT tidak dapat menyusun ringkasan saat ini, sehingga ringkasan memakai mode simulasi (templat dari data nyata; angka tetap benar).";
  const create = (p: string, simulasi: boolean) => run(p, async () => {
    setRetry(null);
    try {
      const x = await api<{ id: number; ai_mode: string; ai_fallback: string | null }>("/reports", { method: "POST", body: { period: p, simulasi } });
      list.reload(); setSel(x.id);
      setMsg(x.ai_fallback ? { kind: "warn", text: `Laporan ${p} disusun. ${AGENT_FALLBACK} (${x.ai_fallback})` } : { kind: "ok", text: `Laporan ${p} disusun${x.ai_mode === "simulasi" ? " dengan mode simulasi" : ""}.` });
    } catch (e) { const m = (e as Error).message; setMsg({ kind: "error", text: m }); if (/SISTRA AGENT/i.test(m)) setRetry(p); }
  });
  const resummarize = (simulasi: boolean) => run("sum", async () => {
    try {
      const x = await api<{ ai_mode: string; ai_fallback: string | null }>(`/reports/${r!.id}/summary`, { method: "POST", body: { simulasi } });
      rep.reload();
      setMsg(x.ai_fallback ? { kind: "warn", text: `${AGENT_FALLBACK} (${x.ai_fallback})` } : { kind: "ok", text: `Ringkasan eksekutif disusun ulang${x.ai_mode === "simulasi" ? " dengan mode simulasi" : " oleh SISTRA AGENT"}.` });
    } catch (e) { setMsg({ kind: "error", text: (e as Error).message }); }
  });
  useEffect(() => { if (!sel && list.data?.length) setSel((list.data.find((x) => !x.empty) ?? list.data[0]).id); }, [list.data]); // eslint-disable-line react-hooks/exhaustive-deps
  const [showEmpty, setShowEmpty] = useState(false);
  const [help, setHelp] = useState(() => { try { return localStorage.getItem("sistra.laporan.bantuan") !== "tutup"; } catch { return true; } });
  const toggleHelp = (open: boolean) => { setHelp(open); try { localStorage.setItem("sistra.laporan.bantuan", open ? "buka" : "tutup"); } catch { /* penyimpanan tidak tersedia */ } };
  const r = rep.data;
  const items = (list.data ?? []).filter((x) => showEmpty || !x.empty || x.id === sel);
  const hidden = (list.data ?? []).length - items.length;
  const latestFull = (list.data ?? []).find((x) => !x.empty);
  const rEmpty = !!r && r.content.kpi.filter((k) => ["Naskah disusun", "Naskah tayang", "Pengiriman kanal web"].includes(k.label)).every((k) => Number(k.value) === 0) && !(r.content.effect && r.content.effect.kpi.drafts > 0);
  return (
    <div className="stack">
      <div className="row between no-print">
        <div>
          <h1>Laporan Berkala <span className="muted" style={{ fontWeight: 400 }}>· M8 S61</span></h1>
          <p className="sub" style={{ marginBottom: 0 }}>Laporan harian & mingguan terbit otomatis; laporan bulanan dapat disusun kapan saja. Ringkasan eksekutif disusun SISTRA AGENT dari data.</p>
        </div>
        {hasRole("pimpinan", "analis", "redaktur", "admin") && (
          <div className="stack" style={{ gap: 6, alignItems: "flex-end" }}>
            <div className="row">{["harian", "mingguan", "bulanan"].map((p) => (
              <button key={p} disabled={!!busy} onClick={() => create(p, sim)}>{busy === p ? "Menyusun…" : `+ ${p[0].toUpperCase() + p.slice(1)}`}</button>))}</div>
            <label className="row small" style={{ gap: 6 }} title="Ringkasan eksekutif disusun dari templat tanpa memanggil SISTRA AGENT; angka laporan tetap dari data nyata">
              <input type="checkbox" checked={sim} onChange={(e) => changeSim(e.target.checked)} />Mode simulasi (tanpa SISTRA AGENT)</label>
          </div>
        )}
      </div>
      <details className="card no-print" open={help} onToggle={(e) => { const o = (e.currentTarget as HTMLDetailsElement).open; if (o !== help) toggleHelp(o); }}>
        <summary><b>Apa itu Laporan Berkala?</b></summary>
        <div className="stack small" style={{ gap: 6, marginTop: 8 }}>
          <div>Ringkasan komunikasi publik untuk pimpinan pada satu periode: seberapa banyak naskah disusun dan tayang, isu yang menonjol, dampak (IEKP), efektivitas sebaran konten, kanal dengan tayangan tertinggi, dan hal yang perlu perhatian.</div>
          <ul style={{ margin: 0, paddingLeft: 18 }}>
            <li><b>Harian</b> terbit otomatis setiap hari (data kemarin), <b>mingguan</b> setiap Senin (pekan lalu), <b>bulanan</b> setiap awal bulan (30 hari sebelumnya).</li>
            <li>Tombol <b>+ Harian / + Mingguan / + Bulanan</b> menyusun laporan sekarang untuk hari ini, 7 hari terakhir, atau 30 hari terakhir.</li>
            <li>Setiap laporan bisa diunduh sebagai <b>DOCX</b>, dicetak/PDF, ditayangkan dalam <b>mode presentasi</b>, atau dikirim ke <b>email pimpinan</b>.</li>
            <li>Laporan pada periode tanpa naskah baru atau pengiriman ditandai <b>“tanpa aktivitas”</b> dan disembunyikan dari daftar secara bawaan.</li>
          </ul>
        </div>
      </details>
      {msg && <Msg kind={msg.kind}>{msg.text}</Msg>}
      {retry && <div className="row no-print"><button className="primary" disabled={!!busy} onClick={() => create(retry, true)}>Susun laporan {retry} dengan mode simulasi</button><span className="small muted">Angka tetap dari data nyata; hanya narasi ringkasan memakai templat.</span></div>}
      <div className="split" style={{ gridTemplateColumns: "minmax(0,.6fr) minmax(0,1.4fr)" }}>
        <div className="card table-wrap no-print">
          <div className="row between small" style={{ padding: "4px 6px" }}>
            <label className="row" style={{ gap: 6 }}><input type="checkbox" checked={showEmpty} onChange={(e) => setShowEmpty(e.target.checked)} />Tampilkan laporan tanpa aktivitas</label>
            {!showEmpty && hidden > 0 && <span className="muted">{hidden} disembunyikan</span>}
          </div>
          {list.data && !items.length && <div className="empty">Belum ada laporan. Gunakan tombol + Mingguan atau + Bulanan di atas.</div>}
          <table><tbody>{items.map((x) => (
            <tr key={x.id} className={`clickable${sel === x.id ? " selected" : ""}`} onClick={() => setSel(x.id)}>
              <td><b>{x.title}</b><div className="small muted">{x.auto ? "⚙ terbit otomatis" : `disusun ${x.author_name ?? ""}`} · {fmtDateTime(x.created_at)}{x.empty ? " · " : ""}{x.empty && <span className="chip muted">tanpa aktivitas</span>}</div></td>
            </tr>
          ))}</tbody></table>
        </div>
        {r && (
          <div className="card stack" style={{ gap: 12 }}>
            <div className="row between no-print">
              <div className="row" style={{ gap: 8, flexWrap: "wrap" }}>
                <ModeChip mode={r.ai_mode} />
                {hasRole("pimpinan", "analis", "redaktur", "admin") && <>
                  <button className="sm" disabled={!!busy} onClick={() => resummarize(false)} title="Susun ulang ringkasan eksekutif oleh SISTRA AGENT (otomatis jatuh ke simulasi bila gagal)">{busy === "sum" ? "Menyusun…" : "Susun ulang ringkasan"}</button>
                  {r.ai_mode !== "simulasi" && <button className="sm ghost" disabled={!!busy} onClick={() => resummarize(true)}>Ringkasan simulasi</button>}
                </>}
              </div>
              <div className="row">
                <button className="sm" onClick={() => downloadFile(`/reports/${r.id}/docx`, `laporan-${r.id}.docx`)}>Unduh DOCX</button>
                <ReportEmailButton reportId={r.id} title={r.title} onSent={() => setHv((n) => n + 1)} />
                <button className="sm" onClick={() => window.print()}>Cetak / simpan PDF</button>
                <button className="sm primary" onClick={() => setPresent(true)}>▶ Mode presentasi</button>
              </div>
            </div>
            {rEmpty && (
              <Msg kind="info">
                <b>Periode ini tidak ada naskah baru, penayangan, maupun pengiriman kanal.</b> Indikator bernilai nol memang sesuai datanya.
                {latestFull && latestFull.id !== r.id && <> <button className="sm" onClick={() => setSel(latestFull.id)}>Buka laporan terbaru yang berisi →</button></>}
              </Msg>
            )}
            <div><div className="small muted">SISTRA · Laporan Berkala Komunikasi Publik · data contoh sintetis</div><h2 style={{ margin: "4px 0" }}>{r.title}</h2>
              <div className="small muted">Periode {fmtDate(r.period_start)} – {fmtDate(new Date(new Date(r.period_end).getTime() - 1).toISOString())}</div></div>
            <div><h3>Ringkasan eksekutif</h3><div style={{ whiteSpace: "pre-wrap" }}>{r.summary}</div></div>
            <div className="grid g3">{r.content.kpi.map((k) => <div key={k.label} className="tile"><div className="label">{k.label}</div><div className="value num">{typeof k.value === "number" ? nf.format(k.value) : k.value}</div></div>)}</div>
            <div className="table-wrap"><h3>Isu prioritas</h3><table><thead><tr><th>Isu</th><th className="num">Naskah</th><th className="num">Tayang</th><th className="num">Komentar 7h</th><th className="num">Negatif</th></tr></thead>
              <tbody>{r.content.issues.map((x) => <tr key={String(x[0])}><td>{x[0]}</td><td className="num">{x[1]}</td><td className="num">{x[2]}</td><td className="num">{x[3]}</td><td className="num">{x[4]}</td></tr>)}</tbody></table></div>
            <div><h3>IEKP</h3>{r.content.iekp.map((k) => <div key={k.issue} className="row small" style={{ gap: 8 }}><span style={{ width: 220 }}>{k.issue}</span><div className="meter" style={{ flex: 1 }}><span style={{ width: `${k.score}%` }} /></div><b>{k.score}</b></div>)}</div>
            <div className="table-wrap"><h3>Kanal dengan tayangan tertinggi</h3><table><thead><tr><th>Kanal</th><th className="num">Kirim</th><th className="num">Tayangan</th><th className="num">Gagal</th></tr></thead>
              <tbody>{r.content.channels_top.map((x) => <tr key={String(x[0])}><td>{x[0]}</td><td className="num">{x[1]}</td><td className="num">{nf.format(Number(x[2]))}</td><td className="num">{x[3]}</td></tr>)}</tbody></table></div>
            {r.content.effect && <EffectSection e={r.content.effect} />}
            <ReportEmailHistory reportId={r.id} version={hv} />
            <SpreadPanel since={r.period_start} until={r.period_end} title="Sebaran penayangan pada periode laporan" />
            {!!r.content.alerts.length && <div><h3>Perlu perhatian</h3><ul>{r.content.alerts.map((a) => <li key={a}>{a}</li>)}</ul></div>}
          </div>
        )}
      </div>
      {present && r && <Slides r={r} onClose={() => setPresent(false)} />}
    </div>
  );
}

import { useMemo, useState } from "react";
import { Link } from "react-router-dom";
import { api, downloadFile } from "../api";
import { Tile, useBusy } from "../components/kit";
import { Msg, useLoad } from "../components/ui";
import { fmtDate, nf } from "../format";

/** Laporan efektivitas & dampak sebaran konten yang sudah tayang: jangkauan, keterlibatan, per kanal/isu/format/wilayah, tren, dan temuan. */
interface Chan { key: string; label: string; group: string; items: number; unit: string; reach: number; engagement: number; er: number | null; accounts: number | null; per_item: number; share: number }
interface Row { drafts: number; reach: number; engagement: number; er: number; posts: number; media: number; web: number; reach_per_draft: number }
interface Eff {
  period: { days: number; since: string | null; until: string | null };
  kpi: { drafts: number; reach: number; engagement: number; er: number; web_views: number; web_uniques: number; web_ctr: number; web_avg_time: number; web_deliveries: number; social_posts: number;
    social_reach: number; social_engagement: number; social_er: number; kol_posts: number; kol_reach: number; kol_engagement: number; media_count: number; media_pickups: number; media_potential: number;
    drafts_with_media: number; drafts_multichannel: number };
  channels: Chan[];
  media_types: { type: string; label: string; media: number; pickups: number; potential: number }[];
  by_issue: (Row & { code: string; name: string; iekp: number; negative_ratio: number })[];
  by_format: (Row & { format: string; label: string })[];
  by_province: (Row & { code: string | null; name: string })[];
  provinces_covered: number;
  trend: { date: string; reach: number; engagement: number }[];
  top: Top[]; needs_work: Top[];
  sentiment: { n: number; positif: number; netral: number; negatif: number };
  sentiment_shift: { interpretation: string; significant: boolean; delta_neg: number; before: { n: number; neg_ratio: number }; after: { n: number; neg_ratio: number } } | null;
  findings: { tone: "good" | "warn" | "info"; title: string; text: string }[];
  method: Record<string, string>;
}
interface Top { id: number; title: string; format: string; province_name: string | null; published_at: string | null; reach: number; engagement: number; er: number; media: number; web: number; social: number }

const pc = (v: number | null | undefined) => (v === null || v === undefined ? "-" : `${(v * 100).toLocaleString("id-ID", { maximumFractionDigits: 1 })}%`);
const compact = (v: number) => new Intl.NumberFormat("id-ID", { notation: "compact", maximumFractionDigits: 1 }).format(v);
const TONE: Record<string, string> = { good: "st-ok", warn: "status-warn", info: "muted" };
const TONE_LABEL: Record<string, string> = { good: "Baik", warn: "Perhatian", info: "Info" };

function Bars({ data, field, label }: { data: Eff["trend"]; field: "reach" | "engagement"; label: string }) {
  const max = Math.max(1, ...data.map((d) => d[field]));
  return (
    <div role="img" aria-label={label} className="eff-bars">
      {data.map((d) => <span key={d.date} className="eff-bar" title={`${fmtDate(d.date)}: ${nf.format(d[field])}`} style={{ height: `${Math.max(2, (d[field] / max) * 100)}%` }} />)}
    </div>
  );
}

function Meter({ value, max = 1, tone }: { value: number; max?: number; tone?: string }) {
  return <span className="eff-meter"><span className={tone ? `t-${tone}` : ""} style={{ width: `${Math.min(100, Math.max(1.5, (value / max) * 100))}%` }} /></span>;
}

function Table({ head, rows }: { head: string[]; rows: React.ReactNode[][] }) {
  return (
    <div className="table-wrap">
      <table>
        <thead><tr>{head.map((h, i) => <th key={h} className={i > 0 ? "num" : ""}>{h}</th>)}</tr></thead>
        <tbody>{rows.map((r, i) => <tr key={i}>{r.map((c, j) => <td key={j} className={j > 0 ? "num" : ""}>{c}</td>)}</tr>)}</tbody>
      </table>
    </div>
  );
}

export default function EffectivenessPage() {
  const [days, setDays] = useState(30);
  const [issue, setIssue] = useState("");
  const [prov, setProv] = useState("");
  const issues = useLoad(() => api<{ id: number; name: string }[]>("/issues"), []);
  const provinces = useLoad(() => api<{ code: string; name: string }[]>("/provinces"), []);
  const q = { days, issue_id: issue || undefined, province: prov || undefined };
  const d = useLoad(() => api<Eff>("/effect", { query: q }), [days, issue, prov]);
  const [busy, run] = useBusy();
  const [msg, setMsg] = useState<{ kind: "ok" | "error"; text: string } | null>(null);
  const e = d.data;
  const chMax = useMemo(() => Math.max(1, ...(e?.channels.map((c) => c.reach) ?? [1])), [e]);
  const erRank = useMemo(() => {
    const r = (e?.channels ?? []).filter((c) => c.group === "medsos" && c.items >= 5 && c.er !== null).sort((a, b) => (b.er ?? 0) - (a.er ?? 0));
    return r.length >= 2 ? { best: r[0].key, worst: r[r.length - 1].key } : null;
  }, [e]);
  const download = () => run("docx", async () => {
    try {
      const qs = new URLSearchParams({ days: String(days), ...(issue ? { issue_id: issue } : {}), ...(prov ? { province: prov } : {}) }).toString();
      await downloadFile(`/effect/docx?${qs}`, "laporan-efektivitas-dampak.docx");
      setMsg({ kind: "ok", text: "Laporan DOCX diunduh." });
    } catch (x) { setMsg({ kind: "error", text: (x as Error).message }); }
  });
  const periodLabel = days === 0 ? "semua waktu" : `${days} hari terakhir`;

  return (
    <div className="stack">
      <div className="row between no-print" style={{ flexWrap: "wrap", gap: 12 }}>
        <div>
          <h1>Efektivitas &amp; Dampak Sebaran <span className="muted" style={{ fontWeight: 400 }}>· M8</span></h1>
          <p className="sub" style={{ marginBottom: 0 }}>Seberapa jauh dan seberapa efektif konten yang sudah tayang menyebar: kanal web, media sosial resmi, mitra/KOL, dan media berita.</p>
        </div>
        <div className="row" style={{ gap: 8, flexWrap: "wrap" }}>
          <select value={days} onChange={(x) => setDays(Number(x.target.value))} aria-label="Periode"><option value={7}>7 hari</option><option value={30}>30 hari</option><option value={90}>90 hari</option><option value={0}>Semua waktu</option></select>
          <select value={issue} onChange={(x) => setIssue(x.target.value)} aria-label="Isu"><option value="">Semua isu</option>{issues.data?.map((i) => <option key={i.id} value={i.id}>{i.name}</option>)}</select>
          <select value={prov} onChange={(x) => setProv(x.target.value)} aria-label="Provinsi"><option value="">Semua wilayah</option>{provinces.data?.map((p) => <option key={p.code} value={p.code}>{p.name}</option>)}</select>
          <button className="sm" disabled={!!busy || !e} onClick={download}>{busy === "docx" ? "Menyusun…" : "Unduh DOCX"}</button>
          <button className="sm" onClick={() => window.print()}>Cetak / simpan PDF</button>
        </div>
      </div>
      {msg && <Msg kind={msg.kind}>{msg.text}</Msg>}
      {d.error && <Msg kind="error">{d.error}</Msg>}
      {!e && !d.error && <div className="empty">Memuat laporan…</div>}
      {e && (
        <>
          <div className="small muted">SISTRA · Laporan Efektivitas &amp; Dampak Sebaran Konten · {periodLabel}{issue ? ` · ${issues.data?.find((i) => String(i.id) === issue)?.name ?? ""}` : ""}{prov ? ` · ${provinces.data?.find((p) => p.code === prov)?.name ?? ""}` : ""} · data contoh sintetis</div>
          {e.kpi.drafts === 0 && <div className="card empty">Tidak ada naskah tayang pada cakupan ini. Ubah periode, isu, atau wilayah.</div>}
          {e.kpi.drafts > 0 && (
            <>
              <div className="grid g4">
                <Tile label="Jangkauan total" value={compact(e.kpi.reach)} tone="good" foot={`${nf.format(e.kpi.reach)} orang · ${nf.format(e.kpi.drafts)} naskah tayang`} />
                <Tile label="Keterlibatan" value={compact(e.kpi.engagement)} foot={`ER ${pc(e.kpi.er)} dari jangkauan`} />
                <Tile label="Kanal web" value={compact(e.kpi.web_uniques)} foot={`${nf.format(e.kpi.web_views)} tayangan · CTR ${pc(e.kpi.web_ctr)} · baca ${e.kpi.web_avg_time} dtk`} />
                <Tile label="Medsos resmi" value={compact(e.kpi.social_reach)} foot={`${nf.format(e.kpi.social_posts)} unggahan · ER ${pc(e.kpi.social_er)}`} />
                <Tile label="Mitra / KOL" value={compact(e.kpi.kol_reach)} foot={`${nf.format(e.kpi.kol_posts)} unggahan · ${nf.format(e.kpi.kol_engagement)} interaksi`} />
                <Tile label="Media berita" value={nf.format(e.kpi.media_count)} foot={`${nf.format(e.kpi.media_pickups)} pemuatan · potensi ±${compact(e.kpi.media_potential)} (perkiraan)`} />
                <Tile label="Naskah multikanal" value={`${nf.format(e.kpi.drafts_multichannel)} / ${nf.format(e.kpi.drafts)}`} foot="tersebar di web, medsos, dan media sekaligus" />
                <Tile label="Sentimen komentar" value={e.sentiment.n ? `${Math.round((e.sentiment.positif / e.sentiment.n) * 100)}% positif` : "-"} tone={e.sentiment.n && e.sentiment.negatif / e.sentiment.n >= 0.4 ? "warn" : undefined}
                      foot={e.sentiment.n ? `${Math.round((e.sentiment.negatif / e.sentiment.n) * 100)}% negatif · ${nf.format(e.sentiment.n)} komentar` : "belum ada komentar"} />
              </div>

              <div className="card stack" style={{ gap: 10 }}>
                <h2 style={{ margin: 0 }}>Temuan &amp; rekomendasi</h2>
                {e.findings.map((f, i) => (
                  <div key={i} className="eff-finding"><span className={`chip ${TONE[f.tone]}`}>{TONE_LABEL[f.tone]}</span><div><b>{f.title}</b><div className="small muted">{f.text}</div></div></div>
                ))}
              </div>

              <div className="card stack" style={{ gap: 10 }}>
                <h2 style={{ margin: 0 }}>Efektivitas per kanal</h2>
                <div className="table-wrap">
                  <table>
                    <thead><tr><th>Kanal</th><th className="num">Unggahan / penayangan</th><th className="num">Akun</th><th>Jangkauan</th><th className="num">Keterlibatan</th><th className="num">ER</th><th className="num">Per unggahan</th></tr></thead>
                    <tbody>{e.channels.map((c) => (
                      <tr key={c.key}>
                        <td><b>{c.label}</b>{erRank?.best === c.key && <span className="chip st-ok" style={{ marginLeft: 6 }}>ER tertinggi</span>}{erRank?.worst === c.key && <span className="chip status-warn" style={{ marginLeft: 6 }}>ER terendah</span>}</td>
                        <td className="num">{nf.format(c.items)}</td><td className="num">{c.accounts === null ? "-" : nf.format(c.accounts)}</td>
                        <td><div className="eff-reach"><Meter value={c.reach} max={chMax} /><span className="num">{compact(c.reach)} <span className="muted small">({pc(c.share)})</span></span></div></td>
                        <td className="num">{nf.format(c.engagement)}</td><td className="num"><b>{pc(c.er)}</b></td><td className="num">{nf.format(c.per_item)}</td>
                      </tr>))}</tbody>
                  </table>
                </div>
                <h3 style={{ margin: "6px 0 0" }}>Media berita (potensi jangkauan, perkiraan)</h3>
                <Table head={["Jenis media", "Media", "Pemuatan", "Potensi jangkauan"]} rows={e.media_types.map((m) => [m.label, nf.format(m.media), nf.format(m.pickups), nf.format(m.potential)])} />
                <div className="small muted">Potensi jangkauan media adalah perkiraan audiens bulanan media yang memuat dan dapat tumpang tindih; tidak dijumlahkan ke jangkauan total. Rincian nama dan URL media: <Link to="/distribusi?tab=pers">Distribusi → Portal media</Link>.</div>
              </div>

              <div className="grid g2">
                <div className="card stack" style={{ gap: 8 }}>
                  <h2 style={{ margin: 0 }}>Tren jangkauan harian</h2>
                  <Bars data={e.trend} field="reach" label="Jangkauan harian" />
                  <div className="small muted row between"><span>{fmtDate(e.trend[0].date)}</span><span>{fmtDate(e.trend[e.trend.length - 1].date)}</span></div>
                </div>
                <div className="card stack" style={{ gap: 8 }}>
                  <h2 style={{ margin: 0 }}>Tren keterlibatan harian</h2>
                  <Bars data={e.trend} field="engagement" label="Keterlibatan harian" />
                  <div className="small muted row between"><span>puncak {nf.format(Math.max(...e.trend.map((t) => t.engagement)))} interaksi/hari</span><span>ER rerata {pc(e.kpi.er)}</span></div>
                </div>
              </div>

              <div className="card stack" style={{ gap: 8 }}>
                <div className="row between"><h2 style={{ margin: 0 }}>Dampak per isu</h2><Link to="/analitik" className="btn sm no-print">IEKP lengkap →</Link></div>
                <div className="table-wrap">
                  <table>
                    <thead><tr><th>Isu</th><th className="num">Naskah</th><th className="num">Jangkauan</th><th className="num">ER</th><th>IEKP (0–100)</th><th className="num">Negatif</th></tr></thead>
                    <tbody>{e.by_issue.map((i) => (
                      <tr key={i.code}><td><b>{i.name}</b><div className="small muted">{i.code}</div></td><td className="num">{nf.format(i.drafts)}</td><td className="num">{compact(i.reach)}</td><td className="num">{pc(i.er)}</td>
                        <td><div className="eff-reach"><Meter value={i.iekp} max={100} tone={i.iekp >= 75 ? "good" : i.iekp >= 50 ? "warn" : "bad"} /><b className="num">{i.iekp}</b></div></td>
                        <td className="num">{pc(i.negative_ratio)}</td></tr>))}</tbody>
                  </table>
                </div>
                {e.sentiment_shift && e.sentiment_shift.before.n + e.sentiment_shift.after.n > 0 && (
                  <Msg kind={e.sentiment_shift.significant && e.sentiment_shift.delta_neg > 0 ? "warn" : "info"}><b>Pergeseran sentimen:</b> {e.sentiment_shift.interpretation}</Msg>
                )}
              </div>

              <div className="grid g2">
                <div className="card stack" style={{ gap: 8 }}>
                  <h2 style={{ margin: 0 }}>Efektivitas per format</h2>
                  <Table head={["Format", "Naskah", "Jangkauan/naskah", "ER"]} rows={e.by_format.map((f) => [f.label, nf.format(f.drafts), compact(f.reach_per_draft), <b key="e">{pc(f.er)}</b>])} />
                </div>
                <div className="card stack" style={{ gap: 8 }}>
                  <h2 style={{ margin: 0 }}>Per wilayah <span className="small muted" style={{ fontWeight: 400 }}>· naskah bermuatan lokal mencakup {e.provinces_covered} dari 38 provinsi</span></h2>
                  <Table head={["Wilayah", "Naskah", "Jangkauan", "ER"]} rows={e.by_province.map((p) => [p.name, nf.format(p.drafts), compact(p.reach), pc(p.er)])} />
                </div>
              </div>

              <div className="grid g2">
                <div className="card stack" style={{ gap: 8 }}>
                  <h2 style={{ margin: 0 }}>Sepuluh naskah dengan jangkauan tertinggi</h2>
                  <TopList rows={e.top} />
                </div>
                <div className="card stack" style={{ gap: 8 }}>
                  <h2 style={{ margin: 0 }}>Perlu perbaikan <span className="small muted" style={{ fontWeight: 400 }}>· jangkauan baik, keterlibatan terendah</span></h2>
                  <TopList rows={e.needs_work} />
                </div>
              </div>

              <details className="card">
                <summary><b>Cara menghitung</b></summary>
                <dl className="kv" style={{ marginTop: 10 }}>{Object.entries(e.method).map(([k, v]) => <div key={k} style={{ display: "contents" }}><dt>{k}</dt><dd>{v}</dd></div>)}</dl>
              </details>
            </>
          )}
        </>
      )}
    </div>
  );
}

function TopList({ rows }: { rows: Top[] }) {
  if (!rows.length) return <div className="empty">Belum ada data.</div>;
  return (
    <ol className="eff-top">
      {rows.map((t) => (
        <li key={t.id}>
          <div><Link to={`/editorial?id=${t.id}`}><b>{t.title}</b></Link><div className="small muted">{t.format}{t.province_name ? ` · ${t.province_name}` : ""} · {t.published_at ? fmtDate(t.published_at) : "-"} · web {t.web} · medsos {t.social} · media {t.media}</div></div>
          <div className="num small"><b>{compact(t.reach)}</b> jangkauan<br />ER {pc(t.er)}</div>
        </li>
      ))}
    </ol>
  );
}

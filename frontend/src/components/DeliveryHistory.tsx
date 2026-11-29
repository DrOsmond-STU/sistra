import { useMemo, useState } from "react";
import { api } from "../api";
import { fmtDateTime, nf } from "../format";
import { useLoad } from "./ui";

/** Riwayat pengiriman satu naskah: kapan, ke mana, dan oleh siapa (kanal web, tugas & unggahan medsos, media berita, paket media). */
interface Item { label: string; sub: string | null; url: string | null; status: string }
interface Ev { id: string; at: string; channel: "web" | "medsos" | "media" | "paket" | "status"; kind: string; tone: "good" | "warn" | "bad" | "info" | "muted"; title: string; actor: string | null; detail: string | null; items: Item[]; count: number }
interface Hist {
  draft: { id: number; title: string; status: string };
  summary: { web: { terkirim: number; gagal: number; terjadwal: number; ditarik: number }; medsos: { menunggu: number; diunggah: number; batal: number }; media: number };
  events: Ev[];
}
const FILTERS: [string, string][] = [["", "Semua"], ["web", "Kanal web"], ["medsos", "Medsos"], ["media", "Media berita"], ["paket", "Paket media"]];
const ICON: Record<string, string> = { web: "🌐", medsos: "📣", media: "📰", paket: "📦", status: "✔" };
const PAGE = 12;

function Ext({ href, children }: { href: string | null; children: React.ReactNode }) {
  return href && /^https?:\/\//i.test(href) ? <a href={href} target="_blank" rel="noreferrer noopener" title={href}>{children}</a> : <>{children}</>;
}

function Event({ e }: { e: Ev }) {
  const one = e.items.length === 1 && e.count === 1;
  return (
    <li className={`hist-ev tone-${e.tone}`}>
      <span className="hist-dot" aria-hidden="true">{ICON[e.channel]}</span>
      <div className="hist-body">
        <div className="hist-head">
          <b>{e.title}</b>{e.count > 1 && <span className="chip">{nf.format(e.count)}</span>}
          <span className="small muted">{fmtDateTime(e.at)}{e.actor ? ` · oleh ${e.actor}` : ""}</span>
        </div>
        {e.detail && <div className="small muted">{e.detail}</div>}
        {one && (
          <div className="small"><Ext href={e.items[0].url}>{e.items[0].label}{e.items[0].url ? " ↗" : ""}</Ext>{e.items[0].sub ? <span className="muted"> · {e.items[0].sub}</span> : null}
            {e.items[0].url && <div className="muted spread-url">{e.items[0].url}</div>}</div>
        )}
        {!one && e.items.length > 0 && (
          <details className="hist-items">
            <summary className="small">{e.items.slice(0, 3).map((i) => i.label).join(", ")}{e.count > 3 ? ` dan ${nf.format(e.count - 3)} lainnya` : ""} — rincian</summary>
            <ul>
              {e.items.map((i, k) => (
                <li key={k} className="small"><Ext href={i.url}>{i.label}{i.url ? " ↗" : ""}</Ext>{i.sub ? <span className="muted"> · {i.sub}</span> : null}{i.url && <div className="muted spread-url">{i.url}</div>}</li>
              ))}
              {e.count > e.items.length && <li className="small muted">… {nf.format(e.count - e.items.length)} butir lain tidak ditampilkan</li>}
            </ul>
          </details>
        )}
      </div>
    </li>
  );
}

export default function DeliveryHistory({ draftId, version = 0, title = "Riwayat pengiriman" }: { draftId: number; version?: number; title?: string }) {
  const d = useLoad(() => api<Hist>("/spread/history", { query: { draft_id: draftId } }), [draftId, version]);
  const [f, setF] = useState("");
  const [shown, setShown] = useState(PAGE);
  const h = d.data;
  const list = useMemo(() => (h?.events ?? []).filter((e) => !f || e.channel === f), [h, f]);
  const counts = useMemo(() => { const m: Record<string, number> = {}; for (const e of h?.events ?? []) m[e.channel] = (m[e.channel] ?? 0) + 1; return m; }, [h]);
  return (
    <div className="card hist-card">
      <div className="spread-head"><h3 style={{ margin: 0 }}>{title}</h3>{h && <span className="small muted">{nf.format(h.events.length)} kejadian</span>}</div>
      {d.error && <div className="small" style={{ color: "var(--st-critical)" }}>{d.error}</div>}
      {!h && !d.error && <div className="small muted">Memuat…</div>}
      {h && (
        <>
          <div className="small muted hist-sum">
            <span>Web: <b>{h.summary.web.terkirim}</b> terkirim{h.summary.web.gagal ? <>, <b style={{ color: "var(--danger)" }}>{h.summary.web.gagal}</b> gagal</> : null}{h.summary.web.terjadwal ? <>, {h.summary.web.terjadwal} terjadwal</> : null}{h.summary.web.ditarik ? <>, {h.summary.web.ditarik} ditarik</> : null}</span>
            <span>Medsos: <b>{h.summary.medsos.diunggah}</b> diunggah{h.summary.medsos.menunggu ? <>, <b>{h.summary.medsos.menunggu}</b> menunggu petugas</> : null}{h.summary.medsos.batal ? <>, {h.summary.medsos.batal} batal</> : null}</span>
            <span>Media berita: <b>{h.summary.media}</b> memuat</span>
          </div>
          <div className="spread-chips" role="tablist" aria-label="Saring riwayat">
            {FILTERS.map(([k, l]) => (
              <button key={k} role="tab" aria-selected={f === k} type="button" className={`chip${f === k ? " on" : ""}`} disabled={!!k && !counts[k]} onClick={() => { setF(k); setShown(PAGE); }}>
                {l} <b>{k ? (counts[k] ?? 0) : h.events.length}</b>
              </button>
            ))}
          </div>
          {!list.length && <div className="small muted">Belum ada pengiriman untuk naskah ini. Gunakan tombol “Kirim ke web &amp; medsos”.</div>}
          <ol className="hist">{list.slice(0, shown).map((e) => <Event key={e.id} e={e} />)}</ol>
          {list.length > shown && <button type="button" className="sm" onClick={() => setShown(shown + PAGE)}>Tampilkan lebih banyak ({nf.format(list.length - shown)} lagi)</button>}
        </>
      )}
    </div>
  );
}

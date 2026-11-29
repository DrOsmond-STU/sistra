import DeliveryHistory from "./DeliveryHistory";
import { useEffect, useMemo, useState } from "react";
import { api } from "../api";
import { fmtDateTime, nf } from "../format";
import { useLoad } from "./ui";

/**
 * Sebaran penayangan: media berita yang memuat (nama + URL), akun medsos per platform (jumlah + rincian akun),
 * dan kanal web 39 wilayah. Dipakai untuk satu naskah (draftId) maupun agregat (isu/provinsi/periode).
 */
interface Link { url: string | null; headline: string | null; at: string | null; draft_id: number; draft_title: string | null; reach: number | null; views: number | null }
interface MediaItem { id: number; name: string; type: string; type_label: string; province_name: string | null; url: string | null; pickups: number; last_at: string | null; links: Link[] }
interface SocItem { key: string; kind: "resmi" | "mitra"; handle: string; name: string; url: string | null; followers: number; province_name: string | null; posts: number; reach: number; last_at: string | null; links: Link[] }
interface Plat { platform: string; label: string; posts: number; accounts: number; official: number; partner: number; reach: number; items: SocItem[] }
interface WebItem { id: number; code: string; name: string; type: string; province_name: string | null; url: string | null; deliveries: number; views: number; last_at: string | null; links: Link[] }
export interface SpreadData {
  drafts: number;
  media: { count: number; pickups: number; by_type: { type: string; label: string; media: number; pickups: number }[]; items: MediaItem[] };
  social: { posts: number; accounts: number; reach: number; by_platform: Plat[] };
  web: { channels: number; deliveries: number; views: number; items: WebItem[] };
}
export interface SpreadQuery { draftId?: number; issueId?: number; province?: string; days?: number; since?: string; until?: string }
type Detail = { kind: "media" } | { kind: "social"; platform: string } | { kind: "web" } | null;

const SHORT: Record<string, string> = { x: "X", instagram: "IG", facebook: "FB", tiktok: "TikTok", youtube: "YT", threads: "Threads" };

function ExtLink({ href, children, title }: { href: string | null | undefined; children: React.ReactNode; title?: string }) {
  if (!href || !/^https?:\/\//i.test(href)) return <span title={title}>{children}</span>;
  return <a href={href} target="_blank" rel="noreferrer noopener" title={title ?? href}>{children}</a>;
}

function LinkList({ links, single }: { links: Link[]; single: boolean }) {
  if (!links.length) return null;
  return (
    <ul className="spread-links">
      {links.map((l, i) => (
        <li key={i}>
          {l.url ? <ExtLink href={l.url}>{single ? (l.headline ?? "Buka") : (l.draft_title ?? l.headline ?? "Buka")} ↗</ExtLink> : <span>{l.headline ?? l.draft_title}</span>}
          {l.url && <span className="muted small spread-url"> {l.url}</span>}
          {l.at && <span className="muted small"> · {fmtDateTime(l.at)}</span>}
          {l.reach ? <span className="muted small"> · jangkauan {nf.format(l.reach)}</span> : null}
          {l.views ? <span className="muted small"> · {nf.format(l.views)} tayangan</span> : null}
        </li>
      ))}
    </ul>
  );
}

function Matches(q: string, ...v: (string | null | undefined)[]) { const s = q.trim().toLowerCase(); return !s || v.some((x) => (x ?? "").toLowerCase().includes(s)); }

function DetailModal({ data, detail, single, onChange, onClose }: { data: SpreadData; detail: NonNullable<Detail>; single: boolean; onChange: (d: Detail) => void; onClose: () => void }) {
  const [q, setQ] = useState("");
  const [limit, setLimit] = useState(60);
  useEffect(() => { setLimit(60); }, [detail.kind, (detail as { platform?: string }).platform, q]);
  useEffect(() => {
    const h = (e: KeyboardEvent) => e.key === "Escape" && onClose();
    window.addEventListener("keydown", h);
    return () => window.removeEventListener("keydown", h);
  }, [onClose]);
  const plat = detail.kind === "social" ? data.social.by_platform.find((p) => p.platform === detail.platform) : undefined;

  let title = ""; let rows: React.ReactNode[] = []; let total = 0;
  if (detail.kind === "media") {
    const items = data.media.items.filter((m) => Matches(q, m.name, m.url, m.province_name, m.type_label));
    total = items.length; title = `Media berita yang memuat (${nf.format(data.media.count)} media · ${nf.format(data.media.pickups)} pemuatan)`;
    rows = items.slice(0, limit).map((m) => (
      <div key={m.id} className="spread-row">
        <div className="spread-row-head"><b>{m.name}</b><span className="chip">{m.type_label}</span>{m.province_name && <span className="muted small">{m.province_name}</span>}<span className="spread-n">{m.pickups}×</span></div>
        <div className="small">Situs: <ExtLink href={m.url}>{m.url ?? "-"}</ExtLink></div>
        <LinkList links={m.links} single={single} />
      </div>
    ));
  } else if (detail.kind === "social" && plat) {
    const items = plat.items.filter((s) => Matches(q, s.handle, s.name, s.province_name));
    total = items.length; title = `Akun ${plat.label} (${nf.format(plat.accounts)} akun · ${nf.format(plat.posts)} unggahan)`;
    rows = items.slice(0, limit).map((s) => (
      <div key={s.key} className="spread-row">
        <div className="spread-row-head">
          <b>{s.url ? <ExtLink href={s.url}>{s.handle}</ExtLink> : s.handle}</b><span className="chip">{s.kind === "resmi" ? "Akun resmi" : "Mitra/KOL"}</span>
          <span className="muted small">{s.name}</span><span className="spread-n">{s.posts}×</span>
        </div>
        <div className="small muted">{nf.format(s.followers)} pengikut{s.province_name ? ` · ${s.province_name}` : ""}{s.reach ? ` · jangkauan ${nf.format(s.reach)}` : ""}{s.url ? <> · <span className="spread-url">{s.url}</span></> : null}</div>
        <LinkList links={s.links} single={single} />
      </div>
    ));
  } else if (detail.kind === "web") {
    const items = data.web.items.filter((c) => Matches(q, c.name, c.code, c.url, c.province_name));
    total = items.length; title = `Kanal web penayang (${nf.format(data.web.channels)} kanal · ${nf.format(data.web.deliveries)} penayangan)`;
    rows = items.slice(0, limit).map((c) => (
      <div key={c.id} className="spread-row">
        <div className="spread-row-head"><b>{c.name}</b><span className="chip">{c.type === "nasional" ? "Nasional" : "Provinsi"}</span>{c.province_name && <span className="muted small">{c.province_name}</span>}<span className="spread-n">{c.deliveries}×</span></div>
        <div className="small">Situs: <ExtLink href={c.url}>{c.url ?? "-"}</ExtLink><span className="muted"> · {nf.format(c.views)} tayangan</span></div>
        <LinkList links={c.links} single={single} />
      </div>
    ));
  }

  return (
    <div className="modal-bg" role="dialog" aria-modal="true" aria-label={title} onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div className="modal spread-modal">
        <div className="modal-head"><h2 style={{ margin: 0 }}>{title}</h2><button type="button" className="ghost sm" onClick={onClose} aria-label="Tutup">✕</button></div>
        {detail.kind === "social" && (
          <div className="subtabs" role="tablist" aria-label="Platform">
            {data.social.by_platform.map((p) => (
              <button key={p.platform} role="tab" aria-selected={p.platform === detail.platform} className={p.platform === detail.platform ? "on" : ""} onClick={() => onChange({ kind: "social", platform: p.platform })}>
                {p.label} <b>{p.accounts}</b>
              </button>
            ))}
          </div>
        )}
        <input type="search" placeholder="Cari nama, alamat, atau wilayah…" value={q} onChange={(e) => setQ(e.target.value)} aria-label="Cari" />
        <div className="spread-list">
          {rows}
          {total === 0 && <div className="muted small">Belum ada data.</div>}
          {total > limit && <button type="button" className="sm" onClick={() => setLimit(limit + 60)}>Tampilkan lebih banyak ({nf.format(total - limit)} lagi)</button>}
        </div>
      </div>
    </div>
  );
}

/** Panel sebaran penayangan. `compact` menyembunyikan penjelasan agar muat di panel samping. */
export default function SpreadPanel({ draftId, issueId, province, days, since, until, title = "Sebaran penayangan", compact = false, note, show = ["media", "social", "web"] }:
  SpreadQuery & { title?: string; compact?: boolean; note?: string; show?: ("media" | "social" | "web")[] }) {
  const [detail, setDetail] = useState<Detail>(null);
  const d = useLoad(() => api<SpreadData>("/spread", { query: { draft_id: draftId, issue_id: issueId, province, days: days || undefined, since, until } }), [draftId, issueId, province, days, since, until]);
  const s = d.data;
  const single = !!draftId;
  const social = useMemo(() => s?.social.by_platform ?? [], [s]);
  return (
    <div className={`card spread-card${compact ? " compact" : ""}`}>
      <div className="spread-head">
        <h3 style={{ margin: 0 }}>{title}</h3>
        {s && !single && <span className="small muted">{nf.format(s.drafts)} naskah tayang</span>}
      </div>
      {d.error && <div className="small" style={{ color: "var(--st-critical)" }}>{d.error}</div>}
      {!s && !d.error && <div className="small muted">Memuat…</div>}
      {s && (
        <div className="spread-grid" style={{ ["--cols" as string]: show.length }}>
          {show.includes("media") && <section aria-label="Media berita">
            <div className="spread-label">Media berita</div>
            <button type="button" className="spread-big" disabled={!s.media.count} onClick={() => setDetail({ kind: "media" })} title="Lihat nama dan URL media">
              <b className="num">{nf.format(s.media.count)}</b><span>media · {nf.format(s.media.pickups)} pemuatan</span>
            </button>
            <div className="spread-chips">
              {s.media.by_type.map((t) => <button key={t.type} type="button" className="chip" disabled={!t.media} onClick={() => setDetail({ kind: "media" })}>{t.label} <b>{t.media}</b></button>)}
            </div>
            {!!s.media.count && <button type="button" className="sm spread-more" onClick={() => setDetail({ kind: "media" })}>Daftar media &amp; URL →</button>}
          </section>}
          {show.includes("social") && <section aria-label="Media sosial">
            <div className="spread-label">Media sosial</div>
            <button type="button" className="spread-big" disabled={!s.social.posts} onClick={() => setDetail({ kind: "social", platform: (social.find((p) => p.posts) ?? social[0]).platform })} title="Lihat akun per platform">
              <b className="num">{nf.format(s.social.posts)}</b><span>unggahan · {nf.format(s.social.accounts)} akun</span>
            </button>
            <div className="spread-chips">
              {social.map((p) => (
                <button key={p.platform} type="button" className="chip" disabled={!p.accounts} onClick={() => setDetail({ kind: "social", platform: p.platform })} title={`${p.label}: ${p.accounts} akun, ${p.posts} unggahan`}>
                  {p.label} <b>{nf.format(p.accounts)}</b>
                </button>
              ))}
            </div>
            <div className="small muted">Angka tebal = jumlah akun per platform; klik untuk rincian akun.</div>
          </section>}
          {show.includes("web") && <section aria-label="Kanal web">
            <div className="spread-label">Kanal web 39 wilayah</div>
            <button type="button" className="spread-big" disabled={!s.web.channels} onClick={() => setDetail({ kind: "web" })} title="Lihat kanal penayang">
              <b className="num">{nf.format(s.web.channels)}</b><span>kanal · {nf.format(s.web.deliveries)} penayangan</span>
            </button>
            <div className="small muted">{nf.format(s.web.views)} tayangan di kanal web</div>
            {!!s.web.channels && <button type="button" className="sm spread-more" onClick={() => setDetail({ kind: "web" })}>Daftar kanal →</button>}
          </section>}
        </div>
      )}
      {note && <div className="small muted">{note}</div>}
      {s && detail && <DetailModal data={s} detail={detail} single={single} onChange={setDetail} onClose={() => setDetail(null)} />}
    </div>
  );
}

/** Hitungan ringkas per naskah untuk baris daftar: ringkasan satu baris yang membuka rincian saat diklik. */
export interface SpreadCount { media: number; web: number; social_total: number; social: Record<string, number> }
export function useSpreadCounts(ids: number[]): Record<string, SpreadCount> {
  const key = ids.slice(0, 200).join(",");
  const d = useLoad(() => (key ? api<Record<string, SpreadCount>>("/spread/counts", { query: { ids: key } }) : Promise.resolve({} as Record<string, SpreadCount>)), [key]);
  return d.data ?? {};
}

export function SpreadChips({ id, c }: { id: number; c?: SpreadCount }) {
  const [open, setOpen] = useState(false);
  if (!c) return <span className="muted small">…</span>;
  if (!c.media && !c.social_total && !c.web) return <span className="muted small">Belum tersebar</span>;
  const plats = Object.entries(c.social).filter(([, n]) => n > 0);
  return (
    <>
      <button type="button" className="spread-inline" onClick={(e) => { e.stopPropagation(); setOpen(true); }} title="Lihat rincian sebaran penayangan">
        <span>Media <b>{c.media}</b></span>
        {plats.map(([p, n]) => <span key={p}>{SHORT[p] ?? p} <b>{n}</b></span>)}
        <span>Web <b>{c.web}</b></span>
      </button>
      {open && <SpreadModalWrap id={id} onClose={() => setOpen(false)} />}
    </>
  );
}

function SpreadModalWrap({ id, onClose }: { id: number; onClose: () => void }) {
  useEffect(() => {
    const h = (e: KeyboardEvent) => e.key === "Escape" && onClose();
    window.addEventListener("keydown", h);
    return () => window.removeEventListener("keydown", h);
  }, [onClose]);
  return (
    <div className="modal-bg" role="dialog" aria-modal="true" aria-label="Sebaran penayangan naskah" onMouseDown={(e) => e.target === e.currentTarget && onClose()} onClick={(e) => e.stopPropagation()}>
      <div className="modal spread-modal">
        <div className="modal-head"><h2 style={{ margin: 0 }}>Sebaran penayangan naskah #{id}</h2><button type="button" className="ghost sm" onClick={onClose} aria-label="Tutup">✕</button></div>
        <SpreadPanel draftId={id} title="Di mana naskah ini tayang" />
        <DeliveryHistory draftId={id} />
      </div>
    </div>
  );
}

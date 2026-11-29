import { useEffect, useMemo, useState } from "react";
import { Link } from "react-router-dom";
import { api } from "../api";
import { useAuth } from "../auth";
import { nf, toLocalInput } from "../format";
import type { Account, ChannelInfo } from "../types47";
import { Msg, useLoad } from "./ui";

/**
 * Kirim berita (naskah yang sudah disetujui/tayang) ke kanal web 39 wilayah dan/atau akun media sosial resmi dalam satu dialog.
 * - Kanal web: penyaluran oleh Operator Kanal (POST /m7/distribute; pengiriman ke CMS masih disimulasikan).
 * - Medsos: dibuat sebagai tugas unggah untuk petugas akun (POST /m6/tasks); unggahan dilakukan manual di platform lalu tautannya dicatat.
 */
export interface SendDraft { id: number; title: string; status: string; province_code?: string | null; province_name?: string | null }
interface Dist { channel_code: string; status: string }
type Scope = "tidak" | "nasional" | "semua" | "pilih";
const SHOWN = 60;

export default function SendButton({ draft, onDone, className = "primary" }: { draft: SendDraft; onDone?: () => void; className?: string }) {
  const { hasRole } = useAuth();
  const [open, setOpen] = useState(false);
  if (!["disetujui", "tayang"].includes(draft.status) || !hasRole("operator", "redaktur", "pimpinan")) return null;
  return (
    <>
      <button type="button" className={className} onClick={() => setOpen(true)} title="Kirim ke kanal web dan akun media sosial resmi">➤ Kirim ke web &amp; medsos</button>
      {open && <SendDialog draft={draft} onClose={() => setOpen(false)} onDone={onDone} />}
    </>
  );
}

function SendDialog({ draft, onClose, onDone }: { draft: SendDraft; onClose: () => void; onDone?: () => void }) {
  const { hasRole } = useAuth();
  const canWeb = hasRole("operator");
  const channels = useLoad(() => api<ChannelInfo[]>("/m7/channels"), []);
  const accounts = useLoad(() => api<Account[]>("/m6/accounts"), []);
  const provinces = useLoad(() => api<{ code: string; name: string }[]>("/provinces"), []);
  const done = useLoad(() => api<Dist[]>("/m7/distributions", { query: { draft_id: draft.id } }), [draft.id]);
  const provCode = draft.province_code ?? provinces.data?.find((p) => p.name === draft.province_name)?.code ?? null;

  const [scope, setScope] = useState<Scope | null>(null);
  const [picked, setPicked] = useState<string[]>([]);
  const [sel, setSel] = useState<number[]>([]);
  const [plat, setPlat] = useState("");
  const [q, setQ] = useState("");
  const [only, setOnly] = useState<"" | "nasional" | "provinsi">("");
  const [at, setAt] = useState(toLocalInput(new Date(Date.now() + 2 * 3600_000)));
  const [caption, setCaption] = useState("");
  const [override, setOverride] = useState(false);
  const [busy, setBusy] = useState(false);
  const [res, setRes] = useState<{ kind: "ok" | "warn" | "error"; text: string }[] | null>(null);

  const chs = channels.data ?? [];
  const sentCodes = useMemo(() => new Set((done.data ?? []).filter((d) => d.status === "terkirim").map((d) => d.channel_code)), [done.data]);
  // nilai awal: kanal nasional (+ kanal provinsi naskah bila bermuatan lokal)
  useEffect(() => {
    if (scope !== null || !channels.data) return;
    const nas = channels.data.filter((c) => c.type === "nasional").map((c) => c.code);
    const prov = provCode ? channels.data.filter((c) => c.province_code === provCode).map((c) => c.code) : [];
    if (prov.length) { setScope("pilih"); setPicked([...nas, ...prov]); } else setScope(canWeb ? "nasional" : "tidak");
  }, [channels.data, provCode, scope, canWeb]);

  const acc = (accounts.data ?? []).filter((a) => a.active);
  const view = acc.filter((a) => (!plat || a.platform === plat) && (only === "" || (only === "nasional" ? a.scope === "nasional" : !!provCode && a.province_code === provCode))
    && (!q.trim() || `${a.handle} ${a.name} ${a.province_name ?? ""}`.toLowerCase().includes(q.trim().toLowerCase())));
  const platforms = useMemo(() => Array.from(new Map(acc.map((a) => [a.platform, a.platform_label])).entries()), [acc]);
  const byPlat = useMemo(() => {
    const m = new Map<string, number>();
    for (const a of acc) if (sel.includes(a.id)) m.set(a.platform_label, (m.get(a.platform_label) ?? 0) + 1);
    return Array.from(m.entries());
  }, [acc, sel]);
  const webTarget = !canWeb || scope === "tidak" ? 0 : scope === "semua" ? chs.length : scope === "nasional" ? chs.filter((c) => c.type === "nasional").length : picked.length;
  const toggle = (id: number) => setSel((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));
  const ready = (webTarget > 0 || sel.length > 0) && !busy;

  const submit = async () => {
    setBusy(true); setRes(null);
    const out: { kind: "ok" | "warn" | "error"; text: string }[] = [];
    let changed = false;
    if (webTarget > 0) {
      try {
        const r = await api<{ draft_status: string; sent: number; failed: number }>("/m7/distribute", { method: "POST", body: { draft_id: draft.id, scope, channel_codes: scope === "pilih" ? picked : undefined } });
        changed = true;
        out.push(r.failed ? { kind: "warn", text: `Kanal web: ${r.sent} terkirim, ${r.failed} gagal (kanal gangguan; coba ulang di Distribusi setelah pulih).` } : { kind: "ok", text: `Kanal web: ${r.sent} kanal terkirim${r.sent === 0 ? " (semua kanal terpilih sudah pernah menerima naskah ini)" : ""}.` });
      } catch (e) { out.push({ kind: "error", text: `Kanal web gagal: ${(e as Error).message}` }); }
    }
    if (sel.length > 0) {
      // tiap akun diproses sendiri: akun yang kuotanya penuh dilaporkan, akun lain tetap dibuat
      const planned = new Date(at).toISOString(); let made = 0; const failed: { handle: string; why: string }[] = []; let next = 0;
      const worker = async () => {
        while (next < sel.length) {
          const id = sel[next++]; const a = acc.find((x) => x.id === id);
          try { await api("/m6/tasks", { method: "POST", body: { draft_id: draft.id, account_ids: [id], planned_at: planned, caption: caption.trim() || undefined, override_quota: override || undefined } }); made++; }
          catch (e) { failed.push({ handle: `${a?.platform_label ?? ""} ${a?.handle ?? "#" + id}`.trim(), why: (e as Error).message }); }
        }
      };
      await Promise.all([worker(), worker(), worker(), worker()]);
      if (made) changed = true;
      if (made) out.push({ kind: failed.length ? "warn" : "ok", text: `Media sosial: ${made} tugas unggah dibuat untuk petugas akun (unggahan dilakukan manual di platform).` });
      if (failed.length) out.push({ kind: made ? "warn" : "error", text: `${failed.length} akun tidak dibuatkan tugas: ${failed.slice(0, 4).map((f) => `${f.handle} — ${f.why.replace(/\. Pilih tanggal lain.*$/, "")}`).join("; ")}${failed.length > 4 ? `; dan ${failed.length - 4} lainnya` : ""}. Ubah waktu unggah ke tanggal lain${hasRole("redaktur", "pimpinan") ? " atau centang \"Lampaui kuota\"" : ", atau minta redaktur/pimpinan melampaui kuota"}.` });
    }
    setRes(out); setBusy(false);
    if (changed) { done.reload(); onDone?.(); }
  };

  useEffect(() => {
    const h = (e: KeyboardEvent) => e.key === "Escape" && !busy && onClose();
    window.addEventListener("keydown", h);
    return () => window.removeEventListener("keydown", h);
  }, [onClose, busy]);

  return (
    <div className="modal-bg" role="dialog" aria-modal="true" aria-label="Kirim ke web dan media sosial" onMouseDown={(e) => e.target === e.currentTarget && !busy && onClose()}>
      <div className="modal send-modal">
        <div className="modal-head"><h2 style={{ margin: 0 }}>Kirim berita</h2><button type="button" className="ghost sm" onClick={onClose} aria-label="Tutup" disabled={busy}>✕</button></div>
        <div><b>{draft.title}</b><div className="small muted">Naskah #{draft.id} · {draft.province_name ?? "Nasional"} · {draft.status === "tayang" ? "sudah tayang" : "disetujui, siap tayang"}</div></div>

        {res?.map((r, i) => <div role="status" key={i}><Msg key={i} kind={r.kind}>{r.text}</Msg></div>)}
        <section className="send-sec">
          <h3>1 · Kanal web 39 wilayah</h3>
          {!canWeb && <div className="small muted">Penyaluran ke kanal web dilakukan oleh Operator Kanal; bagian ini hanya dapat dilihat.</div>}
          <div className="row" style={{ gap: 14, flexWrap: "wrap" }}>
            {([["tidak", "Jangan kirim ke web"], ["nasional", "Kanal nasional"], ["semua", `Semua kanal (${chs.length})`], ["pilih", "Pilih kanal"]] as [Scope, string][]).map(([k, v]) => (
              <label key={k} className="row small" style={{ gap: 4 }}><input type="radio" name="send-scope" disabled={!canWeb} checked={scope === k} onChange={() => setScope(k)} />{v}</label>
            ))}
          </div>
          {scope === "pilih" && canWeb && (
            <div className="send-grid" role="group" aria-label="Pilih kanal">
              {chs.map((c) => (
                <label key={c.code} className="row small" style={{ gap: 4 }} title={c.health !== "normal" ? `Kanal ${c.health}` : undefined}>
                  <input type="checkbox" checked={picked.includes(c.code)} onChange={(e) => setPicked(e.target.checked ? [...picked, c.code] : picked.filter((x) => x !== c.code))} />
                  {c.name}{sentCodes.has(c.code) ? " ✓" : ""}{c.health !== "normal" ? ` ⚠` : ""}
                </label>
              ))}
            </div>
          )}
          <div className="small muted">{sentCodes.size > 0 ? `Sudah terkirim ke ${sentCodes.size} kanal (✓); kanal itu dilewati. ` : ""}Pengiriman ke CMS kanal saat ini disimulasikan; tautan hasil memakai domain contoh.</div>
        </section>

        <section className="send-sec">
          <h3>2 · Media sosial resmi</h3>
          <div className="row" style={{ gap: 8, flexWrap: "wrap" }}>
            <button type="button" className="sm" onClick={() => setSel(Array.from(new Set([...sel, ...acc.filter((a) => a.scope === "nasional").map((a) => a.id)])))}>+ Akun nasional</button>
            {provCode && <button type="button" className="sm" onClick={() => setSel(Array.from(new Set([...sel, ...acc.filter((a) => a.province_code === provCode).map((a) => a.id)])))}>+ Akun {draft.province_name ?? "provinsi naskah"}</button>}
            <button type="button" className="sm ghost" onClick={() => setSel([])} disabled={!sel.length}>Kosongkan</button>
            <span className="small muted">Dipilih: <b>{nf.format(sel.length)}</b> akun{byPlat.length ? ` (${byPlat.map(([p, n]) => `${p} ${n}`).join(" · ")})` : ""}</span>
          </div>
          <div className="row" style={{ gap: 8, flexWrap: "wrap" }}>
            <select value={plat} onChange={(e) => setPlat(e.target.value)} aria-label="Platform"><option value="">Semua platform</option>{platforms.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select>
            <select value={only} onChange={(e) => setOnly(e.target.value as typeof only)} aria-label="Cakupan akun"><option value="">Semua akun</option><option value="nasional">Akun nasional</option>{provCode && <option value="provinsi">Akun {draft.province_name}</option>}</select>
            <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Cari akun/wilayah…" aria-label="Cari akun" style={{ flex: 1, minWidth: 140 }} />
          </div>
          <div className="send-list" role="group" aria-label="Pilih akun">
            {view.slice(0, SHOWN).map((a) => (
              <label key={a.id} className="row small" style={{ gap: 6 }}>
                <input type="checkbox" checked={sel.includes(a.id)} onChange={() => toggle(a.id)} />
                <span><b>{a.platform_label}</b> {a.handle} <span className="muted">· {a.province_name ?? "Nasional"} · {nf.format(a.followers)} pengikut{a.token_status !== "aman" ? " · ⚠ token perlu diperbarui" : ""}</span></span>
              </label>
            ))}
            {!view.length && <div className="small muted">Tidak ada akun yang cocok.</div>}
            {view.length > SHOWN && <div className="small muted">Menampilkan {SHOWN} dari {nf.format(view.length)} akun; persempit dengan filter atau pencarian.</div>}
          </div>
          <div className="form-grid">
            <label className="field"><span>Waktu unggah</span><input type="datetime-local" value={at} onChange={(e) => setAt(e.target.value)} /></label>
            <label className="field full"><span>Caption (kosong = judul naskah)</span><textarea style={{ minHeight: 60 }} value={caption} onChange={(e) => setCaption(e.target.value)} maxLength={2200} /></label>
          </div>
          {hasRole("redaktur", "pimpinan") && <label className="row small" style={{ gap: 6 }}><input type="checkbox" checked={override} onChange={(e) => setOverride(e.target.checked)} />Lampaui kuota harian akun yang sudah penuh (dicatat di jejak audit atas nama Anda)</label>}
          <div className="small muted">Unggahan tidak dikirim otomatis ke platform: petugas akun mendapat tugas, mengunggah manual, lalu mencatat tautannya (Kanal Medsos Resmi → Tugas unggah). Batas kuota harian akun tetap berlaku.</div>
        </section>

        <div className="row send-foot" style={{ justifyContent: "flex-end", gap: 8, flexWrap: "wrap" }}>
          {res && <Link className="btn" to="/kanal-resmi?tab=tugas" onClick={onClose}>Lihat tugas unggah</Link>}
          <button type="button" onClick={onClose} disabled={busy}>{res ? "Selesai" : "Batal"}</button>
          <button type="button" className="primary" disabled={!ready} onClick={submit}>{busy ? "Mengirim…" : `Kirim (${webTarget} kanal web · ${sel.length} akun medsos)`}</button>
        </div>
      </div>
    </div>
  );
}

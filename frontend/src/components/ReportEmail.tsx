import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { api } from "../api";
import { useAuth } from "../auth";
import { fmtDateTime } from "../format";
import { Msg, useLoad } from "./ui";

/** Kirim laporan berkala ke email pimpinan (dengan lampiran DOCX) dan riwayat pengirimannya. */
interface Status { smtp: boolean; transport: string; warning: string | null }
interface Recipient { id: number; full_name: string; unit: string | null; has_email: boolean; email_masked: string }
interface Result { user_id: number; name: string; email_masked: string; ok: boolean; error: string | null; skipped?: boolean }
interface SendOut { id: number; status: "terkirim" | "sebagian" | "gagal"; transport: string; results: Result[]; warning: string | null }
interface Log { id: number; sent_at: string; sent_by: string | null; transport: string; status: string; subject: string; note: string; attach: boolean; results: Result[] }
const STATUS: Record<string, [string, string]> = { terkirim: ["Terkirim", "st-ok"], sebagian: ["Sebagian", "status-warn"], gagal: ["Gagal", "status-bad"] };

function Dialog({ reportId, title, onClose, onSent }: { reportId: number; title: string; onClose: () => void; onSent: () => void }) {
  const { hasRole } = useAuth();
  const d = useLoad(() => api<{ status: Status; recipients: Recipient[] }>(`/reports/${reportId}/recipients`), [reportId]);
  const [pick, setPick] = useState<number[] | null>(null);
  const [note, setNote] = useState("");
  const [attach, setAttach] = useState(true);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState("");
  const [out, setOut] = useState<SendOut | null>(null);
  const rec = d.data?.recipients ?? [];
  useEffect(() => { if (d.data && pick === null) setPick(d.data.recipients.filter((r) => r.has_email).map((r) => r.id)); }, [d.data, pick]);
  useEffect(() => {
    const h = (e: KeyboardEvent) => e.key === "Escape" && !busy && onClose();
    window.addEventListener("keydown", h);
    return () => window.removeEventListener("keydown", h);
  }, [onClose, busy]);
  const chosen = (pick ?? []).filter((id) => rec.find((r) => r.id === id)?.has_email);
  const send = async () => {
    setBusy(true); setErr(""); setOut(null);
    try { const r = await api<SendOut>(`/reports/${reportId}/email`, { method: "POST", body: { user_ids: chosen, note: note.trim() || undefined, attach } }); setOut(r); onSent(); }
    catch (e) { setErr((e as Error).message); } finally { setBusy(false); }
  };
  return (
    <div className="modal-bg" role="dialog" aria-modal="true" aria-label="Kirim laporan ke email pimpinan" onMouseDown={(e) => e.target === e.currentTarget && !busy && onClose()}>
      <div className="modal" style={{ width: "min(640px, 100%)" }}>
        <div className="modal-head"><h2 style={{ margin: 0 }}>Kirim ke email pimpinan</h2><button type="button" className="ghost sm" onClick={onClose} aria-label="Tutup" disabled={busy}>✕</button></div>
        <div><b>{title}</b><div className="small muted">Dikirim sebagai email ringkasan + lampiran DOCX, satu pesan per penerima.</div></div>
        {d.error && <Msg kind="error">{d.error}</Msg>}
        {d.data && !d.data.status.smtp && <Msg kind="warn">{d.data.status.warning} {hasRole("admin") && <Link to="/pengaturan-email" onClick={onClose}>Atur SMTP →</Link>}</Msg>}
        {out && <Msg kind={out.status === "terkirim" ? "ok" : out.status === "sebagian" ? "warn" : "error"}>
          {out.status === "terkirim" ? "Laporan terkirim ke semua penerima terpilih." : out.status === "sebagian" ? "Sebagian terkirim; lihat rincian di bawah." : "Pengiriman gagal; lihat alasan di bawah."}
          {out.warning && <div className="small">{out.warning}</div>}
        </Msg>}
        {err && <Msg kind="error">{err}</Msg>}
        <section className="stack" style={{ gap: 6 }}>
          <h3 style={{ margin: 0 }}>Penerima (peran Pimpinan)</h3>
          {d.data && !rec.length && <div className="small muted">Belum ada akun aktif berperan Pimpinan.</div>}
          {rec.map((r) => {
            const res = out?.results.find((x) => x.user_id === r.id);
            return (
              <label key={r.id} className="row small" style={{ gap: 8, alignItems: "flex-start", flexWrap: "nowrap" }}>
                <input type="checkbox" disabled={!r.has_email || !!out} checked={!!pick?.includes(r.id) && r.has_email} onChange={(e) => setPick(e.target.checked ? [...(pick ?? []), r.id] : (pick ?? []).filter((x) => x !== r.id))} />
                <span>
                  <b>{r.full_name}</b> <span className="muted">{r.unit ? `· ${r.unit}` : ""}</span>
                  <div className={r.has_email ? "muted" : ""} style={r.has_email ? undefined : { color: "var(--danger)" }}>{r.has_email ? r.email_masked : "belum ada alamat email — admin mengisi di halaman Pengguna"}</div>
                  {res && <div style={{ color: res.ok ? "var(--ok-text)" : "var(--danger)", fontWeight: 700 }}>{res.ok ? "✓ terkirim" : `✗ ${res.error}`}</div>}
                </span>
              </label>
            );
          })}
        </section>
        {!out && (
          <>
            <label className="field"><span>Pesan pengantar (opsional)</span><textarea style={{ minHeight: 70 }} maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} placeholder="Contoh: Mohon ditinjau sebelum rapat pimpinan." /></label>
            <label className="row small" style={{ gap: 6 }}><input type="checkbox" checked={attach} onChange={(e) => setAttach(e.target.checked)} />Lampirkan laporan lengkap (DOCX)</label>
          </>
        )}
        <div className="row send-foot" style={{ justifyContent: "flex-end", gap: 8 }}>
          <button type="button" onClick={onClose} disabled={busy}>{out ? "Selesai" : "Batal"}</button>
          {!out && <button type="button" className="primary" disabled={busy || !chosen.length} onClick={send}>{busy ? "Mengirim…" : `Kirim ke ${chosen.length} penerima`}</button>}
        </div>
      </div>
    </div>
  );
}

export function ReportEmailButton({ reportId, title, onSent }: { reportId: number; title: string; onSent?: () => void }) {
  const { hasRole } = useAuth();
  const [open, setOpen] = useState(false);
  if (!hasRole("pimpinan", "analis", "redaktur", "admin")) return null;
  return (
    <>
      <button className="sm primary" onClick={() => setOpen(true)} title="Kirim laporan ini ke email pimpinan">✉ Kirim ke email pimpinan</button>
      {open && <Dialog reportId={reportId} title={title} onClose={() => setOpen(false)} onSent={() => onSent?.()} />}
    </>
  );
}

export function ReportEmailHistory({ reportId, version = 0 }: { reportId: number; version?: number }) {
  const h = useLoad(() => api<Log[]>(`/reports/${reportId}/emails`), [reportId, version]);
  if (!h.data?.length) return null;
  return (
    <div className="stack no-print" style={{ gap: 8 }}>
      <h3 style={{ margin: 0 }}>Riwayat pengiriman email</h3>
      {h.data.map((l) => (
        <details key={l.id} className="hist-items">
          <summary className="small"><span className={`chip ${STATUS[l.status]?.[1] ?? ""}`}>{STATUS[l.status]?.[0] ?? l.status}</span> {fmtDateTime(l.sent_at)} · oleh {l.sent_by ?? "-"} · {l.results.filter((r) => r.ok).length}/{l.results.length} penerima · {l.transport === "smtp" ? "SMTP" : "mail() server"}</summary>
          <ul>
            {l.note && <li className="small muted">Pengantar: {l.note}</li>}
            {l.results.map((r) => <li key={r.user_id} className="small">{r.name} <span className="muted">({r.email_masked})</span> — {r.ok ? <span style={{ color: "var(--ok-text)" }}>terkirim</span> : <span style={{ color: "var(--danger)" }}>{r.error}</span>}</li>)}
            <li className="small muted">{l.attach ? "Dengan lampiran DOCX" : "Tanpa lampiran"}</li>
          </ul>
        </details>
      ))}
    </div>
  );
}

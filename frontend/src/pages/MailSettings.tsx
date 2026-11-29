import { useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { api } from "../api";
import { Msg, useLoad } from "../components/ui";

interface MailStatus { smtp: boolean; transport: string; host: string; port: number; security: string; username: string; password_set: boolean; from_email: string; from_name: string; verify_cert: boolean; enabled: boolean; warning: string | null }
const PRESET: Record<string, { port: number; label: string }> = { ssl: { port: 465, label: "SSL/TLS (port 465)" }, starttls: { port: 587, label: "STARTTLS (port 587)" }, none: { port: 25, label: "Tanpa enkripsi (hanya server lokal)" } };

/** Pengaturan SMTP untuk pengiriman email (laporan berkala ke pimpinan). Kata sandi hanya dapat ditulis, tidak pernah ditampilkan. */
export default function MailSettingsPage() {
  const st = useLoad(() => api<MailStatus>("/mail/settings"), []);
  const [f, setF] = useState({ host: "", port: 465, security: "ssl", username: "", password: "", from_email: "", from_name: "SISTRA", verify_cert: true, enabled: false });
  const [msg, setMsg] = useState<{ kind: "ok" | "error" | "warn"; text: string } | null>(null);
  const [busy, setBusy] = useState("");
  useEffect(() => { const d = st.data; if (d) setF({ host: d.host, port: d.port, security: d.security, username: d.username, password: "", from_email: d.from_email, from_name: d.from_name, verify_cert: d.verify_cert, enabled: d.enabled }); }, [st.data]);

  const save = async (e: FormEvent) => {
    e.preventDefault(); setBusy("save"); setMsg(null);
    try { await api("/mail/settings", { method: "PUT", body: { ...f, password: f.password || undefined } }); setMsg({ kind: "ok", text: "Pengaturan email tersimpan." }); st.reload(); }
    catch (x) { setMsg({ kind: "error", text: (x as Error).message }); } finally { setBusy(""); }
  };
  const test = async () => {
    setBusy("test"); setMsg(null);
    try {
      const r = await api<{ ok: boolean; transport: string; to: string; error: string | null }>("/mail/test", { method: "POST" });
      setMsg(r.ok ? { kind: "ok", text: `Email uji dikirim ke ${r.to} lewat ${r.transport === "smtp" ? "SMTP" : "mail() server"}. Periksa kotak masuk (dan spam).` } : { kind: "error", text: `Email uji gagal: ${r.error}` });
    } catch (x) { setMsg({ kind: "error", text: (x as Error).message }); } finally { setBusy(""); }
  };
  const d = st.data;
  return (
    <div className="stack">
      <div>
        <h1>Pengaturan Email</h1>
        <p className="sub" style={{ marginBottom: 0 }}>Server SMTP untuk mengirim laporan berkala ke email pimpinan. Tanpa SMTP, SISTRA hanya bisa memakai fungsi mail() server hosting yang sering tidak sampai ke kotak masuk.</p>
      </div>
      {msg && <Msg kind={msg.kind}>{msg.text}</Msg>}
      {d && <Msg kind={d.smtp ? "ok" : "warn"}>{d.smtp ? `SMTP aktif: ${d.host}:${d.port} (${PRESET[d.security]?.label}); pengirim ${d.from_name} <${d.from_email}>.` : d.warning}</Msg>}
      <form className="card stack" onSubmit={save} style={{ gap: 12 }}>
        <div className="form-grid">
          <label className="field req"><span>Server SMTP</span><input value={f.host} onChange={(e) => setF({ ...f, host: e.target.value })} placeholder="mail.domain-anda.com" /></label>
          <label className="field"><span>Enkripsi</span>
            <select value={f.security} onChange={(e) => setF({ ...f, security: e.target.value, port: PRESET[e.target.value].port })}>{Object.entries(PRESET).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}</select></label>
          <label className="field"><span>Port</span><input type="number" min={1} max={65535} value={f.port} onChange={(e) => setF({ ...f, port: Number(e.target.value) })} /></label>
          <label className="field"><span>Nama pengguna SMTP</span><input value={f.username} autoComplete="off" onChange={(e) => setF({ ...f, username: e.target.value })} placeholder="biasanya alamat email lengkap" /></label>
          <label className="field"><span>Kata sandi SMTP</span><input type="password" value={f.password} autoComplete="new-password" onChange={(e) => setF({ ...f, password: e.target.value })} placeholder={d?.password_set ? "tersimpan — kosongkan bila tidak diubah" : ""} /></label>
          <label className="field req"><span>Alamat pengirim</span><input type="email" value={f.from_email} onChange={(e) => setF({ ...f, from_email: e.target.value })} placeholder="no-reply@domain-anda.com" /></label>
          <label className="field"><span>Nama pengirim</span><input value={f.from_name} maxLength={100} onChange={(e) => setF({ ...f, from_name: e.target.value })} /></label>
          <div className="full row" style={{ gap: 16, flexWrap: "wrap" }}>
            <label className="row small" style={{ gap: 6 }}><input type="checkbox" checked={f.verify_cert} onChange={(e) => setF({ ...f, verify_cert: e.target.checked })} />Verifikasi sertifikat server (disarankan)</label>
            <label className="row small" style={{ gap: 6 }}><input type="checkbox" checked={f.enabled} onChange={(e) => setF({ ...f, enabled: e.target.checked })} /><b>Aktifkan pengiriman lewat SMTP</b></label>
          </div>
        </div>
        <div className="small muted">Kata sandi disimpan di server (berkas pengaturan terproteksi) dan tidak pernah ditampilkan lagi. Gunakan akun email khusus pengirim, bukan akun pribadi. Jika server memakai sertifikat atas nama lain (mis. “localhost”), gunakan nama server yang sesuai sertifikat atau matikan verifikasi hanya bila Anda memahami risikonya.</div>
        <div className="row" style={{ gap: 8, flexWrap: "wrap" }}>
          <button className="primary" disabled={!!busy}>{busy === "save" ? "Menyimpan…" : "Simpan pengaturan"}</button>
          <button type="button" disabled={!!busy || !d} onClick={test}>{busy === "test" ? "Mengirim…" : "Kirim email uji ke alamat saya"}</button>
          <span className="small muted">Email uji hanya dikirim ke alamat email akun Anda sendiri (isi di <Link to="/pengguna">Pengguna</Link>).</span>
        </div>
      </form>
    </div>
  );
}

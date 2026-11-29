"""Kirim laporan berkala ke email pimpinan: pengaturan SMTP, penerima, isi pesan + lampiran DOCX, kegagalan per penerima, riwayat."""
from __future__ import annotations

import base64
import email
import email.policy
import io
import socketserver
import threading
import zipfile

import pytest
from conftest import PASSWORD, _cli


class _Handler(socketserver.StreamRequestHandler):
    def _send(self, s: str) -> None:
        self.wfile.write((s + "\r\n").encode())

    def handle(self) -> None:  # noqa: C901 — protokol SMTP minimal
        sink: Sink = self.server.sink  # type: ignore[attr-defined]
        self._send("220 sink ESMTP")
        mail_from, rcpts, authed = "", [], not sink.user
        while True:
            line = self.rfile.readline().decode("utf-8", "replace").rstrip("\r\n")
            if not line:
                return
            cmd = line.split(" ", 1)[0].upper()
            if cmd == "EHLO":
                self._send("250-sink\r\n250-AUTH LOGIN PLAIN\r\n250 8BITMIME")
            elif cmd == "AUTH":
                if line.upper().startswith("AUTH LOGIN"):
                    self._send("334 VXNlcm5hbWU6")
                    u = base64.b64decode(self.rfile.readline().strip()).decode()
                    self._send("334 UGFzc3dvcmQ6")
                    p = base64.b64decode(self.rfile.readline().strip()).decode()
                else:
                    _, u, p = base64.b64decode(line.split(" ", 2)[2]).decode().split("\0")
                authed = (u, p) == (sink.user, sink.password)
                self._send("235 ok" if authed else "535 5.7.8 kredensial salah")
            elif cmd == "MAIL":
                if not authed:
                    self._send("530 5.7.0 autentikasi diperlukan")
                else:
                    mail_from, rcpts = line.split(":", 1)[1].strip("<> "), []
                    self._send("250 ok")
            elif cmd == "RCPT":
                to = line.split(":", 1)[1].strip("<> ")
                if to in sink.reject:
                    self._send("550 5.1.1 kotak surat tidak ada")
                else:
                    rcpts.append(to)
                    self._send("250 ok")
            elif cmd == "DATA":
                self._send("354 end with .")
                buf = []
                while True:
                    ln = self.rfile.readline().decode("utf-8", "replace")
                    if ln.rstrip("\r\n") == ".":
                        break
                    buf.append(ln[1:] if ln.startswith("..") else ln)
                sink.messages.append({"from": mail_from, "to": list(rcpts), "raw": "".join(buf)})
                self._send("250 queued")
            elif cmd == "QUIT":
                self._send("221 bye")
                return
            else:
                self._send("250 ok")


class Sink:
    def __init__(self, user: str = "", password: str = "") -> None:
        self.user, self.password, self.reject, self.messages = user, password, set(), []
        self.srv = socketserver.ThreadingTCPServer(("127.0.0.1", 0), _Handler)
        self.srv.daemon_threads = True
        self.srv.sink = self  # type: ignore[attr-defined]
        self.port = self.srv.server_address[1]
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()

    def close(self) -> None:
        self.srv.shutdown()
        self.srv.server_close()


@pytest.fixture(scope="module")
def db_mail():
    _cli("reset", "--demo", f"--password={PASSWORD}")
    yield


@pytest.fixture()
def sink():
    s = Sink("smtp-user", "smtp-pass")
    yield s
    s.close()


def _setup(client, login, sink, **over):
    ad = login("admin")
    cfg = {"enabled": True, "host": "127.0.0.1", "port": sink.port, "security": "none", "username": "smtp-user", "password": "smtp-pass", "from_email": "sistra@contoh.invalid", "from_name": "SISTRA Uji", "verify_cert": True} | over
    r = client.put("/api/mail/settings", headers=ad, json=cfg)
    assert r.status_code == 200, r.text
    return ad


def _pimpinan(client, ad):
    """Dua akun pimpinan bersurel, satu pimpinan tanpa surel."""
    users = client.get("/api/users", headers=ad).json()
    p1 = next(u for u in users if "pimpinan" in u["roles"])
    assert client.patch(f"/api/users/{p1['id']}", headers=ad, json={"email": "pimpinan.satu@contoh.invalid"}).status_code == 200
    def mk(un, nm, em):
        ex = next((u for u in users if u["username"] == un), None)
        if ex:
            r = client.patch(f"/api/users/{ex['id']}", headers=ad, json={"email": em, "active": True})
            assert r.status_code == 200
            return r.json()
        r = client.post("/api/users", headers=ad, json={"username": un, "full_name": nm, "unit_code": "DEP7", "roles": ["pimpinan"], "clearance": "TERBATAS", "password": "uji-sandi-12345", "email": em})
        assert r.status_code == 201, r.text
        return r.json()
    r2 = mk("pimpinan2", "Pimpinan Kedua", "pimpinan.dua@contoh.invalid")
    r3 = mk("pimpinan3", "Pimpinan Tanpa Surel", "")
    return p1, r2, r3


def test_mail_settings_validation_and_secrecy(db_mail, client, login):
    ad = login("admin")
    for bad in ({"host": "bad host!"}, {"port": 70000}, {"security": "rot13"}, {"from_email": "a@b.c\r\nBcc: x@y.z"}, {"enabled": True, "host": "", "from_email": ""}):
        assert client.put("/api/mail/settings", headers=ad, json=bad).status_code == 422, bad
    # kata sandi tidak boleh melewati jaringan tanpa enkripsi ke server selain localhost
    assert client.put("/api/mail/settings", headers=ad, json={"host": "smtp.contoh.invalid", "security": "none", "username": "u", "password": "p"}).status_code == 422
    ok = client.put("/api/mail/settings", headers=ad, json={"host": "127.0.0.1", "port": 2525, "security": "none", "username": "u", "password": "rahasia-123", "from_email": "x@contoh.invalid", "enabled": True})
    assert ok.status_code == 200
    j = ok.json()
    assert j["password_set"] is True and "password" not in j and "rahasia-123" not in ok.text
    assert client.get("/api/mail/settings", headers=ad).json()["host"] == "127.0.0.1"
    assert client.get("/api/mail/settings", headers=login("redaktur")).status_code == 403
    assert client.get("/api/mail/status", headers=login("redaktur")).json()["transport"] == "smtp"
    assert client.get("/api/mail/status").status_code == 401
    client.put("/api/mail/settings", headers=ad, json={"enabled": False})
    assert client.get("/api/mail/status", headers=ad).json()["transport"] == "mail" and client.get("/api/mail/status", headers=ad).json()["warning"]


def test_user_email_validation(db_mail, client, login):
    ad = login("admin")
    uid = next(u for u in client.get("/api/users", headers=ad).json() if u["username"] == "operator")["id"]
    assert client.patch(f"/api/users/{uid}", headers=ad, json={"email": "a@b.c\r\nBcc: x@y.z"}).status_code == 422
    assert client.patch(f"/api/users/{uid}", headers=ad, json={"email": "bukan-email"}).status_code == 422
    r = client.patch(f"/api/users/{uid}", headers=ad, json={"email": "operator@contoh.invalid"})
    assert r.status_code == 200 and r.json()["email"] == "operator@contoh.invalid"
    assert client.patch(f"/api/users/{uid}", headers=ad, json={"email": ""}).json()["email"] == ""
    assert client.get("/api/users", headers=login("redaktur")).status_code == 403


def test_send_report_to_leadership(db_mail, client, login, sink):
    ad = _setup(client, login, sink)
    p1, p2, p3 = _pimpinan(client, ad)
    pm = login("pimpinan")
    rid = client.post("/api/reports", headers=pm, json={"period": "mingguan"}).json()["id"]
    rec = client.get(f"/api/reports/{rid}/recipients", headers=pm).json()
    byid = {r["id"]: r for r in rec["recipients"]}
    assert byid[p1["id"]]["has_email"] and byid[p2["id"]]["has_email"] and not byid[p3["id"]]["has_email"]
    assert "@" in byid[p1["id"]]["email_masked"] and "pimpinan.satu" not in byid[p1["id"]]["email_masked"]  # surel disamarkan
    assert rec["status"]["transport"] == "smtp"
    r = client.post(f"/api/reports/{rid}/email", headers=pm, json={"note": "Mohon ditinjau sebelum rapat Senin."})
    assert r.status_code == 200, r.text
    out = r.json()
    assert out["status"] == "terkirim" and out["transport"] == "smtp" and len(out["results"]) == 2 and all(x["ok"] for x in out["results"])
    assert "pimpinan.satu@contoh.invalid" not in r.text  # respons memakai surel tersamar
    assert len(sink.messages) == 2 and {m["to"][0] for m in sink.messages} == {"pimpinan.satu@contoh.invalid", "pimpinan.dua@contoh.invalid"}
    for m in sink.messages:
        msg = email.message_from_string(m["raw"], policy=email.policy.default)
        assert m["from"] == "sistra@contoh.invalid" and str(msg["To"]).strip("<>") == m["to"][0]  # satu pesan per penerima
        assert "Laporan Mingguan" in str(msg["Subject"])
        text = msg.get_body(("plain",)).get_content(); html = msg.get_body(("html",)).get_content()
        assert "Yth. " in text and "Mohon ditinjau sebelum rapat Senin." in text and "RINGKASAN EKSEKUTIF" in text and "EFEKTIVITAS" in text
        assert "<table" in html and "Ringkasan eksekutif" in html
        assert "\n\n- " not in text and "\n\n\n\n" not in text  # akhiran baris tidak berlipat (CRLF)
        atts = list(msg.iter_attachments())
        assert len(atts) == 1 and atts[0].get_filename().endswith(".docx")
        xml = zipfile.ZipFile(io.BytesIO(atts[0].get_content())).read("word/document.xml").decode()
        assert "Efektivitas &amp; dampak sebaran konten" in xml and "Dikirim lewat email oleh" in xml
    names = {email.message_from_string(m["raw"], policy=email.policy.default).get_body(("plain",)).get_content().split(",")[0] for m in sink.messages}
    assert names == {"Yth. Pimpinan Kedua", "Yth. " + p1["full_name"]}  # sapaan per penerima
    # riwayat
    h = client.get(f"/api/reports/{rid}/emails", headers=login("auditor")).json()
    assert len(h) == 1 and h[0]["status"] == "terkirim" and h[0]["sent_by"] and h[0]["note"].startswith("Mohon") and len(h[0]["results"]) == 2
    # kirim ganda dalam jendela pengaman ditolak
    assert client.post(f"/api/reports/{rid}/email", headers=pm, json={}).status_code == 429
    assert len(sink.messages) == 2
    # jejak audit
    audit = client.get("/api/audit", headers=login("auditor"), params={"limit": 50}).json()
    items = audit["items"] if isinstance(audit, dict) else audit
    assert any(a["action"] == "laporan.kirim_email" for a in items)


def test_partial_and_failed_delivery(db_mail, client, login, sink):
    ad = _setup(client, login, sink)
    _pimpinan(client, ad)
    pm = login("pimpinan")
    rid = client.post("/api/reports", headers=pm, json={"period": "harian"}).json()["id"]
    sink.reject.add("pimpinan.dua@contoh.invalid")
    out = client.post(f"/api/reports/{rid}/email", headers=pm, json={"attach": False}).json()
    assert out["status"] == "sebagian"
    bad = next(x for x in out["results"] if not x["ok"])
    assert "ditolak" in bad["error"] and bad["name"] == "Pimpinan Kedua"
    assert len(sink.messages) == 1 and not list(email.message_from_string(sink.messages[0]["raw"], policy=email.policy.default).iter_attachments())
    # kata sandi SMTP salah → gagal total dengan pesan jelas, tercatat
    _setup(client, login, sink, password="salah")
    rid2 = client.post("/api/reports", headers=pm, json={"period": "bulanan"}).json()["id"]
    out2 = client.post(f"/api/reports/{rid2}/email", headers=pm, json={}).json()
    assert out2["status"] == "gagal" and all("Autentikasi SMTP gagal" in x["error"] for x in out2["results"])
    assert client.get(f"/api/reports/{rid2}/emails", headers=pm).json()[0]["status"] == "gagal"
    # server tidak ada
    _setup(client, login, sink, password="smtp-pass", port=1)
    rid3 = client.post("/api/reports", headers=pm, json={"period": "mingguan"}).json()["id"]
    out3 = client.post(f"/api/reports/{rid3}/email", headers=pm, json={}).json()
    assert out3["status"] == "gagal" and "Tidak dapat terhubung" in out3["results"][0]["error"]


def test_send_permissions_and_empty_recipients(db_mail, client, login, sink):
    ad = _setup(client, login, sink)
    pm = login("pimpinan")
    rid = client.post("/api/reports", headers=pm, json={"period": "harian"}).json()["id"]
    assert client.post(f"/api/reports/{rid}/email", headers=login("operator"), json={}).status_code == 403
    assert client.post(f"/api/reports/{rid}/email", json={}).status_code == 401
    assert client.get(f"/api/reports/{rid}/recipients", headers=login("auditor")).status_code == 403
    # belum ada pimpinan yang punya surel
    for u in client.get("/api/users", headers=ad).json():
        if "pimpinan" in u["roles"]:
            client.patch(f"/api/users/{u['id']}", headers=ad, json={"email": ""})
    r = client.post(f"/api/reports/{rid}/email", headers=pm, json={})
    assert r.status_code == 422 and "email" in r.json()["detail"].lower()
    assert client.post("/api/reports/999999/email", headers=pm, json={}).status_code == 404
    assert client.post(f"/api/reports/{rid}/email", headers=pm, json={"note": "x" * 1001}).status_code == 422
    assert not sink.messages


def test_mail_test_goes_only_to_own_address(db_mail, client, login, sink):
    ad = _setup(client, login, sink)
    assert client.post("/api/mail/test", headers=ad).status_code == 422  # surel admin belum diisi
    me = next(u for u in client.get("/api/users", headers=ad).json() if u["username"] == "admin")
    client.patch(f"/api/users/{me['id']}", headers=ad, json={"email": "admin@contoh.invalid"})
    r = client.post("/api/mail/test", headers=ad).json()
    assert r["ok"] is True and r["to"].endswith("@contoh.invalid") and "admin@contoh" not in r["to"]
    assert [m["to"] for m in sink.messages] == [["admin@contoh.invalid"]]
    assert client.post("/api/mail/test", headers=login("redaktur")).status_code == 403
    client.put("/api/mail/settings", headers=ad, json={"enabled": False})

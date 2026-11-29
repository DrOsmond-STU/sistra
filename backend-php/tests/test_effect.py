"""Laporan efektivitas & dampak sebaran konten."""
import io
import zipfile

import pytest
from conftest import PASSWORD, _cli


@pytest.fixture(scope="module")
def db_bulk():
    _cli("reset", "--demo", "--bulk", f"--password={PASSWORD}")
    yield


def test_effect_report_is_consistent(db_bulk, client, login):
    h = login("pimpinan")
    e = client.get("/api/effect", headers=h, params={"days": 0}).json()
    k = e["kpi"]
    assert k["drafts"] >= 200 and k["reach"] > 0 and k["engagement"] > 0
    assert abs(k["er"] - k["engagement"] / k["reach"]) < 1e-3
    # jangkauan total = web + akun resmi + mitra; media berita tidak dijumlahkan
    assert k["reach"] == k["web_uniques"] + k["social_reach"] + k["kol_reach"]
    assert k["engagement"] > k["social_engagement"] + k["kol_engagement"]
    keys = [c["key"] for c in e["channels"]]
    assert keys == ["web", "x", "instagram", "facebook", "tiktok", "youtube", "threads", "kol"]
    assert sum(c["reach"] for c in e["channels"]) == k["reach"]
    assert abs(sum(c["share"] for c in e["channels"]) - 1) < 0.01
    assert sum(c["items"] for c in e["channels"] if c["group"] == "medsos") == k["social_posts"]
    for c in e["channels"]:
        assert c["er"] is None or 0 <= c["er"] < 1
        if c["items"]:
            assert c["per_item"] == round(c["reach"] / c["items"]) or abs(c["per_item"] - c["reach"] / c["items"]) <= 1
    # media berita: potensi dari perkiraan audiens, per jenis menjumlah ke total pemuatan
    assert sum(m["pickups"] for m in e["media_types"]) == k["media_pickups"] and k["media_count"] > 100 and k["media_potential"] > 0
    assert k["drafts_with_media"] <= k["drafts"] and k["drafts_multichannel"] <= k["drafts_with_media"]
    # per isu/format/wilayah menjumlah ke total naskah dan jangkauan
    for grp in ("by_issue", "by_format"):
        assert sum(r["drafts"] for r in e[grp]) == k["drafts"] and sum(r["reach"] for r in e[grp]) == k["reach"]
    assert e["by_province"][0]["drafts"] >= 1 and 0 <= e["provinces_covered"] <= 38
    assert all(0 <= i["iekp"] <= 100 for i in e["by_issue"])
    assert len(e["trend"]) == 30 and all(t["reach"] >= 0 for t in e["trend"])
    assert e["top"] == sorted(e["top"], key=lambda t: -t["reach"]) and len(e["top"]) == 10
    assert e["needs_work"] and all(t["er"] <= e["top"][0]["er"] + 1 for t in e["needs_work"])
    assert e["sentiment"]["n"] == e["sentiment"]["positif"] + e["sentiment"]["netral"] + e["sentiment"]["negatif"]
    assert e["findings"] and all(f["tone"] in {"good", "warn", "info"} and f["title"] and f["text"] for f in e["findings"])
    assert "Jangkauan" in e["method"] and "IEKP" in e["method"]


def test_effect_filters_and_validation(db_bulk, client, login):
    h = login("analis")
    allx = client.get("/api/effect", headers=h, params={"days": 0}).json()["kpi"]
    d30 = client.get("/api/effect", headers=h).json()  # default 30 hari
    assert d30["period"]["days"] == 30 and 0 < d30["kpi"]["drafts"] < allx["drafts"] and d30["kpi"]["reach"] < allx["reach"]
    iss = client.get("/api/effect", headers=h, params={"days": 0, "issue_id": 1}).json()
    assert 0 < iss["kpi"]["drafts"] < allx["drafts"] and len(iss["by_issue"]) == 1
    prov = client.get("/api/effect", headers=h, params={"days": 0, "province": "35"}).json()["kpi"]
    assert 0 < prov["drafts"] < allx["drafts"]
    empty = client.get("/api/effect", headers=h, params={"since": "2000-01-01", "until": "2000-01-02"}).json()
    assert empty["kpi"]["drafts"] == 0 and empty["kpi"]["reach"] == 0 and empty["findings"][0]["title"] == "Belum ada naskah tayang"
    assert client.get("/api/effect", headers=h, params={"province": "99"}).status_code == 422
    assert client.get("/api/effect", params={"days": 7}).status_code == 401
    assert client.get("/api/effect/docx").status_code == 401


def test_effect_docx_and_media_audience(db_bulk, client, login):
    h = login("pimpinan")
    r = client.get("/api/effect/docx", headers=h, params={"days": 90})
    assert r.status_code == 200 and "wordprocessingml" in r.headers["content-type"] and "laporan-efektivitas-dampak" in r.headers["content-disposition"]
    xml = zipfile.ZipFile(io.BytesIO(r.content)).read("word/document.xml").decode()
    for kata in ("Laporan Efektivitas", "Efektivitas per kanal", "Dampak per isu (IEKP)", "Temuan", "Instagram (akun resmi)", "Cara menghitung"):
        assert kata in xml
    m = client.get("/api/crud/media_partners", headers=login("operator"), params={"per_page": 100}).json()["items"]
    assert m and all(x["audience"] > 0 for x in m)
    ro = login("redaktur")
    it = m[0]
    body = {k: it[k] for k in ("name", "type", "province_code", "url", "contact", "active")} | {"audience": 123000}
    assert client.put(f"/api/crud/media_partners/{it['id']}", headers=ro, json=body).status_code == 200
    assert client.get(f"/api/crud/media_partners/{it['id']}", headers=ro).json()["audience"] == 123000
    assert client.put(f"/api/crud/media_partners/{it['id']}", headers=ro, json=body | {"audience": -5}).status_code == 422


def test_periodic_reports_include_effectiveness(db_bulk, client, login):
    h = login("pimpinan")
    # laporan baru: snapshot efektivitas disimpan dan ringkasan eksekutif menyebutnya
    new = client.post("/api/reports", headers=h, json={"period": "mingguan"})
    assert new.status_code in (200, 201), new.text
    r = client.get(f"/api/reports/{new.json()['id']}", headers=h).json()
    e = r["content"]["effect"]
    assert e["snapshot"] is True and e["kpi"]["drafts"] > 0 and e["prev"]["kpi"]["reach"] >= 0
    assert e["kpi"]["reach"] == sum(c["reach"] for c in e["channels"])
    if e["prev"]["kpi"]["reach"] > 0:
        assert abs(e["delta"]["reach"] - (e["kpi"]["reach"] - e["prev"]["kpi"]["reach"]) / e["prev"]["kpi"]["reach"]) < 1e-3
        assert any(f["title"] == "Dibanding periode sebelumnya" for f in e["findings"])
    assert "Sebaran konten menjangkau" in r["summary"]
    # angka laporan = angka halaman efektivitas untuk periode yang sama
    page = client.get("/api/effect", headers=h, params={"since": r["period_start"], "until": r["period_end"]}).json()
    assert page["kpi"]["drafts"] == e["kpi"]["drafts"] and page["kpi"]["reach"] == e["kpi"]["reach"] and page["kpi"]["engagement"] == e["kpi"]["engagement"]
    # laporan lama (tanpa snapshot) dihitung ulang saat dibuka dan ditandai
    cands = [x for x in client.get("/api/reports", headers=h).json() if x["id"] != new.json()["id"]]
    legacy, lr = next(((x, r2) for x in cands if (r2 := client.get(f"/api/reports/{x['id']}", headers=h).json())["content"]["effect"]["snapshot"] is False), (None, None))
    assert legacy, "harus ada laporan lama tanpa snapshot"
    le = lr["content"]["effect"]
    assert le["snapshot"] is False
    lp = client.get("/api/effect", headers=h, params={"since": lr["period_start"], "until": lr["period_end"]}).json()
    assert lp["kpi"]["reach"] == le["kpi"]["reach"] and lp["kpi"]["drafts"] == le["kpi"]["drafts"]
    # DOCX memuat bagian efektivitas (baru maupun lama)
    for rid in (new.json()["id"], legacy["id"]):
        d = client.get(f"/api/reports/{rid}/docx", headers=h)
        xml = zipfile.ZipFile(io.BytesIO(d.content)).read("word/document.xml").decode()
        has = client.get(f"/api/reports/{rid}", headers=h).json()["content"]["effect"]["kpi"]["drafts"] > 0
        assert d.status_code == 200 and "Efektivitas &amp; dampak sebaran konten" in xml
        assert ("Periode ini" in xml and "Sebelumnya" in xml) if has else "Tidak ada naskah tayang pada periode ini" in xml
    assert client.get(f"/api/reports/{new.json()['id']}").status_code == 401


def test_reports_list_flags_empty_and_creates_fresh_reports(db_bulk, client, login):
    import os
    import pathlib
    from datetime import datetime, timezone

    h = login("pimpinan")
    marker = pathlib.Path(os.environ["SISTRA_DATA_DIR"]) / ".reports-v2"
    marker.unlink(missing_ok=True)  # meniru basis data lama: pembuatan laporan terkini sekali jalan belum berjalan
    lst = client.get("/api/reports", headers=h).json()
    assert marker.exists() and all(isinstance(x["empty"], bool) for x in lst)
    today = datetime.now(timezone.utc).strftime("%Y-%m-%dT00:00:00")
    fresh = [x for x in lst if x["auto"] and x["period_end"].startswith(today) and x["period"] in ("mingguan", "bulanan")]
    assert {x["period"] for x in fresh} == {"mingguan", "bulanan"}  # laporan terkini terbit otomatis
    assert any(x["period"] == "bulanan" and x["auto"] and x["period_end"][8:10] == "01" for x in lst)  # bulanan awal bulan
    # laporan yang berisi muncul di atas laporan kosong; yang berisi benar-benar punya aktivitas
    full = next(x for x in lst if not x["empty"])
    c = client.get(f"/api/reports/{full['id']}", headers=h).json()["content"]
    assert sum(int(k["value"]) for k in c["kpi"] if k["label"] in ("Naskah disusun", "Naskah tayang", "Pengiriman kanal web")) > 0 or c["effect"]["kpi"]["drafts"] > 0
    empties = [x for x in lst if x["empty"]]
    assert empties, "data contoh harus memuat contoh periode tanpa aktivitas"
    ce = client.get(f"/api/reports/{empties[0]['id']}", headers=h)
    assert ce.json()["summary"] and ce.status_code == 200
    # tidak dobel pada permintaan berikutnya
    assert len(client.get("/api/reports", headers=h).json()) == len(lst)
    # admin boleh menyusun laporan; operator tidak
    assert client.post("/api/reports", headers=login("admin"), json={"period": "mingguan"}).status_code == 201
    assert client.post("/api/reports", headers=login("operator"), json={"period": "mingguan"}).status_code == 403


def test_report_survives_agent_failure_and_has_simulation_mode(db_bulk, client, login):
    import json
    import os
    import pathlib
    import subprocess

    root = pathlib.Path(__file__).resolve().parents[1]
    # 1) SISTRA AGENT "tersedia" tetapi panggilannya gagal: ringkasan otomatis memakai mode simulasi, laporan tetap terbit
    code = ('require "src/app.php"; init_schema(); $id = build_report(null, "harian", false); '
            'echo json_encode(["id" => $id, "row" => one("SELECT ai_mode, summary FROM reports WHERE id = ?", [$id]), "fb" => $GLOBALS["SISTRA_AI_FALLBACK"] ?? null]);')
    out = subprocess.run(["php", "-r", code], cwd=root, capture_output=True, text=True, check=True,
                         env={**os.environ, "SISTRA_AI_FORCE_LIVE": "1", "SISTRA_DATA_DIR": os.environ["SISTRA_DATA_DIR"]}).stdout
    j = json.loads(out[out.index("{"):])
    assert j["row"]["ai_mode"] == "simulasi" and j["row"]["summary"].startswith("[SIMULASI]") and j["fb"]
    # 2) mode simulasi dipilih pengguna; ringkasan dapat disusun ulang tanpa mengubah angka laporan
    h = login("admin")
    r = client.post("/api/reports", headers=h, json={"period": "mingguan", "simulasi": True})
    assert r.status_code == 201 and r.json()["ai_mode"] == "simulasi" and r.json()["ai_fallback"] is None
    rid = r.json()["id"]
    before = client.get(f"/api/reports/{rid}", headers=h).json()
    s = client.post(f"/api/reports/{rid}/summary", headers=h, json={"simulasi": True})
    assert s.status_code == 200 and s.json()["ai_mode"] == "simulasi" and s.json()["summary"].startswith("[SIMULASI]")
    s2 = client.post(f"/api/reports/{rid}/summary", headers=h, json={})  # tanpa kunci SISTRA AGENT: tetap simulasi, tidak galat
    assert s2.status_code == 200 and s2.json()["ai_mode"] == "simulasi"
    after = client.get(f"/api/reports/{rid}", headers=h).json()
    assert after["content"]["kpi"] == before["content"]["kpi"] and after["summary"]
    assert client.post(f"/api/reports/{rid}/summary", headers=login("operator"), json={}).status_code == 403
    assert client.post("/api/reports/999999/summary", headers=h, json={}).status_code == 404
    # 3) daftar laporan tidak pernah gagal karena SISTRA AGENT
    assert client.get("/api/reports", headers=h).status_code == 200

    # 4) asisten/ringkasan pimpinan (/api/ai/chat) juga jatuh ke simulasi saat SISTRA AGENT galat
    code = ('require "src/app.php"; init_schema(); $u = one("SELECT * FROM users WHERE username = ?", ["admin"]) ?: one("SELECT * FROM users LIMIT 1"); '
            'echo json_encode(ai_chat($u, [["role" => "user", "content" => "Susun ringkasan eksekutif"]], "dashboard-eksekutif", "ctx"));')
    out = subprocess.run(["php", "-r", code], cwd=root, capture_output=True, text=True, check=True,
                         env={**os.environ, "SISTRA_AI_FORCE_LIVE": "1", "SISTRA_DATA_DIR": os.environ["SISTRA_DATA_DIR"]}).stdout
    c = json.loads(out[out.index("{"):])
    assert c["mode"] == "simulasi" and c["reply"] and c["fallback"]

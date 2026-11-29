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

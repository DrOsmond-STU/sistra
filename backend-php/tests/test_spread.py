"""Sebaran penayangan: media berita (nama + URL), akun medsos per platform, dan kanal web."""
import pytest

from conftest import PASSWORD, _cli

PLATFORMS = {"x", "instagram", "facebook", "tiktok", "youtube", "threads"}


@pytest.fixture(scope="module")
def db_bulk():
    _cli("reset", "--demo", "--bulk", f"--password={PASSWORD}")
    yield


def _tayang(client, h, n=5):
    return [d["id"] for d in client.get("/api/drafts", headers=h, params={"status": "tayang"}).json()[:n]]


def test_spread_single_draft_complete_and_consistent(db_bulk, client, login):
    h = login("redaktur")
    ids = _tayang(client, h, 8)
    assert ids
    counts = client.get("/api/spread/counts", headers=h, params={"ids": ",".join(map(str, ids))}).json()
    for i in ids:
        s = client.get("/api/spread", headers=h, params={"draft_id": i}).json()
        assert s["drafts"] == 1
        m = s["media"]
        assert m["count"] >= 1 and len(m["items"]) == m["count"] == m["pickups"]  # satu naskah: satu pemuatan per media
        for it in m["items"]:
            assert it["name"] and it["url"].startswith("https://") and it["type"] in {"daring", "cetak", "tv", "radio"}
            assert it["links"] and it["links"][0]["url"].startswith(it["url"] + "/berita/") and it["links"][0]["headline"]
        assert {p["platform"] for p in s["social"]["by_platform"]} == PLATFORMS
        assert s["social"]["posts"] >= 3
        assert s["social"]["accounts"] == sum(p["accounts"] for p in s["social"]["by_platform"]) == sum(len(p["items"]) for p in s["social"]["by_platform"])
        for p in s["social"]["by_platform"]:
            assert p["accounts"] == p["official"] + p["partner"]
            for a in p["items"]:
                assert a["handle"] and a["kind"] in {"resmi", "mitra"} and a["posts"] >= 1 and a["links"]
        assert s["web"]["channels"] >= 1 and s["web"]["items"][0]["name"]
        # hitungan ringkas di daftar harus sama dengan rincian
        c = counts[str(i)]
        assert c["media"] == m["pickups"] and c["social_total"] == s["social"]["posts"] and c["web"] == s["web"]["deliveries"]
        assert {k: v for k, v in c["social"].items() if v} == {p["platform"]: p["posts"] for p in s["social"]["by_platform"] if p["posts"]}


def test_spread_aggregate_filters_and_validation(db_bulk, client, login):
    h = login("pimpinan")
    allx = client.get("/api/spread", headers=h).json()
    total = len(client.get("/api/drafts", headers=h, params={"status": "tayang"}).json())
    assert allx["drafts"] >= total > 0 and allx["media"]["count"] > 100 and allx["social"]["accounts"] > 100 and allx["web"]["channels"] >= 38
    assert len(allx["media"]["by_type"]) == 4 and sum(t["pickups"] for t in allx["media"]["by_type"]) == allx["media"]["pickups"]
    # per isu / provinsi / periode adalah himpunan bagian
    sub = client.get("/api/spread", headers=h, params={"issue_id": 1}).json()
    assert 0 < sub["drafts"] < allx["drafts"] and sub["media"]["pickups"] < allx["media"]["pickups"]
    prov = client.get("/api/spread", headers=h, params={"province": "35"}).json()
    assert 0 < prov["drafts"] < allx["drafts"]
    d30 = client.get("/api/spread", headers=h, params={"days": 30}).json()
    assert d30["drafts"] <= allx["drafts"]
    rng = client.get("/api/spread", headers=h, params={"since": "2000-01-01", "until": "2000-01-02"}).json()
    assert rng["drafts"] == 0 and rng["media"]["count"] == 0 and rng["social"]["posts"] == 0
    assert client.get("/api/spread", headers=h, params={"province": "99"}).status_code == 422
    assert client.get("/api/spread", headers=h, params={"since": "kemarin"}).status_code == 422
    assert client.get("/api/spread").status_code == 401
    assert client.get("/api/spread/counts").status_code == 401
    assert client.get("/api/spread/counts", headers=h).json() == {}


def test_every_published_draft_has_spread_and_media_urls(db_bulk, client, login):
    h = login("admin")
    media = client.get("/api/crud/media_pickups", headers=h, params={"per_page": 5}).json()
    assert media["total"] >= 500
    assert client.get("/api/crud/media_partners", headers=h, params={"per_page": 100}).json()["items"]
    assert all(x["url"].startswith("https://") for x in client.get("/api/crud/media_partners", headers=h, params={"per_page": 100}).json()["items"])
    ids = _tayang(client, h, 300)
    counts = {}
    for i in range(0, len(ids), 100):
        counts.update(client.get("/api/spread/counts", headers=h, params={"ids": ",".join(map(str, ids[i:i + 100]))}).json())
    assert len(counts) == len(ids)
    assert all(c["media"] >= 1 and c["web"] >= 1 and c["social_total"] >= 3 for c in counts.values())


def test_media_pickup_crud_rules(db_bulk, client, login):
    op, ro = login("operator"), login("redaktur")
    d = _tayang(client, op, 1)[0]
    partners = client.get("/api/crud/media_partners", headers=op, params={"per_page": 100}).json()["items"]
    taken = {it["partner_id"] for it in client.get("/api/crud/media_pickups", headers=op, params={"per_page": 100, "draft_id": d}).json()["items"]}
    sp = client.get("/api/spread", headers=op, params={"draft_id": d}).json()
    before = sp["media"]["count"]
    free = next(p for p in partners if p["active"] and p["id"] not in {m["id"] for m in sp["media"]["items"]} and p["id"] not in taken)
    body = {"draft_id": d, "partner_id": free["id"], "headline": "Pemerintah perluas layanan (uji)", "url": free["url"] + "/berita/uji-1", "source": "manual"}
    r = client.post("/api/crud/media_pickups", headers=op, json=body)
    assert r.status_code == 201, r.text
    assert client.get("/api/spread", headers=op, params={"draft_id": d}).json()["media"]["count"] == before + 1
    assert client.post("/api/crud/media_pickups", headers=op, json=body).status_code == 409  # media sama tidak dicatat dua kali
    assert client.post("/api/crud/media_pickups", headers=op, json={**body, "url": "bukan-url"}).status_code == 422
    assert client.post("/api/crud/media_pickups", headers=login("auditor"), json=body).status_code == 403
    pid = r.json()["id"]
    assert client.delete(f"/api/crud/media_pickups/{pid}", headers=ro).status_code in (200, 204)
    assert client.get("/api/spread", headers=op, params={"draft_id": d}).json()["media"]["count"] == before


def test_report_docx_contains_spread_section(db_bulk, client, login):
    import io, zipfile
    h = login("pimpinan")
    rid = client.get("/api/reports", headers=h).json()[0]["id"]
    r = client.get(f"/api/reports/{rid}/docx", headers=h)
    assert r.status_code == 200
    xml = zipfile.ZipFile(io.BytesIO(r.content)).read("word/document.xml").decode()
    assert "Sebaran penayangan" in xml and "Instagram" in xml and "Jenis media berita" in xml


def test_delivery_history_for_published_draft(db_bulk, client, login):
    from datetime import datetime, timedelta, timezone
    h = login("redaktur")
    ids = _tayang(client, h, 6)
    for i in ids:
        r = client.get("/api/spread/history", headers=h, params={"draft_id": i})
        assert r.status_code == 200
        j = r.json()
        ev = j["events"]
        assert ev == sorted(ev, key=lambda e: e["at"], reverse=True)  # terbaru di atas
        kinds = {e["channel"] for e in ev}
        assert {"web", "medsos", "media", "status"} <= kinds
        sp = client.get("/api/spread", headers=h, params={"draft_id": i}).json()
        assert j["summary"]["media"] == sp["media"]["pickups"]
        assert j["summary"]["web"]["terkirim"] == sp["web"]["deliveries"]
        assert j["summary"]["medsos"]["diunggah"] + 0 >= 1
        for e in ev:
            assert e["count"] >= 1 and e["items"] and e["title"] and e["tone"] in {"good", "warn", "bad", "info", "muted"}
            assert e["count"] >= len(e["items"]) or len(e["items"]) == 80
            assert all(it["url"] is None or it["url"].startswith("https://") for it in e["items"])
        # kejadian pengiriman tidak mendahului penayangan/persetujuan naskahnya (toleransi untuk naskah yang baru disetujui)
        d = client.get(f"/api/drafts/{i}", headers=h).json()
        base = d.get("published_at") or d["approved_at"]
        if base and datetime.fromisoformat(base.replace("Z", "+00:00")) < datetime.now(timezone.utc) - timedelta(hours=3):
            early = [e for e in ev if e["channel"] in {"medsos", "paket", "media", "web"} and e["kind"] not in {"ditarik"} and e["at"] < base[:19]]
            assert not early, early[:2]
    assert client.get("/api/spread/history", headers=h, params={"draft_id": 999999}).status_code == 404
    assert client.get("/api/spread/history", headers=h).status_code == 422 or client.get("/api/spread/history", headers=h).status_code == 404
    assert client.get("/api/spread/history", params={"draft_id": ids[0]}).status_code == 401


def test_delivery_history_records_new_sends(db_bulk, client, login):
    op, ro = login("operator"), login("redaktur")
    d = next(x for x in client.get("/api/drafts", headers=op, params={"status": "disetujui"}).json() if not x.get("province_code"))
    before = client.get("/api/spread/history", headers=op, params={"draft_id": d["id"]}).json()
    # kirim ke kanal web nasional + dua akun medsos, lalu batalkan satu tugas
    r = client.post("/api/m7/distribute", headers=op, json={"draft_id": d["id"], "scope": "nasional"})
    assert r.status_code == 200 and r.json()["sent"] >= 1
    accs = [a for a in client.get("/api/m6/accounts", headers=op).json() if a["active"] and a["scope"] == "nasional"][:2]
    made = []
    for a in accs:
        t = client.post("/api/m6/tasks", headers=ro, json={"draft_id": d["id"], "account_ids": [a["id"]], "override_quota": True})
        assert t.status_code == 201, t.text
        made += t.json()
    assert client.post(f"/api/m6/tasks/{made[0]['id']}/cancel", headers=ro).status_code == 200
    j = client.get("/api/spread/history", headers=op, params={"draft_id": d["id"]}).json()
    b, a = before["summary"], j["summary"]
    assert a["web"]["terkirim"] >= 1 and a["medsos"]["menunggu"] == b["medsos"]["menunggu"] + 1 and a["medsos"]["batal"] == b["medsos"]["batal"] + 1
    web = [e for e in j["events"] if e["channel"] == "web" and e["kind"] == "terkirim"]
    assert web and web[0]["actor"] and web[0]["count"] == a["web"]["terkirim"] and web[0]["items"][0]["label"]
    sumk = lambda hist, k: sum(e["count"] for e in hist["events"] if e["kind"] == k)
    assert sumk(j, "tugas") == sumk(before, "tugas") + 2
    batal = [e for e in j["events"] if e["kind"] == "batal"]
    assert len(batal) == 1 and batal[0]["actor"] == "Redaktur (contoh)" and batal[0]["items"][0]["label"].endswith(accs[0]["handle"])
    assert any(e["kind"] == "tayang" for e in j["events"])  # penyaluran pertama menjadikan naskah Tayang
    assert len(j["events"]) > len(before["events"])

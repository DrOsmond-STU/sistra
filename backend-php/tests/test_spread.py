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

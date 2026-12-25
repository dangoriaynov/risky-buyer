"""The central API through its HTTP surface (no network, a throwaway database)."""
import importlib
import io
import contextlib
import os
import shutil
import sys
from pathlib import Path
from urllib.parse import quote

import pytest
from fastapi.testclient import TestClient

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))


@pytest.fixture
def api(tmp_path, monkeypatch):
    """A fresh app on its own database; api.key(scope) mints a key the way the CLI does."""
    monkeypatch.setenv("RB_DB", str(tmp_path / "rb.db"))
    for name in ("app.main", "app.manage"):
        sys.modules.pop(name, None)
    main = importlib.import_module("app.main")
    manage = importlib.import_module("app.manage")
    client = TestClient(main.app)

    def key(scope="write", domain="shop.example", **options):
        out = io.StringIO()
        with contextlib.redirect_stdout(out):
            manage.create_key(domain, scope, **options)
        return {"Authorization": "Bearer " + out.getvalue().splitlines()[1].strip()}

    client.key, client.main, client.manage = key, main, manage
    return client


ENTRY = {"uuid": "11111111-2222-3333-4444-555555555555", "phone": "+359 888 123 456", "name": "Ivan Ivanov"}


def test_only_a_write_key_adds_entries_and_only_the_owner_changes_them(api):
    assert api.post("/v1/entries", json={"entries": [ENTRY]}).status_code == 401
    assert api.post("/v1/entries", json={"entries": [ENTRY]}, headers=api.key("read")).status_code == 403
    owner, other = api.key("write", "a.example"), api.key("write", "b.example")
    assert api.post("/v1/entries", json={"entries": [ENTRY]}, headers=owner).json()["upserted"] == 1
    assert api.post("/v1/entries", json={"entries": [dict(ENTRY, name="Someone Else")]}, headers=other).json()["upserted"] == 0
    api.delete("/v1/entries/" + ENTRY["uuid"], headers=other)
    listed = api.get("/v1/entries", headers=other).json()["entries"]
    assert [(e["name_raw"], e["source_site"], e["status"]) for e in listed] == [("Ivan Ivanov", "a.example", "active")]


@pytest.mark.parametrize("query", ["", "?since=2000-01-01"])
def test_the_list_is_read_only_with_a_key(api, query):
    api.post("/v1/entries", json={"entries": [ENTRY]}, headers=api.key())
    for headers, code in (({}, 401), ({"Authorization": "Bearer wrong"}, 403)):
        r = api.get("/v1/entries" + query, headers=headers)
        assert r.status_code == code and "Ivan" not in r.text and "888" not in r.text
    assert len(api.get("/v1/entries" + query, headers=api.key("read")).json()["entries"]) == 1


def test_a_revoked_key_stops_working_and_the_others_go_on(api, capsys):
    leaked, good = api.key("write", "a.example"), api.key("write", "b.example")
    api.get("/v1/whoami", headers=leaked)
    assert api.manage.main(["list-keys"]) == 0
    rows = [line.split("\t") for line in capsys.readouterr().out.splitlines()[1:]]
    used = {site: last for _, site, _, _, _, last in rows}
    assert used == {"a.example": api.main.now_iso()[:10], "b.example": "unknown"}
    key_id = next(r[0] for r in rows if r[1] == "a.example")
    assert api.manage.main(["revoke-key", key_id[:4]]) == 1  # too short to be sure
    assert api.get("/v1/whoami", headers=leaked).status_code == 200
    assert api.manage.main(["revoke-key", key_id]) == 0
    assert api.get("/v1/whoami", headers=leaked).status_code == 403
    assert api.post("/v1/entries", json={"entries": [ENTRY]}, headers=leaked).status_code == 403
    assert api.get("/v1/whoami", headers=good).status_code == 200


def test_a_key_can_have_a_last_day(api, monkeypatch):
    short, endless = api.key("read", days=30), api.key("read")
    assert api.get("/v1/entries", headers=short).status_code == 200
    later = api.main.utc_text(api.main.datetime.timedelta(days=31))
    monkeypatch.setattr(api.main, "now_iso", lambda: later)
    assert api.get("/v1/entries", headers=short).status_code == 403
    assert api.get("/v1/entries", headers=endless).status_code == 200


def test_a_database_of_an_earlier_version_is_brought_up_to_date(api):
    conn = api.main.db()
    conn.executescript("""DROP TABLE api_keys;
        CREATE TABLE api_keys (key_hash TEXT PRIMARY KEY, site_domain TEXT, scope TEXT DEFAULT 'read', created_at TEXT);
        DROP TABLE entries;
        CREATE TABLE entries (uuid TEXT PRIMARY KEY, phone_norm TEXT DEFAULT '', phone_raw TEXT DEFAULT '',
            name_norm TEXT DEFAULT '', name_raw TEXT DEFAULT '', reason TEXT DEFAULT 'other', note TEXT DEFAULT '',
            source_site TEXT DEFAULT '', status TEXT DEFAULT 'active', updated_at TEXT);
        INSERT INTO entries (uuid, name_raw, status, updated_at) VALUES
            ('entry-NEW', 'N', 'active', '2030-02-02 00:00:00'), ('entry-old', 'O', 'active', '2030-01-01 00:00:00'),
            ('entry-gone', 'G', 'removed', '2029-01-01 00:00:00');""")
    conn.close()
    api.main.init_db()
    api.main.init_db()
    owner = api.key()
    assert api.get("/v1/whoami", headers=owner).status_code == 200
    assert follow(api, owner)[0] == [["old", "new", "gone"]]


def stored(api):
    conn = api.main.db()
    rows = [dict(r) for r in conn.execute("SELECT * FROM entries")]
    conn.close()
    return rows


def assert_erased(row):
    assert row["uuid"] == ENTRY["uuid"] and row["status"] == "removed" and row["updated_at"]
    assert {k: row[k] for k in PERSONAL} == dict.fromkeys(PERSONAL, "")


PERSONAL = ("phone_norm", "phone_raw", "name_norm", "name_raw", "note")


@pytest.mark.parametrize("how", ["delete", "push"])
def test_removing_an_entry_erases_the_person(api, how):
    owner = api.key()
    api.post("/v1/entries", json={"entries": [dict(ENTRY, note="did not collect")]}, headers=owner)
    if how == "delete":
        api.delete("/v1/entries/" + ENTRY["uuid"], headers=owner)
    else:
        api.post("/v1/entries", json={"entries": [dict(ENTRY, status="removed")]}, headers=owner)
    assert_erased(stored(api)[0])
    assert api.get("/v1/entries", headers=owner).json()["entries"] == []
    # stores still learn that it is gone
    assert_erased(api.get("/v1/entries?since=2000-01-01", headers=owner).json()["entries"][0])
    assert b"Ivan" not in Path(api.main.DB_PATH).read_bytes()


def test_a_removed_entry_does_not_come_back_with_a_later_push(api):
    """A store restored from a backup, or a copy of it, still has the person in its own list."""
    owner, also = api.key(), {"uuid": "still-listed", "name": "Petar Petrov"}
    api.post("/v1/entries", json={"entries": [ENTRY]}, headers=owner)
    api.delete("/v1/entries/" + ENTRY["uuid"], headers=owner)
    r = api.post("/v1/entries", json={"entries": [ENTRY, also]}, headers=owner)
    assert r.json() == {"ok": True, "upserted": 1}
    assert [e["uuid"] for e in api.get("/v1/entries", headers=owner).json()["entries"]] == ["still-listed"]
    assert_erased(next(e for e in stored(api) if e["uuid"] == ENTRY["uuid"]))


def test_only_the_owner_erases_through_a_push(api):
    api.post("/v1/entries", json={"entries": [ENTRY]}, headers=api.key("write", "a.example"))
    r = api.post("/v1/entries", json={"entries": [dict(ENTRY, status="removed")]}, headers=api.key("write", "b.example"))
    assert r.json()["upserted"] == 0 and stored(api)[0]["name_raw"] == ENTRY["name"]


def test_entries_removed_before_erasing_existed_are_cleaned_at_start(api):
    owner = api.key()
    api.post("/v1/entries", json={"entries": [ENTRY, dict(ENTRY, uuid="active-one")]}, headers=owner)
    conn = api.main.db()
    conn.execute("UPDATE entries SET status = 'removed', updated_at = '2001-01-01 00:00:00' WHERE uuid = ?", (ENTRY["uuid"],))
    conn.commit()
    conn.close()
    # not served even before the restart
    assert_erased(api.get("/v1/entries?since=2000-01-01", headers=owner).json()["entries"][0])
    api.main.init_db()
    gone, kept = sorted(stored(api), key=lambda r: r["status"], reverse=True)
    assert_erased(gone)
    assert gone["updated_at"] > "2001-01-01 00:00:00"  # so stores that copied it get the empty version
    assert kept["name_raw"] == ENTRY["name"]
    before = stored(api)
    api.main.init_db()
    assert stored(api) == before


def push(api, headers, *names, **fields):
    entries = [dict(ENTRY, uuid=f"entry-{name}", name=name, **fields) for name in names]
    assert api.post("/v1/entries", json={"entries": entries}, headers=headers).status_code == 200


def follow(api, headers, cursor=0):
    """What a store does: asks until nothing is left. Returns the ids it got, page by page, and its new cursor."""
    pages = []
    while True:
        answer = api.get(f"/v1/entries?cursor={cursor}", headers=headers).json()
        pages.append([e["uuid"].removeprefix("entry-") for e in answer["entries"]])
        cursor = answer["cursor"]
        if not answer["has_more"]:
            return pages, cursor


def test_a_store_gets_a_long_list_page_by_page(api, monkeypatch):
    monkeypatch.setattr(api.main, "PAGE", 2)
    owner = api.key()
    push(api, owner, "one", "two", "three", "four", "five")
    pages, cursor = follow(api, owner)
    assert pages == [["one", "two"], ["three", "four"], ["five"]]
    assert follow(api, owner, cursor) == ([[]], cursor)


def test_no_change_is_missed_however_close_in_time(api, monkeypatch):
    monkeypatch.setattr(api.main, "now_iso", lambda: "2030-01-01 00:00:00")  # one second holds it all
    owner = api.key()
    push(api, owner, "zoe", "bob")
    pages, cursor = follow(api, owner)
    assert pages == [["zoe", "bob"]]
    push(api, owner, "ann")
    push(api, owner, "zoe", note="changed")
    api.delete("/v1/entries/entry-bob", headers=owner)
    pages, cursor = follow(api, owner, cursor)
    assert pages == [["ann", "zoe", "bob"]]
    assert follow(api, owner, cursor)[0] == [[]]


def test_a_store_that_asks_by_time_misses_nothing_either(api, monkeypatch):
    clock = ["2030-01-01 00:00:00"]
    monkeypatch.setattr(api.main, "now_iso", lambda: clock[0])
    monkeypatch.setattr(api.main, "PAGE_WITHOUT_CURSOR", 2)
    owner = api.key()
    for name in ("one", "two", "three"):
        clock[0] = f"2030-01-01 00:00:0{len(name)}"
        push(api, owner, name)
    first = api.get("/v1/entries", headers=owner).json()
    assert (len(first["entries"]), first["has_more"], first["now"]) == (2, True, "2030-01-01 00:00:03")
    clock[0] = "2030-01-01 00:00:09"
    monkeypatch.setattr(api.main, "PAGE_WITHOUT_CURSOR", 10)
    second = api.get("/v1/entries?since=" + first["now"], headers=owner).json()
    assert "entry-three" in [e["uuid"] for e in second["entries"]] and second["now"] == clock[0]
    push(api, owner, "late")  # in the second the store has just asked in
    third = api.get("/v1/entries?since=" + second["now"], headers=owner).json()
    assert [e["uuid"] for e in third["entries"]] == ["entry-late"]


@pytest.fixture
def backup(api, tmp_path):
    """backup() keeps the database as it is; what it returns brings that database back."""
    def make():
        shutil.copy(api.main.DB_PATH, tmp_path / "backup")
        return lambda: shutil.copy(tmp_path / "backup", api.main.DB_PATH)
    return make


@pytest.mark.parametrize("pushed_since", [(), ("bob", "cid", "dan", "eve")], ids=["at once", "after new changes"])
def test_a_cursor_from_before_a_restored_backup_starts_over(api, backup, pushed_since):
    owner = api.key()
    push(api, owner, "ann", "bob", "cid")
    cursor = follow(api, owner)[1]
    restore = backup()
    api.delete("/v1/entries/entry-ann", headers=owner)
    cursor = follow(api, owner, cursor)[1]
    restore()
    push(api, owner, *pushed_since)
    pages, cursor = follow(api, owner, cursor)
    assert "ann" in pages[0]  # the owner learns that the person is back, and removes them again
    assert follow(api, owner, cursor) == ([[]], cursor)


def test_a_removal_of_what_a_restored_backup_does_not_know_still_reaches_the_stores(api, backup):
    owner, reader = api.key("write", "a.example"), api.key("read", "b.example")
    restore = backup()
    push(api, owner, "ann")
    cursor = follow(api, reader)[1]
    restore()
    gone = {"entries": [{"uuid": "entry-ann", "status": "removed"}]}
    assert api.post("/v1/entries", json=gone, headers=owner).json()["upserted"] == 1
    entry, = api.get(f"/v1/entries?cursor={cursor}", headers=reader).json()["entries"]
    assert (entry["uuid"], entry["status"], entry["source_site"], entry["name_raw"]) == ("entry-ann", "removed", "a.example", "")
    push(api, owner, "ann")
    assert [e["status"] for e in stored(api)] == ["removed"]


def test_a_repeated_removal_is_not_a_change(api):
    """Stores repeat all their removals at every sync; the others must not read them anew each time."""
    owner = api.key()
    push(api, owner, "ann")
    gone = {"entries": [{"uuid": "entry-ann", "status": "removed"}]}
    assert api.post("/v1/entries", json=gone, headers=owner).json()["upserted"] == 1
    before = stored(api)
    assert api.post("/v1/entries", json=gone, headers=owner).json()["upserted"] == 0
    api.delete("/v1/entries/entry-ann", headers=owner)
    assert stored(api) == before


def test_an_id_in_other_letters_is_the_same_id(api):
    """The stores' databases do not tell cases apart: a second row would push the first one out of their copy."""
    owner, other = api.key("write", "a.example"), api.key("write", "b.example")
    push(api, owner, "ann", "bob")
    for status in ("removed", "active"):
        entry = dict(ENTRY, uuid="ENTRY-Ann", status=status)
        assert api.post("/v1/entries", json={"entries": [entry]}, headers=other).json()["upserted"] == 0
    assert [(e["uuid"], e["status"]) for e in stored(api)] == [("entry-ann", "active"), ("entry-bob", "active")]
    api.post("/v1/entries", json={"entries": [{"uuid": "ENTRY-ANN", "status": "removed"}]}, headers=owner)
    api.delete("/v1/entries/Entry-BOB", headers=owner)
    assert [(e["uuid"], e["status"]) for e in stored(api)] == [("entry-ann", "removed"), ("entry-bob", "removed")]


def test_an_odd_cursor_is_refused(api):
    for cursor in ("-1", "x", str(2**70)):
        assert api.get("/v1/entries?cursor=" + cursor, headers=api.key()).status_code == 422


@pytest.mark.parametrize("uuid", [
    pytest.param("x" * 65, id="too long"),
    pytest.param("short", id="too short"),
    pytest.param("../../etc/passwd", id="not an id"),
    pytest.param("<script>alert(1)</script>", id="markup"),
])
def test_an_entry_with_a_made_up_id_is_not_stored(api, uuid):
    r = api.post("/v1/entries", json={"entries": [dict(ENTRY, uuid=uuid)]}, headers=api.key())
    assert r.json()["upserted"] == 0 and stored(api) == []
    api.post("/v1/entries", json={"entries": [{"uuid": uuid, "status": "removed"}]}, headers=api.key())
    api.delete("/v1/entries/" + quote(uuid, safe=""), headers=api.key())
    assert stored(api) == []


def test_one_push_is_bounded(api):
    many = [dict(ENTRY, uuid="%036d" % i) for i in range(api.main.MAX_ENTRIES + 1)]
    assert api.post("/v1/entries", json={"entries": many}, headers=api.key()).status_code == 422
    assert api.post("/v1/entries", json={"entries": many[:-1]}, headers=api.key()).json()["upserted"] == api.main.MAX_ENTRIES


def test_a_push_that_breaks_halfway_stores_nothing(api, monkeypatch):
    calls = iter(["Good One"])
    monkeypatch.setattr(api.main, "norm_name", lambda s: next(calls))
    with pytest.raises(Exception):
        api.post("/v1/entries", json={"entries": [ENTRY, dict(ENTRY, uuid="second-one")]}, headers=api.key())
    assert stored(api) == []


def test_an_oversized_body_is_refused_before_it_is_parsed(api):
    big = "x" * (api.main.MAX_BODY_BYTES + 1)
    r = api.post("/v1/appeal", content=big, headers={"Content-Type": "application/json"})
    assert r.status_code == 413


def test_the_appeal_form_runs_out_per_visitor(api):
    per_ip = api.main.APPEALS_PER_IP[0]
    codes = [api.post("/v1/appeal", json={"message": "please remove me"}).status_code for _ in range(per_ip + 1)]
    assert codes == [200] * per_ip + [429]
    # the honeypot path stores nothing and spends nothing
    assert api.post("/v1/appeal", json={"message": "x", "website": "spam"}).status_code == 200


def test_the_appeal_form_takes_no_more_than_is_kept(api):
    """What the server would cut off silently must not fit in the field."""
    import re
    fields = {"name": "ap-name", "phone": "ap-phone", "message": "ap-msg"}
    limits = {f: int(re.search(rf'id="{i}" maxlength="(\d+)"', api.get("/").text)[1]) for f, i in fields.items()}
    api.post("/v1/appeal", json={f: "x" * n for f, n in limits.items()})
    with api.main.session() as conn:
        row = conn.execute("SELECT name, phone, message FROM appeals").fetchone()
    assert {f: len(row[f]) for f in fields} == limits


def test_an_empty_appeal_spends_nothing(api):
    codes = [api.post("/v1/appeal", json={"message": " "}).status_code for _ in range(api.main.APPEALS_PER_IP[0] + 1)]
    assert set(codes) == {400}
    assert api.post("/v1/appeal", json={"message": "please remove me"}).status_code == 200


def test_many_appeals_from_others_do_not_close_the_form(api, monkeypatch, capsys):
    monkeypatch.setattr(api.main, "APPEALS_TOTAL", (2, 86400))
    monkeypatch.setattr(api.main, "APPEALS_PER_IP", (100, 3600))
    monkeypatch.setattr(api.main, "APPEALS_HELD_MAX", 2)
    assert [api.post("/v1/appeal", json={"message": f"m{n}"}).status_code for n in range(5)] == [200] * 4 + [429]
    api.manage.main(["appeals"])
    printed = capsys.readouterr().out.splitlines()
    assert ["[new]" in line for line in printed] == [True, True, False, False]


def test_a_crowd_of_visitors_neither_closes_the_form_nor_resets_the_daily_total(api, monkeypatch, capsys):
    monkeypatch.setattr(api.main, "HITS_MAX", 3)
    monkeypatch.setattr(api.main, "APPEALS_TOTAL", (2, 86400))
    for n in range(8):
        crowd = TestClient(api.main.app, client=(f"198.51.100.{n}", 50000))
        assert crowd.post("/v1/appeal", json={"message": "m"}).status_code == 200
    assert len(api.main._hits) == 3
    api.manage.main(["appeals"])
    assert capsys.readouterr().out.count("[new]") == 2


def test_appeals_are_erased_by_number_or_all_held_at_once(api, monkeypatch, capsys):
    monkeypatch.setattr(api.main, "APPEALS_TOTAL", (2, 86400))
    for n in range(4):
        api.post("/v1/appeal", json={"message": f"m{n}"})

    def left(*command):
        code = api.manage.main(["erase-appeals", *command])
        capsys.readouterr()
        api.manage.main(["appeals"])
        return code, sorted(line.split()[0] for line in capsys.readouterr().out.splitlines())
    assert left("1", "3") == (0, ["#2", "#4"])
    assert left("--held") == (0, ["#2"])
    assert left("99") == (1, ["#2"])
    with pytest.raises(SystemExit):
        api.manage.main(["erase-appeals"])


@pytest.mark.parametrize("one, other, same", [
    ("198.51.100.1", "198.51.100.2", False),
    ("2001:db8:1:1::1", "2001:db8:1:1::2", True),
    ("2001:db8:1:1::1", "2001:db8:1:2::1", False),
])
def test_who_counts_as_one_visitor(api, one, other, same):
    def appeals(address, count):
        client = TestClient(api.main.app, client=(address, 50000))
        return [client.post("/v1/appeal", json={"message": "m"}).status_code for _ in range(count)][-1]
    assert appeals(one, api.main.APPEALS_PER_IP[0]) == 200
    assert appeals(other, 1) == (429 if same else 200)


def test_the_proxy_names_the_visitor_behind_cloudflare():
    vhost = (Path(__file__).resolve().parent.parent / "deploy" / "nginx-riskybuyer.conf").read_text()
    assert "real_ip_header CF-Connecting-IP;" in vhost and "set_real_ip_from 0.0.0.0/0" not in vhost


@pytest.mark.parametrize("path", ["/", "/terms", "/v1/entries", "/healthz", "/missing"])
def test_every_answer_carries_the_browser_policy(api, path):
    h = api.get(path).headers
    assert h["x-content-type-options"] == "nosniff" and h["x-frame-options"] == "DENY"
    assert "frame-ancestors 'none'" in h["content-security-policy"]


@pytest.mark.parametrize("path", ["/", "/terms", "/privacy"])
def test_a_page_runs_only_its_own_inline_script(api, path):
    import base64, hashlib, re
    r = api.get(path)
    script_src = next(d for d in r.headers["content-security-policy"].split(";") if d.strip().startswith("script-src"))
    bodies = re.findall(r"<script>(.*?)</script>", r.text, re.S)
    assert bodies and "'unsafe-inline'" not in script_src
    for body in bodies:
        assert "'sha256-" + base64.b64encode(hashlib.sha256(body.encode()).digest()).decode() + "'" in script_src


@pytest.mark.parametrize("path", ["/static/app.js", "/missing.css"])
def test_a_missing_file_is_never_cached(api, path):
    r = api.get(path)
    assert r.status_code == 404 and r.headers["cache-control"] == "no-store"


@pytest.mark.parametrize("path", ["/docs", "/redoc", "/openapi.json"])
def test_no_api_docs(api, path):
    assert api.get(path).status_code == 404


def test_the_unit_trusts_forwarded_headers_from_the_proxy_only():
    unit = (Path(__file__).resolve().parent.parent / "deploy" / "risky-buyer.service").read_text()
    assert "--forwarded-allow-ips=*" not in unit


def test_the_unit_matches_the_layout_of_the_host():
    unit = (Path(__file__).resolve().parent.parent / "deploy" / "risky-buyer.service").read_text()
    for line in ("User=risky-buyer", "WorkingDirectory=/opt/risky-buyer/server",
                 "EnvironmentFile=-/etc/risky-buyer/risky-buyer.env", "ReadWritePaths=/var/lib/riskybuyer"):
        assert line in unit.splitlines()


def test_every_appeal_is_printed_whole(api, monkeypatch, capsys):
    monkeypatch.setattr(api.main, "APPEALS_PER_IP", (1000, 3600))
    monkeypatch.setattr(api.main, "APPEALS_TOTAL", (1000, 86400))
    message = "x" * 1990 + " the end"
    for _ in range(201):
        api.post("/v1/appeal", json={"message": message})
    api.manage.main(["appeals"])
    printed = capsys.readouterr().out.splitlines()
    assert len(printed) == 201 and all(line.endswith(message) for line in printed)


def test_appeals_are_printed_without_control_characters(api, capsys):
    api.post("/v1/appeal", json={"name": "A\x1b[2JB", "message": "line\r\nnext"})
    api.manage.main(["appeals"])
    out = capsys.readouterr().out
    assert "\x1b" not in out and "\r" not in out and "A?[2JB" in out


@pytest.mark.parametrize("path, kind", [("/favicon.ico", "image/png"), ("/apple-touch-icon.png", "image/png"),
                                        ("/favicon.svg", "image/svg+xml")])
def test_tab_icons_are_served(api, path, kind):
    r = api.get(path)
    assert r.status_code == 200 and r.headers["content-type"].startswith(kind)


@pytest.mark.parametrize("page", ["/", "/terms", "/privacy"])
def test_every_page_links_the_tab_icons(api, page):
    html = api.get(page).text
    assert '<link rel="icon" href="/favicon.svg" type="image/svg+xml">' in html
    assert '<link rel="apple-touch-icon" href="/apple-touch-icon.png">' in html

"""
riskybuyer.com — central shared blacklist API.

Every call to the list needs an API key: any scope reads (GET), only 'write'
changes it (POST/DELETE). The server stamps each entry with the key's site_domain,
so a client cannot forge ownership; updates/deletes only affect the owner's entries.

A removed entry keeps its id and status, so stores stop matching it, and loses
everything about the person.

Static site (landing, Terms, Privacy, tab icons) is served from app/static.
"""

import base64
import os
import re
import sqlite3
import hashlib
import ipaddress
import secrets
import datetime
import threading
import time
from collections import OrderedDict, deque
from contextlib import contextmanager
from typing import List, Optional

from fastapi import FastAPI, Header, HTTPException, Query, Request
from fastapi.responses import FileResponse, JSONResponse
from pydantic import BaseModel, Field

DB_PATH = os.environ.get("RB_DB", "/var/lib/riskybuyer/riskybuyer.db")
STATIC_DIR = os.path.join(os.path.dirname(__file__), "static")

# Largest honest request: one push of MAX_ENTRIES entries with every field full.
MAX_ENTRIES = 500
MAX_BODY_BYTES = 1024 * 1024

# One answer with the list; the rest follows by cursor.
PAGE = 1000
PAGE_WITHOUT_CURSOR = 10000  # stores with an older plugin ask by time

# The appeal form is open to anyone: a few per visitor. When all visitors together send more than
# APPEALS_TOTAL, the rest is kept aside as 'held', so a flood neither closes the form nor buries the real ones.
APPEALS_PER_IP = (5, 3600)
APPEALS_TOTAL = (200, 86400)
APPEALS_HELD_MAX = 5000


def _inline_script_hashes() -> str:
    """The pages carry their texts in one inline script each: only those exact scripts may run."""
    found = []
    for name in sorted(os.listdir(STATIC_DIR)):
        if name.endswith(".html"):
            with open(os.path.join(STATIC_DIR, name), encoding="utf-8") as f:
                for body in re.findall(r"<script>(.*?)</script>", f.read(), re.S):
                    digest = base64.b64encode(hashlib.sha256(body.encode()).digest()).decode()
                    found.append(f"'sha256-{digest}'")
    return " ".join(found)


SECURITY_HEADERS = {
    "X-Content-Type-Options": "nosniff",
    "X-Frame-Options": "DENY",
    "Referrer-Policy": "strict-origin-when-cross-origin",
    "Content-Security-Policy": (f"script-src 'self' {_inline_script_hashes()}; frame-ancestors 'none'; "
                                "base-uri 'self'; form-action 'self'; object-src 'none'"),
    "Strict-Transport-Security": "max-age=31536000",
}

app = FastAPI(title="riskybuyer", docs_url=None, redoc_url=None, openapi_url=None)


@app.middleware("http")
async def limits_and_headers(request: Request, call_next):
    declared = request.headers.get("content-length", "")
    if request.method in ("POST", "PUT", "PATCH", "DELETE"):
        # A body of unknown length would be read whole before any check could refuse it.
        if not declared.isdigit() and request.method != "DELETE":
            response = JSONResponse({"detail": "Length required"}, status_code=411)
        elif declared.isdigit() and int(declared) > MAX_BODY_BYTES:
            response = JSONResponse({"detail": "Request too large"}, status_code=413)
        else:
            response = await call_next(request)
    else:
        response = await call_next(request)
    for name, value in SECURITY_HEADERS.items():
        response.headers.setdefault(name, value)
    # Cloudflare would otherwise keep a 404 for a not-yet-deployed file for hours.
    if request.url.path.startswith("/v1/") or response.status_code >= 400:
        response.headers.setdefault("Cache-Control", "no-store")
    return response


_hits_lock = threading.Lock()
_hits: OrderedDict = OrderedDict()  # the longest silent first
HITS_MAX = 10000
ALL_APPEALS = "appeal:*"


def allow(key: str, limit: int, window: float, now: Optional[float] = None) -> bool:
    """Sliding window: at most `limit` accepted calls per `window` seconds for this key."""
    now = time.monotonic() if now is None else now
    with _hits_lock:
        q = _hits.setdefault(key, deque())
        while q and q[0] <= now - window:
            q.popleft()
        if len(q) >= limit:
            return False
        q.append(now)
        _hits.move_to_end(key)
        if len(_hits) > HITS_MAX:
            del _hits[next(k for k in _hits if k != ALL_APPEALS)]
        return True


def visitor(request: Request) -> str:
    """Who is asking: the address, or the /64 network, which is what one IPv6 subscriber gets."""
    host = request.client.host if request.client else "unknown"
    try:
        address = ipaddress.ip_address(host)
    except ValueError:
        return host
    return str(ipaddress.ip_network((address, 64), strict=False)) if address.version == 6 else host


# --------------------------------------------------------------------------- #
# DB                                                                          #
# --------------------------------------------------------------------------- #

def db() -> sqlite3.Connection:
    conn = sqlite3.connect(DB_PATH)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA secure_delete = ON")  # erased names and phones must not linger in the file
    return conn


@contextmanager
def session():
    """One unit of work: committed as a whole, or not at all, and the connection is always closed."""
    conn = db()
    try:
        with conn:
            yield conn
    finally:
        conn.close()


# What a removed entry holds instead of the person's data.
ERASED = {"phone_norm": "", "phone_raw": "", "name_norm": "", "name_raw": "", "reason": "other", "note": ""}
_HOLDS_DATA = " OR ".join(f"entries.{column} <> :{column}" for column in ERASED)
# The number of a change. Taken inside the write itself, so numbers follow the order of commits; times do not.
_NEXT_REV = "(SELECT COALESCE(MAX(rev), 0) + 1 FROM entries)"
_ERASE_SQL = (f"""
    INSERT INTO entries (uuid, source_site, status, updated_at, rev) VALUES (:uuid, :domain, 'removed', :now, {_NEXT_REV})
    ON CONFLICT(uuid) DO UPDATE SET status = excluded.status, updated_at = excluded.updated_at, rev = {_NEXT_REV}, """
              + ", ".join(f"{column} = :{column}" for column in ERASED)
              + f" WHERE entries.source_site = :domain AND (entries.status <> 'removed' OR {_HOLDS_DATA})")


def erase_entry(conn: sqlite3.Connection, uuid: str, domain: str) -> int:
    """Remove the owner's entry, keeping only its id. Returns the number of entries changed: stores repeat
    their removals at every sync, and a repeated one is no change.

    An id the server does not know is kept as removed too: other stores can have the entry from before
    the server went back to a backup.
    """
    return conn.execute(_ERASE_SQL, {**ERASED, "now": now_iso(), "uuid": uuid, "domain": domain}).rowcount


def erase_removed(conn: sqlite3.Connection) -> int:
    """Erase entries that were removed but still hold data (removed before erasing existed, or by hand).

    Their updated_at moves too, so stores that already copied the data receive the empty version.
    """
    found = conn.execute(f"SELECT uuid, source_site FROM entries WHERE status = 'removed' AND ({_HOLDS_DATA})", ERASED)
    return sum(erase_entry(conn, row["uuid"], row["source_site"]) for row in found.fetchall())


def add_columns(conn: sqlite3.Connection, table: str, columns: dict) -> list:
    """Bring a table made by an earlier version up to date. Returns the columns that were missing."""
    have = {row["name"] for row in conn.execute(f"PRAGMA table_info({table})")}
    missing = [name for name in columns if name not in have]
    for name in missing:
        conn.execute(f"ALTER TABLE {table} ADD COLUMN {name} {columns[name]}")
    return missing


def init_db() -> None:
    os.makedirs(os.path.dirname(DB_PATH), exist_ok=True)
    conn = db()
    conn.executescript(
        """
        CREATE TABLE IF NOT EXISTS entries (
            uuid TEXT PRIMARY KEY,
            phone_norm TEXT DEFAULT '',
            phone_raw TEXT DEFAULT '',
            name_norm TEXT DEFAULT '',
            name_raw TEXT DEFAULT '',
            reason TEXT DEFAULT 'other',
            note TEXT DEFAULT '',
            source_site TEXT DEFAULT '',
            status TEXT DEFAULT 'active',
            updated_at TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_entries_phone ON entries(phone_norm);
        CREATE INDEX IF NOT EXISTS idx_entries_updated ON entries(updated_at);
        CREATE TABLE IF NOT EXISTS api_keys (
            key_hash TEXT PRIMARY KEY,
            site_domain TEXT,
            scope TEXT DEFAULT 'read',
            created_at TEXT
        );
        CREATE TABLE IF NOT EXISTS appeals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT DEFAULT '',
            phone TEXT DEFAULT '',
            message TEXT DEFAULT '',
            status TEXT DEFAULT 'new',
            created_at TEXT
        );
        """
    )
    add_columns(conn, "api_keys", {"expires_at": "TEXT", "last_used_at": "TEXT",
                                   "last_cursor": "INTEGER NOT NULL DEFAULT 0"})
    if add_columns(conn, "entries", {"rev": "INTEGER NOT NULL DEFAULT 0"}):
        conn.execute("UPDATE entries SET rev = n FROM (SELECT uuid AS id, ROW_NUMBER() OVER (ORDER BY updated_at, rowid) AS n "
                     "FROM entries) WHERE uuid = id")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_entries_rev ON entries(rev)")
    conn.execute("UPDATE OR IGNORE entries SET uuid = lower(uuid) WHERE uuid <> lower(uuid)")  # see entry_id()
    erase_removed(conn)
    conn.commit()
    conn.close()


# --------------------------------------------------------------------------- #
# Helpers (normalization mirrors the WordPress plugin)                        #
# --------------------------------------------------------------------------- #

_NAME_RE = re.compile(r"[\W_]+", re.UNICODE)
_VALID_REASONS = {"uncollected", "fake", "abusive", "other"}
_UUID_RE = re.compile(r"[a-z0-9-]{8,64}\Z")


def entry_id(s: str) -> str:
    """In lower case, or '' when it is not an id. The databases of the stores do not tell cases apart, so two ids
    that differ only in case would stand in each other's way there."""
    s = s.strip().lower()
    return s if _UUID_RE.match(s) else ""


def norm_phone(s: Optional[str]) -> str:
    digits = re.sub(r"\D+", "", s or "")
    return digits[-9:] if len(digits) >= 9 else ""


def norm_name(s: Optional[str]) -> str:
    s = (s or "").lower()
    s = _NAME_RE.sub(" ", s)
    s = re.sub(r"\s+", " ", s).strip()
    return s if len(s) >= 3 else ""


def valid_reason(r: Optional[str]) -> str:
    return r if r in _VALID_REASONS else "other"


def utc_text(ahead: datetime.timedelta = datetime.timedelta()) -> str:
    return (datetime.datetime.now(datetime.timezone.utc) + ahead).strftime("%Y-%m-%d %H:%M:%S")


def now_iso() -> str:
    return utc_text()


init_db()  # down here because it uses now_iso()


def require_key(authorization: Optional[str]) -> sqlite3.Row:
    if not authorization or not authorization.lower().startswith("bearer "):
        raise HTTPException(status_code=401, detail="Missing API key")
    key = authorization.split(" ", 1)[1].strip()
    key_hash = hashlib.sha256(key.encode("utf-8")).hexdigest()
    with session() as conn:
        row = conn.execute("SELECT * FROM api_keys WHERE key_hash = ?", (key_hash,)).fetchone()
        if not row or (row["expires_at"] and row["expires_at"] <= now_iso()):
            raise HTTPException(status_code=403, detail="Invalid API key")
        today = now_iso()[:10]
        if row["last_used_at"] != today:  # the day is enough, and saves a write per request
            conn.execute("UPDATE api_keys SET last_used_at = ? WHERE key_hash = ?", (today, key_hash))
    return row


def require_write(authorization: Optional[str]) -> sqlite3.Row:
    row = require_key(authorization)
    if row["scope"] != "write":
        raise HTTPException(status_code=403, detail="Key is not authorized to write")
    return row


# --------------------------------------------------------------------------- #
# Schemas                                                                     #
# --------------------------------------------------------------------------- #

class EntryIn(BaseModel):
    uuid: Optional[str] = None
    phone: Optional[str] = ""
    name: Optional[str] = ""
    reason: Optional[str] = "other"
    note: Optional[str] = ""
    status: Optional[str] = "active"


class EntriesIn(BaseModel):
    entries: List[EntryIn] = Field(max_length=MAX_ENTRIES)


class AppealIn(BaseModel):
    name: Optional[str] = ""
    phone: Optional[str] = ""
    message: Optional[str] = ""
    website: Optional[str] = ""  # honeypot — must stay empty


# --------------------------------------------------------------------------- #
# API                                                                         #
# --------------------------------------------------------------------------- #

@app.get("/healthz")
def healthz():
    return {"ok": True}


@app.get("/v1/whoami")
def whoami(authorization: Optional[str] = Header(default=None)):
    """Validate an API key: returns its site_domain and scope, or 401/403."""
    row = require_key(authorization)
    return {"site_domain": row["site_domain"], "scope": row["scope"]}


_COLUMNS = "uuid, phone_norm, phone_raw, name_norm, name_raw, reason, note, source_site, status, updated_at"


@app.get("/v1/entries")
def list_entries(cursor: Optional[int] = Query(default=None, ge=0, lt=2**63), since: Optional[str] = None,
                 authorization: Optional[str] = Header(default=None)):
    """The list, or what changed in it.

    cursor=0 starts; each answer names the cursor to go on from, and has_more while something is left.
    since=<time> is the older way, kept for stores that have not updated: `now` is what they send next.
    """
    key = require_key(authorization)
    if since is not None and len(since) > 32:
        raise HTTPException(status_code=400, detail="Bad since")
    started = now_iso()
    with session() as conn:
        if cursor is not None:
            if cursor > key["last_cursor"]:
                cursor = 0  # never given to this key: the database went back to a backup, the store has to read it anew
            rows = conn.execute(f"SELECT rev, {_COLUMNS} FROM entries WHERE rev > ? ORDER BY rev LIMIT ?",
                                (cursor, PAGE + 1)).fetchall()
            reached = rows[:PAGE][-1]["rev"] if rows else cursor
            if reached > key["last_cursor"]:
                conn.execute("UPDATE api_keys SET last_cursor = MAX(last_cursor, ?) WHERE key_hash = ?",
                             (reached, key["key_hash"]))
        else:
            # >=: entries written later within the same second must not be missed; repeating one is harmless.
            rows = conn.execute(f"SELECT rev, {_COLUMNS} FROM entries WHERE "
                                + ("updated_at >= ?" if since else "status = 'active' AND ? IS NULL")
                                + " ORDER BY updated_at, rev LIMIT ?", (since or None, PAGE_WITHOUT_CURSOR + 1)).fetchall()
    size = PAGE if cursor is not None else PAGE_WITHOUT_CURSOR
    has_more, rows = len(rows) > size, rows[:size]
    entries = []
    for row in rows:
        entry = dict(row)
        del entry["rev"]
        entries.append(entry if entry["status"] == "active" else {**entry, **ERASED})
    if cursor is not None:
        return {"entries": entries, "cursor": reached, "has_more": has_more, "now": started}
    return {"entries": entries, "has_more": has_more, "now": rows[-1]["updated_at"] if has_more else started}


@app.post("/v1/entries")
def upsert_entries(payload: EntriesIn, authorization: Optional[str] = Header(default=None)):
    key = require_write(authorization)
    domain = key["site_domain"]
    upserted = 0
    with session() as conn:
        for e in payload.entries:
            uuid = entry_id((e.uuid or "").strip() or secrets.token_hex(16))
            if not uuid:
                continue
            if e.status == "removed":
                upserted += erase_entry(conn, uuid, domain)
                continue
            row = {
                "uuid": uuid,
                "phone_norm": norm_phone(e.phone),
                "phone_raw": (e.phone or "")[:64],
                "name_norm": norm_name(e.name),
                "name_raw": (e.name or "")[:191],
                "reason": valid_reason(e.reason),
                "note": (e.note or "")[:1000],
                "source_site": domain,
                "status": "active",
                "updated_at": now_iso(),
            }
            if not row["phone_norm"] and not row["name_norm"]:
                continue
            # Insert new; on uuid conflict, update ONLY if this key owns the row. A removed one stays removed:
            # a store restored from a backup still lists the person.
            upserted += conn.execute(
                f"""
                INSERT INTO entries (uuid, phone_norm, phone_raw, name_norm, name_raw,
                                     reason, note, source_site, status, updated_at, rev)
                VALUES (:uuid, :phone_norm, :phone_raw, :name_norm, :name_raw,
                        :reason, :note, :source_site, :status, :updated_at, {_NEXT_REV})
                ON CONFLICT(uuid) DO UPDATE SET
                    phone_norm = excluded.phone_norm, phone_raw = excluded.phone_raw,
                    name_norm = excluded.name_norm, name_raw = excluded.name_raw,
                    reason = excluded.reason, note = excluded.note,
                    status = excluded.status, updated_at = excluded.updated_at, rev = {_NEXT_REV}
                WHERE entries.source_site = :source_site AND entries.status <> 'removed'
                """,
                row,
            ).rowcount
    return {"ok": True, "upserted": upserted}


@app.post("/v1/appeal")
def submit_appeal(payload: AppealIn, request: Request):
    """Removal / wrongly-listed request. Honeypot-protected, open (no key)."""
    if ( payload.website or "" ).strip():
        return {"ok": True}  # bot filled the honeypot — silently drop
    name    = ( payload.name or "" ).strip()[:191]
    phone   = ( payload.phone or "" ).strip()[:64]
    message = ( payload.message or "" ).strip()[:2000]
    if "" == name and "" == phone and "" == message:
        raise HTTPException(status_code=400, detail="Empty appeal")
    too_many = HTTPException(status_code=429, detail="Too many requests, please try again later")
    if not allow("appeal:" + visitor(request), *APPEALS_PER_IP):
        raise too_many
    status = "new" if allow(ALL_APPEALS, *APPEALS_TOTAL) else "held"
    with session() as conn:
        if status == "held" and conn.execute("SELECT COUNT(*) FROM appeals WHERE status = 'held'").fetchone()[0] >= APPEALS_HELD_MAX:
            raise too_many
        conn.execute(
            "INSERT INTO appeals (name, phone, message, status, created_at) VALUES (?, ?, ?, ?, ?)",
            (name, phone, message, status, now_iso()),
        )
    return {"ok": True}


@app.delete("/v1/entries/{uuid}")
def delete_entry(uuid: str, authorization: Optional[str] = Header(default=None)):
    key = require_write(authorization)
    if entry_id(uuid):
        with session() as conn:
            erase_entry(conn, entry_id(uuid), key["site_domain"])
    return {"ok": True}


# --------------------------------------------------------------------------- #
# Static site                                                                 #
# --------------------------------------------------------------------------- #

@app.get("/")
def index():
    return FileResponse(os.path.join(STATIC_DIR, "index.html"))


@app.get("/terms")
def terms():
    return FileResponse(os.path.join(STATIC_DIR, "terms.html"))


@app.get("/privacy")
def privacy():
    return FileResponse(os.path.join(STATIC_DIR, "privacy.html"))


@app.get("/favicon.svg")
def favicon_svg():
    return FileResponse(os.path.join(STATIC_DIR, "favicon.svg"), media_type="image/svg+xml")


@app.get("/apple-touch-icon.png")
@app.get("/favicon.ico")
def touch_icon():
    return FileResponse(os.path.join(STATIC_DIR, "apple-touch-icon.png"), media_type="image/png")

"""Tiny management CLI.

Usage (from the server/ directory):
    python -m app.manage create-key <site_domain> <scope:read|write> [--days N]
    python -m app.manage list-keys
    python -m app.manage revoke-key <id from list-keys>
    python -m app.manage appeals
    python -m app.manage erase-appeals <id>... | --held
"""

import argparse
import datetime
import hashlib
import secrets
import sys

from app.main import init_db, now_iso, session, utc_text

ID_LENGTH = 12  # of the key's hash: enough to tell keys apart, useless for signing in


def create_key(domain: str, scope: str = "read", days: int = 0) -> None:
    scope = "write" if scope == "write" else "read"
    init_db()
    key = secrets.token_urlsafe(32)
    key_hash = hashlib.sha256(key.encode("utf-8")).hexdigest()
    expires = utc_text(datetime.timedelta(days=days)) if days else None
    with session() as conn:
        conn.execute(
            "INSERT INTO api_keys (key_hash, site_domain, scope, created_at, expires_at) VALUES (?, ?, ?, ?, ?)",
            (key_hash, domain, scope, now_iso(), expires),
        )
    print("API key for %s (scope=%s, id %s, %s):" % (
        domain, scope, key_hash[:ID_LENGTH], "expires " + expires if expires else "does not expire"))
    print(key)
    print("(store it now — only the SHA-256 hash is kept on the server)")


def list_keys() -> None:
    init_db()
    print("id\tsite\tscope\tcreated\texpires\tlast used")
    with session() as conn:
        for r in conn.execute("SELECT * FROM api_keys ORDER BY created_at"):
            print("\t".join((r["key_hash"][:ID_LENGTH], r["site_domain"], r["scope"], r["created_at"],
                             r["expires_at"] or "never", r["last_used_at"] or "unknown")))


def revoke_key(key_id: str) -> bool:
    """Works at once: the next request with this key is refused."""
    init_db()
    with session() as conn:
        found = [r for r in conn.execute("SELECT * FROM api_keys")
                 if len(key_id) >= ID_LENGTH and r["key_hash"].startswith(key_id)]
        if len(found) != 1:
            print("No key with id %s, see list-keys" % key_id)
            return False
        conn.execute("DELETE FROM api_keys WHERE key_hash = ?", (found[0]["key_hash"],))
    print("Revoked: %s (scope=%s)" % (found[0]["site_domain"], found[0]["scope"]))
    return True


def list_appeals() -> None:
    init_db()
    # Strangers wrote these: control characters would be obeyed by the terminal that prints them.
    clean = lambda v: "".join(c if c.isprintable() else "?" for c in (v or ""))
    with session() as conn:
        for r in conn.execute("SELECT id, created_at, status, name, phone, message FROM appeals ORDER BY status = 'held', created_at DESC LIMIT 200"):
            print("#%d [%s] %s | %s | %s | %s" % (r["id"], r["status"], r["created_at"], clean(r["name"]), clean(r["phone"]), clean(r["message"])[:120]))


def erase_appeals(ids=(), held: bool = False) -> int:
    """Answered or junk appeals: the person's name, phone and words do not outlive their purpose."""
    init_db()
    with session() as conn:
        if held:
            erased = conn.execute("DELETE FROM appeals WHERE status = 'held'").rowcount
        else:
            erased = sum(conn.execute("DELETE FROM appeals WHERE id = ?", (i,)).rowcount for i in ids)
    print("Erased: %d" % erased)
    return erased


def main(argv=None) -> int:
    parser = argparse.ArgumentParser(prog="python -m app.manage")
    commands = parser.add_subparsers(dest="command", required=True)
    create = commands.add_parser("create-key")
    create.add_argument("domain")
    create.add_argument("scope", nargs="?", default="read", choices=("read", "write"))
    create.add_argument("--days", type=int, default=0, help="the key stops working after this many days")
    commands.add_parser("list-keys")
    commands.add_parser("revoke-key").add_argument("id")
    commands.add_parser("appeals")
    erase = commands.add_parser("erase-appeals")
    which = erase.add_mutually_exclusive_group(required=True)
    which.add_argument("id", nargs="*", type=int, default=[])
    which.add_argument("--held", action="store_true", help="all appeals kept aside during a flood")
    args = parser.parse_args(argv)
    if args.command == "create-key":
        create_key(args.domain, args.scope, args.days)
    elif args.command == "list-keys":
        list_keys()
    elif args.command == "revoke-key":
        return 0 if revoke_key(args.id) else 1
    elif args.command == "erase-appeals":
        return 0 if erase_appeals(args.id, args.held) else 1
    else:
        list_appeals()
    return 0


if __name__ == "__main__":
    sys.exit(main())

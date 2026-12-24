"""Minimal server: page -> adapter -> validator -> memory -> core -> order -> reply.
Stdlib only. Admin + customer login + multiple chats per customer.
Run: python3 server.py (port 8765)
"""
import json
import os
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlparse, parse_qs

from adapters.website import to_contract, from_contract
from core.core import handle
from layers.validator import validate_message, validate_catalog
from layers import users

ROOT = Path(__file__).parent
_env = ROOT / ".env"
if _env.exists():  # secrets from env file only, never config/repo
    for _line in _env.read_text().splitlines():
        if "=" in _line and not _line.startswith("#"):
            _k, _v = _line.split("=", 1)
            os.environ.setdefault(_k.strip(), _v.strip())

CATALOG_FILE = ROOT / "catalog.json"
if not CATALOG_FILE.exists():
    CATALOG_FILE.write_text((ROOT / "examples/fake-catalog.json").read_text())


def catalog():
    return json.loads(CATALOG_FILE.read_text())


def now():
    return datetime.now(timezone.utc).isoformat()


class Handler(BaseHTTPRequestHandler):
    def _json(self, obj, code=200):
        body = json.dumps(obj, ensure_ascii=False).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.end_headers(); self.wfile.write(body)

    def _page(self, name):
        page = (ROOT / "ui" / name).read_bytes()
        self.send_response(200)
        self.send_header("Content-Type", "text/html; charset=utf-8")
        self.end_headers(); self.wfile.write(page)

    def _user(self):
        token = self.headers.get("X-Token", "")
        return users.user_for_token(token) if token else None

    def _admin_ok(self):
        key = os.environ.get("ADMIN_KEY", "")
        return bool(key) and self.headers.get("X-Admin-Key") == key

    def do_GET(self):
        path = urlparse(self.path).path
        if path == "/api/products":
            return self._json(catalog().get("products", []))
        if path == "/ui/alpine.min.js":
            body = (ROOT / "ui" / "alpine.min.js").read_bytes()
            self.send_response(200)
            self.send_header("Content-Type", "application/javascript")
            self.send_header("Cache-Control", "public, max-age=86400")
            self.end_headers(); self.wfile.write(body); return
        if path == "/admin":
            return self._page("admin.html")
        if path == "/api/chats":
            uid = self._user()
            if not uid:
                return self._json({"error": "login required"}, 401)
            return self._json([{"id": i, "title": t}
                               for i, t in users.list_chats(uid)])
        if path == "/history":
            uid = self._user()
            q = parse_qs(urlparse(self.path).query)
            chat_id = int(q.get("chat_id", ["0"])[0] or 0)
            if not uid or not users.owns_chat(uid, chat_id):
                return self._json({"error": "login required"}, 401)
            from layers.memory import history
            rows = history({"channel": "website",
                            "channel_account_id": "test-website",
                            "customer": {"id": str(uid)},
                            "chat_id": chat_id}, limit=50)
            return self._json([{"customer": c, "reply": r} for c, r in rows])
        if path == "/api/admin/users":
            if not self._admin_ok():
                return self._json({"error": "admin key required"}, 401)
            return self._json([{"id": i, "username": u}
                               for i, u in users.list_users()])
        if path == "/api/admin/orders":
            if not self._admin_ok():
                return self._json({"error": "admin key required"}, 401)
            import sqlite3
            c = sqlite3.connect(ROOT / "data.db")
            try:
                rows = c.execute("SELECT id, product_name, price, name, phone,"
                                 " address, status FROM orders ORDER BY id DESC").fetchall()
            except sqlite3.OperationalError:
                rows = []
            return self._json([{"id": r[0], "product": r[1], "price": r[2],
                                "name": r[3], "phone": r[4], "address": r[5],
                                "status": r[6]} for r in rows])
        if path == "/api/admin/catalog":
            if not self._admin_ok():
                return self._json({"error": "admin key required"}, 401)
            return self._json(catalog())
        if path == "/api/admin/catalog/demo.csv":
            if not self._admin_ok():
                return self._json({"error": "admin key required"}, 401)
            body = ("id,name,price,stock,description\n"
                    "p1,Cotton Panjabi,850,in_stock,সুতি পাঞ্জাবি\n"
                    "p2,Leather Wallet,650,out_of_stock,চামড়ার মানিব্যাগ\n").encode()
            self.send_response(200)
            self.send_header("Content-Type", "text/csv; charset=utf-8")
            self.send_header("Content-Disposition", "attachment; filename=catalog-demo.csv")
            self.end_headers(); self.wfile.write(body); return
        return self._page("customer.html")

    def do_POST(self):
        path = urlparse(self.path).path
        raw = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        if path == "/api/login":
            got = users.login(raw.get("username", ""), raw.get("password", ""), now())
            if not got:
                return self._json({"error": "wrong username or password"}, 401)
            return self._json({"token": got[0], "user_id": got[1]})
        if path == "/api/chats":
            uid = self._user()
            if not uid:
                return self._json({"error": "login required"}, 401)
            return self._json({"id": users.create_chat(uid, now())})
        if path == "/api/chats/delete":
            uid = self._user()
            if not uid:
                return self._json({"error": "login required"}, 401)
            if not users.delete_chat(uid, raw.get("chat_id")):
                return self._json({"error": "chat not found or not yours"}, 404)
            return self._json({"ok": True, "deleted": raw.get("chat_id")})
        if path == "/api/admin/users":
            if not self._admin_ok():
                return self._json({"error": "admin key required"}, 401)
            try:
                uid = users.create_user(raw["username"], raw["password"], now())
            except Exception as e:
                return self._json({"error": str(e)}, 400)
            return self._json({"id": uid})
        if path == "/api/admin/product":
            if not self._admin_ok():
                return self._json({"error": "admin key required"}, 401)
            name = (raw.get("name") or "").strip()
            if not name:
                return self._json({"error": "Product name required"}, 400)
            try:
                price = float(raw["price"]) if str(raw.get("price", "")).strip() else None
            except ValueError:
                return self._json({"error": "Price must be a number"}, 400)
            if price is not None and price < 0:
                return self._json({"error": "Price cannot be negative"}, 400)
            cat = catalog()
            if any(p["name"].lower() == name.lower() for p in cat.get("products", [])):
                return self._json({"error": f"'{name}' already exists — same name not allowed"}, 409)
            pid = "p" + str(len(cat.get("products", [])) + 1)
            cat.setdefault("products", []).append({
                "id": pid, "name": name,
                "price": price,
                "attributes": {"stock": raw.get("stock", "in_stock"),
                               "description": raw.get("description", "")}})
            validate_catalog(cat)
            CATALOG_FILE.write_text(json.dumps(cat, ensure_ascii=False))
            return self._json({"ok": True, "id": pid})
        if path == "/api/admin/catalog/fetch":
            if not self._admin_ok():
                return self._json({"error": "admin key required"}, 401)
            import urllib.request
            try:
                with urllib.request.urlopen(raw["url"], timeout=20) as r:
                    data = json.loads(r.read())
            except Exception as e:
                return self._json({"error": f"Catalog fetch failed: {e}"}, 502)
            incoming = data if isinstance(data, list) else data.get("products", [])
            cat = catalog()
            have = {p["id"] for p in cat.get("products", [])} | \
                   {p["name"].lower() for p in cat.get("products", [])}
            added = skipped = 0
            for prod in incoming:
                if prod.get("id") in have or (prod.get("name") or "").lower() in have:
                    skipped += 1; continue
                cat["products"].append(prod); added += 1
            validate_catalog(cat)
            CATALOG_FILE.write_text(json.dumps(cat, ensure_ascii=False))
            return self._json({"ok": True, "added": added, "skipped_same": skipped})
        if path == "/api/admin/config":
            if not self._admin_ok():
                return self._json({"error": "admin key required"}, 401)
            (ROOT / "config.json").write_text(json.dumps(raw, ensure_ascii=False))
            return self._json({"ok": True})
        if path == "/api/admin/catalog/upload":
            if not self._admin_ok():
                return self._json({"error": "admin key required"}, 401)
            # raw: {"csv": "..."} or catalog JSON; merge, skip same id/name
            incoming = raw.get("products", [])
            if raw.get("csv"):
                import csv as _csv, io
                for row in _csv.DictReader(io.StringIO(raw["csv"])):
                    incoming.append({
                        "id": (row.get("id") or "").strip(),
                        "name": (row.get("name") or "").strip(),
                        "price": float(row["price"]) if (row.get("price") or "").strip() else None,
                        "attributes": {"stock": (row.get("stock") or "in_stock").strip(),
                                       "description": (row.get("description") or "").strip()}})
            cat = catalog()
            have_ids = {p["id"] for p in cat.get("products", [])}
            have_names = {p["name"].lower() for p in cat.get("products", [])}
            added = skipped = 0
            for prod in incoming:
                if not prod.get("name") or prod.get("id") in have_ids \
                        or prod["name"].lower() in have_names:
                    skipped += 1; continue
                if not prod.get("id"):
                    prod["id"] = "p" + str(len(cat["products"]) + 1)
                cat["products"].append(prod); added += 1
                have_ids.add(prod["id"]); have_names.add(prod["name"].lower())
            validate_catalog(cat)
            CATALOG_FILE.write_text(json.dumps(cat, ensure_ascii=False))
            return self._json({"ok": True, "added": added, "skipped_same": skipped,
                               "total": len(cat["products"])})
        if path == "/api/admin/catalog":
            if not self._admin_ok():
                return self._json({"error": "admin key required"}, 401)
            validate_catalog(raw)
            CATALOG_FILE.write_text(json.dumps(raw, ensure_ascii=False))
            return self._json({"ok": True, "products": len(raw.get("products", []))})
        # /chat — logged-in customer, specific chat window
        uid = self._user()
        chat_id = raw.get("chat_id")
        if not uid or not chat_id or not users.owns_chat(uid, int(chat_id)):
            return self._json({"error": "login + chat required"}, 401)
        raw["customer_id"] = str(uid)
        message = to_contract(raw)
        message["chat_id"] = int(chat_id)
        validate_message(message)
        cat = catalog()
        validate_catalog(cat)
        cfg = {}
        if (ROOT / "config.json").exists():
            cfg = json.loads((ROOT / "config.json").read_text())
        reply = handle(message, cat, cfg)
        if "ORDER_JSON:" in reply["text"]:
            import re as _re
            m = _re.search(r"ORDER_JSON:\s*(\{.*\})", reply["text"], _re.S)
            reply["text"] = reply["text"].split("ORDER_JSON:")[0].strip()
            try:
                from layers.orders import place_order
                oid, errs = place_order(message, json.loads(m.group(1)), cat)
            except Exception as e:
                oid, errs = None, [str(e)]
            reply["text"] += (f"\nOrder #{oid} confirmed (pending)."
                              if oid else f"\nOrder save hoyni: {', '.join(errs)}")
        from layers.memory import save as save_memory
        save_memory(message, reply)
        with open(ROOT / "log.jsonl", "a") as f:
            f.write(json.dumps({"in": message, "out": reply}, ensure_ascii=False) + "\n")
        return self._json(from_contract(reply))

    def log_message(self, *a):
        pass


if __name__ == "__main__":
    print("http://localhost:8765")
    ThreadingHTTPServer(("127.0.0.1", 8765), Handler).serve_forever()

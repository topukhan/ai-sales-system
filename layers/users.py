"""Users + chat windows. Admin creates users; customer logs in;
each customer can have multiple chats, context isolated per chat."""
import hashlib
import secrets
import sqlite3
from pathlib import Path

DB = Path(__file__).parent.parent / "data.db"


def _conn():
    conn = sqlite3.connect(DB)
    conn.execute("CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY,"
                 " username TEXT UNIQUE, pw_hash TEXT, created_at TEXT)")
    conn.execute("CREATE TABLE IF NOT EXISTS sessions (token TEXT PRIMARY KEY,"
                 " user_id INTEGER, created_at TEXT)")
    conn.execute("CREATE TABLE IF NOT EXISTS chats (id INTEGER PRIMARY KEY,"
                 " user_id INTEGER, title TEXT, created_at TEXT)")
    return conn


def _hash(pw):
    return hashlib.sha256(pw.encode()).hexdigest()


def create_user(username, password, now):
    with _conn() as c:
        cur = c.execute("INSERT INTO users (username, pw_hash, created_at)"
                        " VALUES (?,?,?)", (username, _hash(password), now))
        return cur.lastrowid


def login(username, password, now):
    with _conn() as c:
        row = c.execute("SELECT id FROM users WHERE username=? AND pw_hash=?",
                        (username, _hash(password))).fetchone()
        if not row:
            return None
        token = secrets.token_urlsafe(24)
        c.execute("INSERT INTO sessions VALUES (?,?,?)", (token, row[0], now))
        return token, row[0]


def user_for_token(token):
    with _conn() as c:
        row = c.execute("SELECT user_id FROM sessions WHERE token=?",
                        (token,)).fetchone()
        return row[0] if row else None


def list_users():
    with _conn() as c:
        return c.execute("SELECT id, username FROM users").fetchall()


def create_chat(user_id, now):
    with _conn() as c:
        cur = c.execute("INSERT INTO chats (user_id, title, created_at)"
                        " VALUES (?,?,?)", (user_id, "New chat", now))
        return cur.lastrowid


def list_chats(user_id):
    with _conn() as c:
        return c.execute("SELECT id, title FROM chats WHERE user_id=?"
                         " ORDER BY id DESC", (user_id,)).fetchall()


def owns_chat(user_id, chat_id):
    with _conn() as c:
        return bool(c.execute("SELECT 1 FROM chats WHERE id=? AND user_id=?",
                              (chat_id, user_id)).fetchone())


def delete_chat(user_id, chat_id):
    """Delete own chat + its messages. Orders are business records: kept."""
    with _conn() as c:
        if not c.execute("SELECT 1 FROM chats WHERE id=? AND user_id=?",
                         (chat_id, user_id)).fetchone():
            return False
        c.execute("DELETE FROM chats WHERE id=?", (chat_id,))
        try:
            c.execute("DELETE FROM messages WHERE chat_id=?", (str(chat_id),))
        except Exception:
            pass
        return True

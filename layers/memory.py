"""Conversation memory in SQLite (stdlib, one file, no server).

One row per exchange. Core asks for a customer's last N exchanges;
storage can move to MySQL/Postgres later behind this same interface.
"""
import sqlite3
from pathlib import Path

DB = Path(__file__).parent.parent / "data.db"


def _conn():
    conn = sqlite3.connect(DB)
    conn.execute(
        "CREATE TABLE IF NOT EXISTS messages ("
        "id INTEGER PRIMARY KEY, channel TEXT, channel_account_id TEXT,"
        "customer_id TEXT, chat_id TEXT, customer_text TEXT, reply_text TEXT, created_at TEXT)"
    )
    cols = [r[1] for r in conn.execute("PRAGMA table_info(messages)")]
    if "chat_id" not in cols:
        conn.execute("ALTER TABLE messages ADD COLUMN chat_id TEXT")
    return conn


def save(message, reply):
    with _conn() as conn:
        conn.execute(
            "INSERT INTO messages (channel, channel_account_id, customer_id,"
            " chat_id, customer_text, reply_text, created_at) VALUES (?,?,?,?,?,?,?)",
            (message["channel"], message["channel_account_id"],
             message["customer"]["id"], message.get("chat_id"),
             message["text"], reply["text"], message["timestamp"]),
        )


def history(message, limit=10):
    """Last exchanges for this customer on this channel account, oldest first."""
    with _conn() as conn:
        rows = conn.execute(
            "SELECT customer_text, reply_text FROM messages"
            " WHERE channel=? AND channel_account_id=? AND customer_id=?"
            " AND chat_id IS ?"
            " ORDER BY id DESC LIMIT ?",
            (message["channel"], message["channel_account_id"],
             message["customer"]["id"], message.get("chat_id"), limit),
        ).fetchall()
    return list(reversed(rows))

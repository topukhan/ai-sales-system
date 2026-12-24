"""Order Tool: the model proposes, this tool disposes.

Core never saves orders itself. When the model emits an ORDER_JSON line
(customer confirmed + gave name/phone/address), server parses it and
calls place_order(), which validates and stores. Invalid = explicit
error list, nothing saved.
"""
import re
import sqlite3
from pathlib import Path

DB = Path(__file__).parent.parent / "data.db"


def place_order(message, order, catalog):
    errors = []
    name = (order.get("name") or "").strip()
    phone = re.sub(r"[\s-]", "", str(order.get("phone") or ""))
    address = (order.get("address") or "").strip()
    product_id = order.get("product_id")
    product = next((p for p in catalog.get("products", [])
                    if p["id"] == product_id), None)
    if not name:
        errors.append("name missing")
    if not re.fullmatch(r"(\+?880|0)1[3-9]\d{8}", phone):
        errors.append("phone invalid (need BD mobile)")
    if len(address) < 5:
        errors.append("address too short")
    if product is None:
        errors.append("product not in catalog")
    elif (product.get("attributes") or {}).get("stock") == "out_of_stock":
        errors.append("product out of stock")
    if errors:
        return None, errors
    conn = sqlite3.connect(DB)
    conn.execute(
        "CREATE TABLE IF NOT EXISTS orders (id INTEGER PRIMARY KEY,"
        " channel TEXT, channel_account_id TEXT, customer_id TEXT,"
        " product_id TEXT, product_name TEXT, price REAL, name TEXT,"
        " phone TEXT, address TEXT, status TEXT, created_at TEXT)")
    cur = conn.execute(
        "INSERT INTO orders (channel, channel_account_id, customer_id,"
        " product_id, product_name, price, name, phone, address, status,"
        " created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)",
        (message["channel"], message["channel_account_id"],
         message["customer"]["id"], product["id"], product["name"],
         product.get("price"), name, phone, address, "pending",
         message["timestamp"]))
    conn.commit()
    order_id = cur.lastrowid
    conn.close()
    return order_id, []

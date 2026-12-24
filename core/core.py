"""AI Core (placeholder brain).

Sees only contract formats: common message in, common reply out.
Catalog comes as a snapshot in contract format. No channel knowledge,
no provider knowledge. The real model plugs in here later via config;
for the first slice this is a simple rule-based stand-in so the
end-to-end flow can be verified without any provider.
"""


def _model_reply(message, catalog, config=None):
    """Real model via provider plug; None if no provider configured."""
    try:
        from providers import gemini
    except ImportError:
        return None
    if not gemini.available():
        return None
    import json as _json
    try:
        from layers.memory import history
        past = history(message)
    except Exception:
        past = []
    convo = "".join(f"Customer: {c}\nAssistant: {r}\n" for c, r in past)
    cfg = config or {}
    prompt = (
        f"You are the sales assistant of {cfg.get('shop_name', 'the shop')}. "
        + (f"Tone: {cfg['tone']}. " if cfg.get('tone') else "")
        + "Reply in the SAME language/script "
        "the customer used: Bangla script -> Bangla, Banglish (Bangla in "
        "English letters) -> Banglish, English -> English. Short, 1-2 sentences.\n"
        "Greeting rules (strict): reply 'ওয়ালাইকুম আসসালাম' / 'Wa alaikum assalam' "
        "ONLY if the customer's CURRENT message contains salam, and only once. "
        "Your own previous greeting is NOT a customer greeting — never answer it. "
        "If the customer did not give salam, no salam/wa-alaikum at all; neutral "
        "greeting or straight to the answer. Never repeat greetings on later turns. "
        "Use NO religious expression at all (ইনশাআল্লাহ, আলহামদুলিল্লাহ, in shaa Allah, Alhamdulillah) unless the customer used one first in this conversation. Never "
        "as filler. For unavailable/out-of-stock products say naturally e.g. "
        "'দুঃখিত, এই প্রোডাক্টটা এখন নেই।' and offer alternative/human — NEVER "
        "pair আলহামদুলিল্লাহ with unavailability.\n"
        "Rules: quote ONLY products/prices/stock from the catalog below. "
        "If it is not in the catalog, say you do not have that information "
        "and offer a human. Never invent price or stock.\n"
        "Orders: if customer wants to order, collect name, phone, address "
        "step by step. Only when you have all three AND customer confirms, "
        "end your reply with a line: ORDER_JSON: {\"product_id\": \"...\", "
        "\"name\": \"...\", \"phone\": \"...\", \"address\": \"...\"}\n"
        f"Catalog: {_json.dumps(catalog.get('products', []), ensure_ascii=False)}\n"
        + (f"Conversation so far:\n{convo}" if convo else "")
        + f"Customer: {message.get('text')}"
    )
    try:
        return gemini.generate(prompt)
    except Exception:
        return None  # fall back to rules, never break the chat


def handle(message: dict, catalog: dict, config: dict) -> dict:
    text = (message.get("text") or "").lower()
    reply = _model_reply(message, catalog, config)

    for product in (catalog.get("products", []) if reply is None else []):
        attrs = product.get("attributes") or {}
        names = [product["name"].lower()] + [t.lower() for t in attrs.get("tags", [])]
        if any(name and name in text for name in names):
            if attrs.get("stock") == "out_of_stock":
                reply = f"দুঃখিত, {product['name']} এখন stock-এ নেই।"
            else:
                reply = f"{product['name']}-এর দাম {product['price']} টাকা। অর্ডার করতে চান?"
            break

    if reply is None:
        # Not in catalog: never invent. Hand off / say so.
        reply = "দুঃখিত, এই তথ্যটা আমার কাছে নেই। একজন মানুষের সাথে কথা বলতে চান?"

    return {
        "in_reply_to": message["message_id"],
        "channel": message["channel"],
        "channel_account_id": message["channel_account_id"],
        "customer_id": message["customer"]["id"],
        "type": "text",
        "text": reply,
        "quick_replies": ["Order now", "Talk to human"],
    }

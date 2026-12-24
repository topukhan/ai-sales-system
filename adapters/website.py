"""Website chat adapter: raw web payload -> common message contract.

Raw web payload (what the test page sends):
    {"text": "...", "customer_id": "...", "customer_name": "..."}
The core never sees this shape; it only sees the contract message.
"""
import uuid
from datetime import datetime, timezone


def to_contract(raw, channel_account_id="test-website"):
    if not raw or not raw.get("text"):
        raise ValueError("website adapter: no text in raw payload")
    return {
        "message_id": uuid.uuid4().hex,
        "channel": "website",
        "channel_account_id": channel_account_id,
        "customer": {
            "id": raw.get("customer_id") or "anonymous",
            "name": raw.get("customer_name"),
            "phone": None,
        },
        "type": "text",
        "text": raw["text"],
        "attachments": [],
        "timestamp": datetime.now(timezone.utc).isoformat(),
        "raw": raw,
    }


def from_contract(reply):
    """Common reply -> what the web page displays."""
    return {"text": reply["text"], "quick_replies": reply.get("quick_replies", [])}

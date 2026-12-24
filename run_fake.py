"""Smallest end-to-end slice: fake message + fake catalog -> core -> reply -> log.
No real channel, no real provider. Run: python3 run_fake.py
"""
import json
import pathlib

from core.core import handle
from layers.validator import validate_catalog, validate_message

ROOT = pathlib.Path(__file__).parent


def load(name):
    return json.loads((ROOT / name).read_text(encoding="utf-8"))


def main():
    message = load("examples/fake-message.json")
    catalog = load("examples/fake-catalog.json")
    config = {}

    validate_message(message)
    validate_catalog(catalog)
    print("Validator: OK")

    reply = handle(message, catalog, config)

    print("IN :", message["text"])
    print("OUT:", reply["text"])

    log = ROOT / "log.jsonl"
    with log.open("a", encoding="utf-8") as f:
        f.write(json.dumps({"message": message, "reply": reply}, ensure_ascii=False) + "\n")
    print("Logged to log.jsonl")


if __name__ == "__main__":
    main()

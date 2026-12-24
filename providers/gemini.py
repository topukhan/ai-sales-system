"""Gemini provider plug. Key from env GEMINI_API_KEY (never config/repo).
Swap provider = new module with same generate(prompt) -> str shape.
"""
import json
import os
import urllib.request

MODEL = os.environ.get("AI_MODEL", "gemini-2.5-flash")


def available():
    return bool(os.environ.get("GEMINI_API_KEY"))


def generate(prompt):
    key = os.environ["GEMINI_API_KEY"]
    url = f"https://generativelanguage.googleapis.com/v1beta/models/{MODEL}:generateContent"
    body = json.dumps({"contents": [{"parts": [{"text": prompt}]}],
                       "generationConfig": {"maxOutputTokens": 512,
                                            "thinkingConfig": {"thinkingBudget": 0}}}).encode()
    req = urllib.request.Request(url, data=body, headers={
        "Content-Type": "application/json", "x-goog-api-key": key})
    with urllib.request.urlopen(req, timeout=30) as r:
        data = json.loads(r.read())
    return data["candidates"][0]["content"]["parts"][0]["text"].strip()

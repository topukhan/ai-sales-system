"""Run all test cases. One command, easy for Topu / Muse / any agent.
Run from repo root: python3 eval/run_eval.py
"""
import json
import pathlib
import sys

ROOT = pathlib.Path(__file__).parent.parent
sys.path.insert(0, str(ROOT))

from core.core import handle
from layers.validator import validate_catalog, validate_message


def main():
    catalog = json.loads((ROOT / "examples/fake-catalog.json").read_text(encoding="utf-8"))
    cases = json.loads((ROOT / "eval/test-cases.json").read_text(encoding="utf-8"))
    validate_catalog(catalog)

    failed = 0
    for i, case in enumerate(cases, 1):
        message = {
            "message_id": f"eval-{i}",
            "channel": "messenger",
            "channel_account_id": "TEST_PAGE",
            "customer": {"id": "cust-1", "name": None, "phone": None},
            "type": "text",
            "text": case["message_text"],
            "attachments": [],
            "timestamp": "2026-12-23T15:00:00+06:00",
            "raw": {},
        }
        validate_message(message)
        reply = handle(message, catalog, {})
        # Golden cases: AI wording varies, so never exact-match the sentence.
        # Check required facts are present and forbidden facts are absent.
        missing = [s for s in case.get("must_include", []) if s not in reply["text"]]
        forbidden = [s for s in case.get("must_not_include", []) if s in reply["text"]]
        ok = not missing and not forbidden
        print(f"{'PASS' if ok else 'FAIL'}  {case['name']}")
        if not ok:
            failed += 1
            if missing:
                print(f"      missing facts: {missing}")
            if forbidden:
                print(f"      forbidden facts present: {forbidden}")
            print(f"      got: {reply['text']}")

    print(f"\n{len(cases) - failed}/{len(cases)} passed")
    sys.exit(1 if failed else 0)


if __name__ == "__main__":
    main()

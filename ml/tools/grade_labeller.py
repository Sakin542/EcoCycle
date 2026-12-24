"""Grading page for the EXPERIMENTAL plastic grader: you grade RealWaste's Plastic photos yourself.

Runs only on this computer (127.0.0.1); it is not part of the EcoCycle website.

    cd ml
    .venv/Scripts/python tools/grade_labeller.py          # then open http://127.0.0.1:8765

Keys: A, B, C = grade, X = skip, S = same item as the previous photo (then grade it), Backspace = back.
Every key is saved at once to data/grading_exp/realwaste_labels.csv (file, item_id, grade, time), so you
can stop and continue later. When all photos are graded, the page shows 50 random graded photos again
without your first answer and reports how often you gave the same grade (recheck.csv). Below 80 % it
lists the different ones so you can correct them before training.

Nothing here suggests or fills in a grade: every grade is a key you pressed.
"""

import argparse
import csv
import datetime as dt
import json
import os
import random
import re
import threading
from http import HTTPStatus
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import unquote, urlparse

ML = Path(__file__).resolve().parents[1]
PHOTOS = ML / "data" / "raw" / "realwaste" / "realwaste" / "realwaste-main" / "RealWaste" / "Plastic"
OUT = Path(os.environ.get("GRADING_EXP_DIR", ML / "data" / "grading_exp"))  # a test folder can be given
LABELS = OUT / "realwaste_labels.csv"
RECHECK = OUT / "recheck.csv"
GRADES = {"A", "B", "C", "skip"}
RECHECK_N, AGREE_MIN = 50, 0.80
RECHECK_COLS = ["file", "first", "grade", "time"]
TEST_MODE = False
LOCK = threading.Lock()


def number(name: str) -> int:
    m = re.search(r"(\d+)", name)
    return int(m.group(1)) if m else 0


FILES = sorted((p.name for p in PHOTOS.glob("*.jpg")), key=number) if PHOTOS.exists() else []
INDEX = {f: i for i, f in enumerate(FILES)}


def read_csv(path: Path) -> dict[str, dict]:
    if not path.exists():
        return {}
    with path.open(newline="", encoding="utf-8") as h:
        return {r["file"]: r for r in csv.DictReader(h)}


def write_csv(path: Path, rows: dict[str, dict], cols: list[str]) -> None:
    """Atomic: a crash never leaves half a file."""
    OUT.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    with tmp.open("w", newline="", encoding="utf-8") as h:
        w = csv.DictWriter(h, fieldnames=cols)
        w.writeheader()
        w.writerows(sorted(rows.values(), key=lambda r: INDEX.get(r["file"], 1 << 30)))
    os.replace(tmp, path)


labels = read_csv(LABELS)
recheck = read_csv(RECHECK)


def state() -> dict:
    counts = {g: sum(1 for r in labels.values() if r["grade"] == g) for g in GRADES}
    nxt = next((i for i, f in enumerate(FILES) if f not in labels), None)
    out = {"files": FILES, "labels": labels, "counts": counts, "graded": len(labels), "left": len(FILES) - len(labels), "next": nxt, "test": TEST_MODE}
    if recheck:
        # Agreement compares the answer you gave first (frozen when the recheck started) with the
        # second answer, so correcting a grade afterwards does not change the reported number.
        first = {f: r.get("first") or labels.get(f, {}).get("grade") for f, r in recheck.items()}
        pairs = [(first[f], r["grade"]) for f, r in recheck.items() if r.get("grade")]
        same = sum(a == b for a, b in pairs)
        out["recheck"] = {
            "files": list(recheck), "answered": len(pairs), "total": len(recheck),
            "next": next((k for k, f in enumerate(recheck) if not recheck[f].get("grade")), len(recheck)),
            "agreement": round(same / len(pairs), 3) if pairs else None,
            "different": [{"file": f, "first": first[f], "second": r["grade"], "final": labels.get(f, {}).get("grade")}
                          for f, r in recheck.items() if r.get("grade") and r["grade"] != first[f]],
            "min": AGREE_MIN,
        }
    return out


def save_label(file: str, grade: str, same: bool) -> None:
    i = INDEX[file]
    prev = FILES[i - 1] if i > 0 else None
    if same and TEST_MODE:
        raise ValueError("S is not used for the test photos.")
    if same and prev not in labels:
        raise ValueError("Grade the previous photo first, then press S on this one.")
    # S: this photo shows the same item as the previous one, so it shares that item id.
    # In test mode the photos are shuffled and the item ids come from the split, so S is not used.
    item = "test" if TEST_MODE else (labels[prev]["item_id"] if same else f"item-{number(file)}")
    labels[file] = {"file": file, "item_id": item, "grade": grade, "time": dt.datetime.now().isoformat(timespec="seconds")}
    write_csv(LABELS, labels, ["file", "item_id", "grade", "time"])


def start_recheck(seed: int | None = None) -> None:
    graded = [f for f, r in labels.items() if r["grade"] in {"A", "B", "C"}]
    rng = random.Random(seed)
    pick = rng.sample(graded, min(RECHECK_N, len(graded)))
    recheck.clear()
    recheck.update({f: {"file": f, "first": labels[f]["grade"], "grade": "", "time": ""} for f in pick})
    write_csv(RECHECK, recheck, RECHECK_COLS)


PAGE = Path(__file__).with_name("labeller_page.html")  # read on every load: edits show without a restart


class Handler(BaseHTTPRequestHandler):
    port = 8765

    def _send(self, code, body: bytes, ctype: str):
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Cache-Control", "no-store")
        self.send_header("X-Content-Type-Options", "nosniff")
        self.end_headers()
        self.wfile.write(body)

    def _json(self, data, code=200):
        self._send(code, json.dumps(data).encode(), "application/json")

    def _local(self) -> bool:
        """Only this computer, and only this page (blocks DNS rebinding and other sites' requests)."""
        host_ok = self.headers.get("Host", "") in {f"127.0.0.1:{self.port}", f"localhost:{self.port}"}
        origin = self.headers.get("Origin")
        origin_ok = origin is None or origin in {f"http://127.0.0.1:{self.port}", f"http://localhost:{self.port}"}
        return self.client_address[0] == "127.0.0.1" and host_ok and origin_ok

    def log_message(self, *a):
        pass

    def do_GET(self):
        if not self._local():
            return self._send(HTTPStatus.FORBIDDEN, b"local only", "text/plain")
        path = urlparse(self.path).path
        if path == "/":
            return self._send(200, PAGE.read_bytes(), "text/html; charset=utf-8")
        if path == "/api/state":
            with LOCK:
                return self._json(state())
        if path.startswith("/img/"):
            name = unquote(path[5:])
            if name not in INDEX:  # only the listed photos, never a path from the request
                return self._send(404, b"not found", "text/plain")
            return self._send(200, (PHOTOS / name).read_bytes(), "image/jpeg")
        self._send(404, b"not found", "text/plain")

    def do_POST(self):
        if not self._local():
            return self._send(HTTPStatus.FORBIDDEN, b"local only", "text/plain")
        try:
            body = json.loads(self.rfile.read(min(int(self.headers.get("Content-Length", 0)), 10_000)) or b"{}")
            path = urlparse(self.path).path
            with LOCK:
                if path == "/api/label":
                    f, g = body.get("file"), body.get("grade")
                    if f not in INDEX or g not in GRADES:
                        return self._json({"error": "unknown photo or grade"}, 400)
                    if body.get("keep_item") and f in labels:  # correcting after the recheck: keep the item id
                        labels[f].update(grade=g, time=dt.datetime.now().isoformat(timespec="seconds"))
                        write_csv(LABELS, labels, ["file", "item_id", "grade", "time"])
                    else:
                        save_label(f, g, bool(body.get("same")))
                elif path == "/api/recheck/start":
                    start_recheck()
                elif path == "/api/recheck/answer":
                    f, g = body.get("file"), body.get("grade")
                    if f not in recheck or g not in GRADES:
                        return self._json({"error": "not a recheck photo"}, 400)
                    recheck[f].update(grade=g, time=dt.datetime.now().isoformat(timespec="seconds"))
                    write_csv(RECHECK, recheck, RECHECK_COLS)
                else:
                    return self._json({"error": "unknown"}, 404)
                return self._json(state())
        except ValueError as e:
            return self._json({"error": str(e)}, 400)


def use_test_mode() -> None:
    """Only the TEST photos of the experimental grader, in a fixed random order, saved to their own file.
    The assistant's grades are never sent to the page."""
    global FILES, INDEX, LABELS, RECHECK, labels, recheck, TEST_MODE
    split = OUT / "split.csv"
    if not split.exists():
        raise SystemExit("No split yet: run .venv/Scripts/python scripts/prepare_grading_exp.py split")
    with split.open(newline="", encoding="utf-8") as h:
        test = [r["file"] for r in csv.DictReader(h) if r["split"] == "test"]
    random.Random(2026).shuffle(test)
    FILES, INDEX = test, {f: i for i, f in enumerate(test)}
    LABELS, RECHECK = OUT / "test_owner_labels.csv", OUT / "test_recheck.csv"
    labels, recheck = read_csv(LABELS), read_csv(RECHECK)
    TEST_MODE = True


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--port", type=int, default=8765)
    ap.add_argument("--test", action="store_true", help="grade only the test photos of the experimental grader (random order)")
    a = ap.parse_args()
    if a.test:
        use_test_mode()
    if not FILES:
        raise SystemExit(f"No photos in {PHOTOS}. Run: .venv/Scripts/python scripts/download_datasets.py realwaste")
    Handler.port = a.port
    server = ThreadingHTTPServer(("127.0.0.1", a.port), Handler)
    what = "TEST photos (random order, your grades are the correct answers)" if TEST_MODE else "photos"
    print(f"{len(FILES)} {what}, {len(labels)} already graded. Open http://127.0.0.1:{a.port}  (Ctrl+C to stop; every key is saved)")
    server.serve_forever()


if __name__ == "__main__":
    main()

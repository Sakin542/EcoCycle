"""Removes photos that would make an old-vs-new comparison unfair (Step 18 follow-up).

The classifier data built today splits CODD differently from the run that trained the live model, so
652 photos of the OLD test set landed in the NEW training set. This script deletes, by exact file hash
or near-identical picture (dHash, <= 6 of 256 bits):
  * from <new>/train and <new>/val: anything that is in <old>/test  (the candidate must not see it);
  * from <new>/test: anything in <old>/train or <old>/val             (the live model saw it).

    python scripts/clean_overlap.py cls cls_v2          # classifier folders under data/
    python scripts/clean_overlap.py cls cls_v2 --dry-run

Writes <new>/overlap_removed.json with every removed file.
"""

import argparse
import hashlib
import json
from collections import Counter
from pathlib import Path

from PIL import Image

DATA = Path(__file__).resolve().parents[1] / "data"
NEAR = 6


def dhash(p: Path, n: int = 16) -> int:
    g = Image.open(p).convert("L").resize((n + 1, n))
    px = g.load()
    return int("".join("1" if px[x, y] > px[x + 1, y] else "0" for y in range(n) for x in range(n)), 2)


class Index:
    def __init__(self, folders):
        self.md5, self.buckets = set(), {}
        for f in folders:
            for p in f.rglob("*.jpg"):
                self.md5.add(hashlib.md5(p.read_bytes()).hexdigest())
                h = dhash(p)
                self.buckets.setdefault(h >> 240, []).append(h)

    def match(self, p: Path) -> str | None:
        if hashlib.md5(p.read_bytes()).hexdigest() in self.md5:
            return "exact"
        h = dhash(p)
        return "near" if any(bin(h ^ x).count("1") <= NEAR for x in self.buckets.get(h >> 240, [])) else None


def clean(targets, index: Index, dry: bool, removed: list) -> Counter:
    c = Counter()
    for t in targets:
        for p in sorted(t.rglob("*.jpg")):
            kind = index.match(p)
            if kind:
                c[(t.name, p.parent.name, kind)] += 1
                removed.append({"file": str(p.relative_to(DATA)), "match": kind})
                if not dry:
                    p.unlink()
    return c


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("old")
    ap.add_argument("new")
    ap.add_argument("--dry-run", action="store_true")
    a = ap.parse_args()
    old, new = DATA / a.old, DATA / a.new
    removed = []
    c = clean([new / "train", new / "val"], Index([old / "test"]), a.dry_run, removed)
    c += clean([new / "test"], Index([old / "train", old / "val"]), a.dry_run, removed)
    for (split, cat, kind), n in sorted(c.items()):
        print(f"  {split:5s} {cat:14s} {kind:5s} {n}")
    print(f"{'would remove' if a.dry_run else 'removed'} {len(removed)} file(s)")
    if not a.dry_run:
        (new / "overlap_removed.json").write_text(json.dumps({"old": a.old, "removed": removed}, indent=1))
        counts = {s: {d.name: sum(1 for _ in d.glob("*.jpg")) for d in (new / s).iterdir() if d.is_dir()} for s in ("train", "val", "test")}
        print(json.dumps({s: sum(v.values()) for s, v in counts.items()}), "\ntest:", counts["test"])


if __name__ == "__main__":
    main()

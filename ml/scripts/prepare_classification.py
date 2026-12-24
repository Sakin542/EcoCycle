"""Builds the classifier dataset: data/cls/{train,val,test}/<category>/*.jpg

- Whole-image sources (TrashNet, Dhaka, BDWaste, food waste) give one category per photo.
- Boxed sources (e-waste, BWISD, TACO, CODD) give crops around each labelled item;
  CODD photos are also used whole, since every one shows construction waste.
- Images are resized (longest side 320 px) and exact duplicates are dropped.
- Sources that define train/val/test keep their split; others are split 70/15/15
  by a hash of the file path, so re-running gives the same split.
- Each (source, category, split) is capped so one big dataset can't drown the rest.

    python scripts/prepare_classification.py
"""

import argparse
import hashlib
import json
import random
import shutil
from collections import Counter, defaultdict
from pathlib import Path

from PIL import Image, ImageOps

try:
    import pillow_heif

    pillow_heif.register_heif_opener()
except ImportError:
    pass

import sources as S
import taxonomy as T

OUT = Path(__file__).resolve().parents[1] / "data" / "cls"
MAX_SIDE = 320
CAPS = {"train": 1500, "val": 300, "test": 300}  # per (source, category, split)
MAX_CROPS_PER_IMAGE = 4
MIN_CROP = 48  # px, in the source image


def split_for(path: Path, hint: str | None) -> str:
    if hint:
        return hint
    h = int(hashlib.md5(str(path).encode()).hexdigest(), 16) % 100
    return "train" if h < 70 else "val" if h < 85 else "test"


def save(im: Image.Image, dest: Path, seen: set) -> bool:
    im = im.convert("RGB")
    im.thumbnail((MAX_SIDE, MAX_SIDE))
    dest.parent.mkdir(parents=True, exist_ok=True)
    im.save(dest, "JPEG", quality=90)
    digest = hashlib.md5(dest.read_bytes()).hexdigest()
    if digest in seen:
        dest.unlink()
        return False
    seen.add(digest)
    return True


def main():
    global OUT
    ap = argparse.ArgumentParser()
    ap.add_argument("--out", default="cls", help="folder under data/ (Step 18 follow-up candidates use cls_v2; the old test set stays in data/cls)")
    OUT = OUT.parent / ap.parse_args().out
    if OUT.exists():
        shutil.rmtree(OUT)
    rng = random.Random(42)
    seen: set = set()
    stats = defaultdict(Counter)  # source -> category counts
    planned = defaultdict(list)  # (source, category) -> [(path, split, crop box or None)]

    for name, reader in S.WHOLE_IMAGE_SOURCES.items():
        for path, hint, cat in reader():
            planned[(name, cat)].append((path, split_for(path, hint), None))

    for name, reader in S.BOXED_SOURCES.items():
        for path, hint, boxes in reader():
            split = split_for(path, hint)
            if name == "codd":
                planned[(name, "construction")].append((path, split, None))
            big = [b for b in boxes if b[3] - b[1] >= MIN_CROP and b[4] - b[2] >= MIN_CROP]
            big.sort(key=lambda b: (b[3] - b[1]) * (b[4] - b[2]), reverse=True)
            for b in big[:MAX_CROPS_PER_IMAGE]:
                planned[(name + "_crops", T.ITEMS[b[0]])].append((path, split, b))

    for (name, cat), items in sorted(planned.items()):
        rng.shuffle(items)
        taken = {"train": 0, "val": 0, "test": 0}
        kept = []
        for item in items:
            if taken[item[1]] < CAPS[item[1]]:
                taken[item[1]] += 1
                kept.append(item)
        for i, (path, split, box) in enumerate(kept):
            try:
                with Image.open(path) as im:
                    im = ImageOps.exif_transpose(im)
                    if box:
                        _, x1, y1, x2, y2 = box
                        pw, ph = (x2 - x1) * 0.15, (y2 - y1) * 0.15
                        im = im.crop((max(0, x1 - pw), max(0, y1 - ph), min(im.width, x2 + pw), min(im.height, y2 + ph)))
                    if save(im, OUT / split / cat / f"{name}_{i:05d}.jpg", seen):
                        stats[name][cat] += 1
            except Exception as e:
                print(f"skip {path.name}: {e}")
        print(f"{name:16s} {cat:14s} {stats[name][cat]}")

    totals = Counter()
    for split_dir in OUT.iterdir():
        for cat_dir in split_dir.iterdir():
            totals[(split_dir.name, cat_dir.name)] = sum(1 for _ in cat_dir.iterdir())
    summary = {
        "per_source": {k: dict(v) for k, v in stats.items()},
        "per_split": {s: {c: totals[(s, c)] for c in T.CATEGORIES} for s in ("train", "val", "test")},
    }
    (OUT / "summary.json").write_text(json.dumps(summary, indent=2))
    print(json.dumps(summary["per_split"], indent=2))
    missing = [c for c in T.CATEGORIES if summary["per_split"]["train"][c] == 0]
    if missing:
        print("WARNING: no training images for", missing)


if __name__ == "__main__":
    main()

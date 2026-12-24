"""Builds the YOLO detection dataset: data/det/{images,labels}/{train,val,test}/ + data.yaml

Sources with boxes (TACO, BWISD, Bangladeshi e-waste, CODD) are merged into
EcoCycle's 16 item classes (taxonomy.ITEMS). Images are resized to at most
1024 px and labels written in YOLO format (class cx cy w h, normalised).
Source splits are kept where they exist; others are split 70/15/15 by path hash.
BWISD's training split (already augmented 3x by its authors) is capped so it
doesn't swamp the other sources.

    python scripts/prepare_detection.py
"""

import argparse
import hashlib
import json
import random
import shutil
from collections import Counter
from pathlib import Path

import yaml
from PIL import Image, ImageOps

import sources as S
import taxonomy as T

OUT = Path(__file__).resolve().parents[1] / "data" / "det"
MAX_SIDE = 1024
CAPS = {("bwisd", "train"): 3500}
MIN_BOX = 6  # px after resizing


def split_for(path: Path, hint: str | None) -> str:
    if hint:
        return hint
    h = int(hashlib.md5(str(path).encode()).hexdigest(), 16) % 100
    return "train" if h < 70 else "val" if h < 85 else "test"


def main():
    global OUT
    ap = argparse.ArgumentParser()
    ap.add_argument("--out", default="det", help="folder under data/ (Step 18 follow-up candidates use det_v2; the old test set stays in data/det)")
    OUT = OUT.parent / ap.parse_args().out
    if OUT.exists():
        shutil.rmtree(OUT)
    rng = random.Random(42)
    item_ids = {name: i for i, name in enumerate(T.ITEM_NAMES)}
    counts, boxes_per_item, images_per_source = Counter(), Counter(), Counter()

    for name, reader in S.BOXED_SOURCES.items():
        samples = [(p, split_for(p, hint), b) for p, hint, b in reader() if b]
        rng.shuffle(samples)
        taken = Counter()
        for i, (path, split, boxes) in enumerate(samples):
            cap = CAPS.get((name, split))
            if cap and taken[split] >= cap:
                continue
            try:
                with Image.open(path) as im:
                    im = ImageOps.exif_transpose(im).convert("RGB")
                    scale = min(1.0, MAX_SIDE / max(im.size))
                    if scale < 1:
                        im = im.resize((round(im.width * scale), round(im.height * scale)))
                    w, h = im.size
                    lines = []
                    for item, x1, y1, x2, y2 in boxes:
                        x1, y1, x2, y2 = (max(0, x1 * scale), max(0, y1 * scale), min(w, x2 * scale), min(h, y2 * scale))
                        if x2 - x1 < MIN_BOX or y2 - y1 < MIN_BOX:
                            continue
                        lines.append(f"{item_ids[item]} {(x1 + x2) / 2 / w:.6f} {(y1 + y2) / 2 / h:.6f} {(x2 - x1) / w:.6f} {(y2 - y1) / h:.6f}")
                        boxes_per_item[item] += 1
                    if not lines:
                        continue
                    stem = f"{name}_{i:05d}"
                    (OUT / "images" / split).mkdir(parents=True, exist_ok=True)
                    (OUT / "labels" / split).mkdir(parents=True, exist_ok=True)
                    im.save(OUT / "images" / split / f"{stem}.jpg", "JPEG", quality=90)
                    (OUT / "labels" / split / f"{stem}.txt").write_text("\n".join(lines))
                    taken[split] += 1
                    counts[split] += 1
                    images_per_source[name] += 1
            except Exception as e:
                print(f"skip {path.name}: {e}")
        print(f"{name:10s} images: {dict(taken)}")

    (OUT / "data.yaml").write_text(yaml.safe_dump({
        "path": str(OUT), "train": "images/train", "val": "images/val", "test": "images/test",
        "names": {i: n for i, n in enumerate(T.ITEM_NAMES)},
    }, sort_keys=False))
    summary = {"images": dict(counts), "images_per_source": dict(images_per_source), "boxes_per_item": dict(boxes_per_item)}
    (OUT / "summary.json").write_text(json.dumps(summary, indent=2))
    print(json.dumps(summary, indent=2))


if __name__ == "__main__":
    main()

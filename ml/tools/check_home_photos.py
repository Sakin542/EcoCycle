"""Checks your home photos for the EXPERIMENTAL plastic grader and removes location data.

Put the photos in ml/data/raw/grading_home/, named item01_A_1.jpg:
    item01 = item number (two digits), A/B/C = YOUR grade of that photo, 1 = photo number.
Best: each item photographed clean (A), a little dirty (B) and clearly dirty (C), so the test can show
whether the model sees dirt or only the shape. 20 items: 10 go to training, 10 only to the final test.

    cd ml
    .venv/Scripts/python tools/check_home_photos.py            # check names, report what is missing
    .venv/Scripts/python tools/check_home_photos.py --clean    # also write copies without location data

--clean writes data/grading_exp/home/<same name>.jpg: rotation applied, all EXIF (GPS, time, phone)
removed, colour profile kept. Your originals are not changed. Training uses only the cleaned copies.
"""

import argparse
import os
import re
import sys
from collections import defaultdict
from pathlib import Path

from PIL import Image, ImageOps

try:
    import pillow_heif

    pillow_heif.register_heif_opener()
except ImportError:
    pass

ML = Path(__file__).resolve().parents[1]
HOME = Path(os.environ.get("GRADING_HOME_DIR", ML / "data" / "raw" / "grading_home"))  # overridable for tests
CLEAN = Path(os.environ.get("GRADING_HOME_CLEAN", ML / "data" / "grading_exp" / "home"))
NAME = re.compile(r"^item(\d{2})_([ABC])_(\d+)\.(jpe?g|png|heic|webp)$", re.IGNORECASE)
TARGET_ITEMS = 20


def has_gps(path: Path) -> bool:
    try:
        with Image.open(path) as im:
            return bool(im.getexif().get_ifd(0x8825))
    except Exception:
        return False


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--clean", action="store_true", help="write copies without EXIF/location to data/grading_exp/home")
    a = ap.parse_args()
    HOME.mkdir(parents=True, exist_ok=True)
    files = sorted(p for p in HOME.iterdir() if p.is_file() and not p.name.startswith("."))
    if not files:
        print(f"No photos yet in {HOME}.\nName them item01_A_1.jpg (item number, grade A/B/C, photo number). Target: {TARGET_ITEMS} items, each clean, a little dirty and clearly dirty.")
        return
    items, bad, gps = defaultdict(lambda: defaultdict(list)), [], []
    for p in files:
        m = NAME.match(p.name)
        if not m:
            bad.append(p.name)
            continue
        item, grade = f"item{m.group(1)}", m.group(2).upper()
        items[item][grade].append(p)
        if has_gps(p):
            gps.append(p.name)

    print(f"{len(files)} file(s), {len(items)} item(s) in {HOME}\n")
    print(f"  {'item':8s} {'A':>3s} {'B':>3s} {'C':>3s}  missing")
    for item in sorted(items):
        g = items[item]
        miss = [x for x in "ABC" if not g.get(x)]
        print(f"  {item:8s} {len(g.get('A', [])):3d} {len(g.get('B', [])):3d} {len(g.get('C', [])):3d}  {', '.join(miss) if miss else '-'}")
    total = {x: sum(len(g.get(x, [])) for g in items.values()) for x in "ABC"}
    print(f"\n  photos per grade: A {total['A']}, B {total['B']}, C {total['C']}")
    numbers = sorted(int(i[4:]) for i in items)
    gaps = [n for n in range(1, max(numbers) + 1) if n not in numbers] if numbers else []
    if gaps:
        print(f"  item numbers not used: {', '.join(f'item{n:02d}' for n in gaps)}")
    if len(items) < TARGET_ITEMS:
        print(f"  {TARGET_ITEMS - len(items)} more item(s) needed for {TARGET_ITEMS} (10 for training, 10 only for the final test)")
    full = [i for i, g in items.items() if all(g.get(x) for x in "ABC")]
    print(f"  items with all three grades (needed for the same-item test): {len(full)}")
    if bad:
        print("\n  Names that do not match item01_A_1.jpg (not used):")
        for n in bad:
            print(f"    {n}")
    if gps:
        print(f"\n  {len(gps)} photo(s) contain GPS location: run with --clean (training uses only the cleaned copies).")

    if a.clean:
        CLEAN.mkdir(parents=True, exist_ok=True)
        n = 0
        for g in items.values():
            for photos in g.values():
                for p in photos:
                    with Image.open(p) as im:
                        icc = im.info.get("icc_profile")
                        im = ImageOps.exif_transpose(im).convert("RGB")
                        im.save(CLEAN / (p.stem + ".jpg"), "JPEG", quality=95, icc_profile=icc)  # no exif= : nothing else is copied
                    n += 1
        left = [x.name for x in CLEAN.glob("*.jpg") if has_gps(x)]
        print(f"\nWrote {n} cleaned photo(s) to {CLEAN}. Photos still with GPS: {len(left)}")
        if left:
            sys.exit(1)


if __name__ == "__main__":
    main()

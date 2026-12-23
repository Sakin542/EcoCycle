"""Readers for the raw datasets. Each yields (image_path, split_hint, boxes) where
boxes are (item, x1, y1, x2, y2) in the image's pixel coordinates, or whole-image
samples as (image_path, split_hint, category). split_hint is "train"/"val"/"test"
when the source defines its own split (kept, to avoid leaking near-duplicates), else None.
"""

import json
import defusedxml.ElementTree as ET  # downloaded XML: no external entities or entity bombs
from pathlib import Path

from PIL import Image

import taxonomy as T

RAW = Path(__file__).resolve().parents[1] / "data" / "raw"
IMAGE_EXT = {".jpg", ".jpeg", ".png", ".webp", ".heic", ".bmp"}
SPLIT_NAMES = {"train": "train", "training": "train", "valid": "val", "validation": "val", "val": "val", "test": "test", "testing": "test"}


def _images(folder: Path):
    return sorted(p for p in folder.rglob("*") if p.suffix.lower() in IMAGE_EXT and "__MACOSX" not in p.parts)


# ----------------------------------------------------------- whole-image sources

def trashnet():
    for p in _images(RAW / "trashnet"):
        cat = T.TRASHNET.get(p.parent.name.lower())
        if cat:
            yield p, None, cat


def bd_food():
    for p in _images(RAW / "bd_food"):
        yield p, None, "organic"


def dhaka():
    for p in _images(RAW / "dhaka"):
        cat = next((T.DHAKA[part.lower()] for part in p.parts if part.lower() in T.DHAKA), None)
        if cat:
            yield p, None, cat


def bdwaste():
    keys = sorted(T.BDWASTE, key=len, reverse=True)
    for p in _images(RAW / "bdwaste"):
        parts = [" ".join(part.lower().replace(".zip", "").split()) for part in p.relative_to(RAW / "bdwaste").parts[:-1]]
        cat = next((T.BDWASTE[k] for part in reversed(parts) for k in keys if part == k), None)
        if cat:
            yield p, None, cat


WHOLE_IMAGE_SOURCES = {"trashnet": trashnet, "bd_food": bd_food, "dhaka": dhaka, "bdwaste": bdwaste}


# --------------------------------------------------------------- boxed sources

def bd_ewaste():
    base = next((RAW / "bd_ewaste").glob("*/data.yaml"), None)
    if not base:
        return
    import yaml

    names = yaml.safe_load(base.read_text())["names"]
    for split_dir in base.parent.iterdir():
        split = SPLIT_NAMES.get(split_dir.name.lower())
        if not split:
            continue
        for img in _images(split_dir / "images"):
            label = split_dir / "labels" / (img.stem + ".txt")
            if not label.exists():
                continue
            with Image.open(img) as im:
                w, h = im.size
            boxes = []
            for line in label.read_text().split("\n"):
                parts = line.split()
                if len(parts) < 5:
                    continue
                item = T.BD_EWASTE.get(names[int(parts[0])])
                vals = list(map(float, parts[1:]))
                if len(vals) > 4:  # polygon: take its bounding box
                    xs, ys = vals[0::2], vals[1::2]
                    cx, cy, bw, bh = (min(xs) + max(xs)) / 2, (min(ys) + max(ys)) / 2, max(xs) - min(xs), max(ys) - min(ys)
                else:
                    cx, cy, bw, bh = vals
                if item:
                    boxes.append((item, (cx - bw / 2) * w, (cy - bh / 2) * h, (cx + bw / 2) * w, (cy + bh / 2) * h))
            yield img, split, boxes


def _coco(path: Path, item_for, split):
    data = json.loads(path.read_text(encoding="utf-8"))
    cats = {c["id"]: c for c in data["categories"]}
    by_image = {}
    for a in data["annotations"]:
        by_image.setdefault(a["image_id"], []).append(a)
    for img in data["images"]:
        file = path.parent / img["file_name"]
        if not file.exists():
            file = path.parent / "images" / img["file_name"]
        if not file.exists():
            continue
        # Annotations refer to the original size; the file on disk may be a smaller copy.
        with Image.open(file) as im:
            w, h = im.size
        sx, sy = w / img["width"], h / img["height"]
        boxes = []
        for a in by_image.get(img["id"], []):
            item = item_for(cats[a["category_id"]])
            if item:
                x, y, bw, bh = a["bbox"]
                boxes.append((item, x * sx, y * sy, (x + bw) * sx, (y + bh) * sy))
        yield file, split, boxes


def bwisd():
    for ann in sorted((RAW / "bwisd").rglob("_annotations.coco.json")):
        yield from _coco(ann, lambda c: T.BWISD.get(c["name"]), SPLIT_NAMES.get(ann.parent.name.lower()))


def taco():
    ann = RAW / "taco" / "annotations.json"
    if not ann.exists():
        return
    data = json.loads(ann.read_text(encoding="utf-8"))
    cats = {c["id"]: c for c in data["categories"]}
    by_image = {}
    for a in data["annotations"]:
        by_image.setdefault(a["image_id"], []).append(a)
    for img in data["images"]:
        file = RAW / "taco" / "images" / img["file_name"]
        if not file.exists():
            continue
        try:
            with Image.open(file) as im:
                w, h = im.size
        except Exception:
            continue
        sx, sy = w / img["width"], h / img["height"]
        boxes = []
        for a in by_image.get(img["id"], []):
            c = cats[a["category_id"]]
            item = T.taco_item(c["name"], c["supercategory"])
            if item:
                x, y, bw, bh = a["bbox"]
                boxes.append((item, x * sx, y * sy, (x + bw) * sx, (y + bh) * sy))
        yield file, None, boxes


def codd():
    for xml in sorted((RAW / "codd").rglob("*.xml")):
        img = xml.with_suffix(".jpg")
        if not img.exists():
            continue
        root = ET.parse(xml).getroot()
        boxes = []
        for o in root.iter("object"):
            item = T.CODD.get(o.find("name").text.strip())
            b = o.find("bndbox")
            if item and b is not None:
                boxes.append((item, *(float(b.find(k).text) for k in ("xmin", "ymin", "xmax", "ymax"))))
        # CODD's own split puts every wood box in validation/test and none in training,
        # so it is re-split by hash like the sources without a split (no augmented copies to leak).
        yield img, None, boxes


BOXED_SOURCES = {"bd_ewaste": bd_ewaste, "bwisd": bwisd, "taco": taco, "codd": codd}

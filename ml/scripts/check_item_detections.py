"""Compares two detectors on ONE item type, the way EcoCycle really uses them (Step 18 follow-up).

Uses the vision service's own detection steps (ml/service/app.py: letterbox, DETECTOR_CONFIDENCE 0.30,
per-item NMS at IoU 0.5, at most 50 detections). Nothing is trained and no setting is changed: the test
photos are only measured. Runs on the CPU with few threads so a GPU training run is not slowed down.

    python scripts/check_item_detections.py --item plastic_bottle \
        --live models/waste_detector.onnx --new candidates/step19/waste_detector.onnx --data det

A ground-truth box is FOUND when a detection of the same item overlaps it (IoU >= 0.5, each detection used
once, highest confidence first); otherwise MISSED. A detection of the item that matches no ground-truth box
of that item is WRONG. For missed boxes it also reports which other item overlaps them.
Writes <out>/item_check_<item>.json and <out>/<item>_live_found_new_missed.jpg (up to 10 examples).
"""

import argparse
import json
from collections import Counter
from pathlib import Path

import numpy as np
import onnxruntime as ort
from PIL import Image, ImageDraw

ML = Path(__file__).resolve().parents[1]
CONF, IOU_NMS, MAX_DET, MATCH = 0.30, 0.5, 50, 0.5


def nms(boxes, scores, iou):
    keep, order = [], scores.argsort()[::-1]
    while order.size:
        i = order[0]
        keep.append(int(i))
        xx1 = np.maximum(boxes[i, 0], boxes[order[1:], 0])
        yy1 = np.maximum(boxes[i, 1], boxes[order[1:], 1])
        xx2 = np.minimum(boxes[i, 2], boxes[order[1:], 2])
        yy2 = np.minimum(boxes[i, 3], boxes[order[1:], 3])
        inter = np.clip(xx2 - xx1, 0, None) * np.clip(yy2 - yy1, 0, None)
        area = lambda b: (b[..., 2] - b[..., 0]) * (b[..., 3] - b[..., 1])
        order = order[1:][inter / (area(boxes[i]) + area(boxes[order[1:]]) - inter + 1e-9) < iou]
    return keep


class Detector:
    def __init__(self, onnx: Path):
        opts = ort.SessionOptions()
        opts.intra_op_num_threads, opts.inter_op_num_threads = 2, 1
        self.s = ort.InferenceSession(str(onnx), opts, providers=["CPUExecutionProvider"])
        self.meta = json.loads(onnx.with_suffix(".json").read_text())

    def __call__(self, img: Image.Image) -> list[dict]:
        """Same steps as detect() in ml/service/app.py; boxes normalised xyxy."""
        size, (w, h) = self.meta["imgsz"], img.size
        r = size / max(w, h)
        nw, nh = round(w * r), round(h * r)
        canvas = Image.new("RGB", (size, size), (114, 114, 114))
        px, py = (size - nw) // 2, (size - nh) // 2
        canvas.paste(img.resize((nw, nh), Image.BILINEAR), (px, py))
        x = (np.asarray(canvas, dtype=np.float32) / 255.0).transpose(2, 0, 1)[None]
        out = self.s.run(None, {self.s.get_inputs()[0].name: x})[0][0].T
        sc = out[:, 4:]
        cls = sc.argmax(1)
        scores = sc[np.arange(len(cls)), cls]
        m = scores >= CONF
        if not m.any():
            return []
        b, scores, cls = out[m, :4], scores[m], cls[m]
        xyxy = np.stack([b[:, 0] - b[:, 2] / 2, b[:, 1] - b[:, 3] / 2, b[:, 0] + b[:, 2] / 2, b[:, 1] + b[:, 3] / 2], 1)
        res = []
        for c in np.unique(cls):
            idx = np.where(cls == c)[0]
            for k in nms(xyxy[idx], scores[idx], IOU_NMS):
                i = idx[k]
                x1, y1, x2, y2 = (xyxy[i] - [px, py, px, py]) / r
                res.append({"item": self.meta["items"][int(c)], "confidence": float(scores[i]),
                            "box": [float(np.clip(v, 0, lim)) / lim for v, lim in ((x1, w), (y1, h), (x2, w), (y2, h))]})
        res.sort(key=lambda d: -d["confidence"])
        return res[:MAX_DET]


def iou(a, b):
    ix = max(0.0, min(a[2], b[2]) - max(a[0], b[0]))
    iy = max(0.0, min(a[3], b[3]) - max(a[1], b[1]))
    inter = ix * iy
    return inter / ((a[2] - a[0]) * (a[3] - a[1]) + (b[2] - b[0]) * (b[3] - b[1]) - inter + 1e-9)


def match(gts, dets, item):
    """gts: list of boxes of the item. Returns (found gt indices, wrong detections, other-item overlap per missed gt)."""
    mine = [d for d in dets if d["item"] == item]
    used, found = set(), {}
    for d in mine:  # highest confidence first
        best, bi = MATCH, None
        for gi, g in enumerate(gts):
            if gi not in found and iou(d["box"], g) >= best:
                best, bi = iou(d["box"], g), gi
        if bi is not None:
            found[bi] = d
            used.add(id(d))
    wrong = [d for d in mine if id(d) not in used]
    other = {}
    for gi, g in enumerate(gts):
        if gi not in found:
            hits = [d for d in dets if d["item"] != item and iou(d["box"], g) >= MATCH]
            other[gi] = max(hits, key=lambda d: d["confidence"]) if hits else None
    return found, wrong, other


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--item", default="plastic_bottle")
    ap.add_argument("--live", default="models/waste_detector.onnx")
    ap.add_argument("--new", default="candidates/step19/waste_detector.onnx")
    ap.add_argument("--data", default="det", help="dataset folder under data/ (its test split is measured)")
    ap.add_argument("--out", default="candidates/step19")
    a = ap.parse_args()
    live, new = Detector(ML / a.live), Detector(ML / a.new)
    items = live.meta["items"]
    assert items == new.meta["items"], "the two detectors have different item lists"
    cid = items.index(a.item)
    img_dir, lbl_dir = ML / "data" / a.data / "images" / "test", ML / "data" / a.data / "labels" / "test"

    tot = {"photos": 0, "photos_with_item": 0, "boxes": 0}
    stats = {k: Counter() for k in ("live", "new")}
    missed_as = {k: Counter() for k in ("live", "new")}
    examples = []
    files = sorted(img_dir.glob("*.jpg"))
    for n, f in enumerate(files, 1):
        lines = [l.split() for l in (lbl_dir / (f.stem + ".txt")).read_text().splitlines() if l.strip()] if (lbl_dir / (f.stem + ".txt")).exists() else []
        gts = [[float(c) - float(w) / 2, float(cy) - float(h) / 2, float(c) + float(w) / 2, float(cy) + float(h) / 2]
               for k, c, cy, w, h in ((int(p[0]), *p[1:5]) for p in lines) if k == cid]
        tot["photos"] += 1
        img = Image.open(f).convert("RGB")
        res = {}
        for name, det in (("live", live), ("new", new)):
            dets = det(img)
            found, wrong, other = match(gts, dets, a.item)
            stats[name]["found"] += len(found)
            stats[name]["missed"] += len(gts) - len(found)
            stats[name]["wrong"] += len(wrong)
            for d in other.values():
                missed_as[name][d["item"] if d else "nothing"] += 1
            res[name] = (found, dets, other)
        if gts:
            tot["photos_with_item"] += 1
            tot["boxes"] += len(gts)
            for gi in range(len(gts)):
                if gi in res["live"][0] and gi not in res["new"][0] and len(examples) < 10:
                    examples.append((f, gts[gi], res["live"][0][gi], res["new"][1], res["new"][2].get(gi)))
        if n % 200 == 0:
            print(f"  {n}/{len(files)} photos")

    report = {"item": a.item, "confidence_limit": CONF, "match_iou": MATCH, "test_set": f"data/{a.data}/images/test", **tot,
              "live": dict(stats["live"]), "new": dict(stats["new"]),
              "missed_detected_as": {k: dict(v) for k, v in missed_as.items()}, "examples_live_found_new_missed": len(examples)}
    out = ML / a.out
    (out / f"item_check_{a.item}.json").write_text(json.dumps(report, indent=2))
    print(json.dumps(report, indent=2))

    tiles = []
    for f, g, dl, dets_new, other in examples:
        im = Image.open(f).convert("RGB")
        W, H = im.size
        d = ImageDraw.Draw(im)
        sc = lambda b: [b[0] * W, b[1] * H, b[2] * W, b[3] * H]
        d.rectangle(sc(g), outline=(0, 200, 0), width=4)  # ground truth: green
        d.rectangle(sc(dl["box"]), outline=(30, 90, 255), width=3)  # live found it: blue
        if other:
            d.rectangle(sc(other["box"]), outline=(255, 140, 0), width=3)  # new model: other item, orange
        cap = f"{f.name}  live {dl['confidence']:.2f}  new: " + (f"{other['item']} {other['confidence']:.2f}" if other else "nothing")
        tiles.append((im, cap))
    if tiles:
        T, cols = 300, 5
        sheet = Image.new("RGB", (cols * T, ((len(tiles) + cols - 1) // cols) * (T + 34) + 26), "white")
        dd = ImageDraw.Draw(sheet)
        dd.text((6, 6), f"{a.item}: live finds (blue), new misses. Green = correct box, orange = what the new model says instead", fill="black")
        for k, (im, cap) in enumerate(tiles):
            im.thumbnail((T - 6, T - 6))
            x, y = (k % cols) * T, 26 + (k // cols) * (T + 34)
            sheet.paste(im, (x + 3, y + 3))
            dd.text((x + 4, y + T), cap[:52], fill="black")
            dd.text((x + 4, y + T + 14), cap[52:], fill="black")
        sheet.save(out / f"{a.item}_live_found_new_missed.jpg", quality=90)


if __name__ == "__main__":
    main()

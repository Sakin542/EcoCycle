"""Compares the live models with Step 18 follow-up candidates on the SAME photos, and prints the table the owner
decides on. Nothing is replaced here.

    python scripts/compare_models.py classifier --candidate candidates/step18-followup
    python scripts/compare_models.py detector   --candidate candidates/step18-followup

Classifier: the exported ONNX models, on data/cls/test (the old test set) and data/<new>/test (old + new
sources), plus the new sources alone. Detector: ONNX models via Ultralytics, on data/det and data/<new>.
Replace rule (Step 18 follow-up): old-test result drops by at most 0.01 AND the new-test result improves.
Writes <candidate>/comparison_<kind>.json.
"""

import argparse
import json
from pathlib import Path

import numpy as np

ML = Path(__file__).resolve().parents[1]
WATCH_CLS = ["general-waste", "plastic", "metal"]
WATCH_DET = ["plastic_bottle", "plastic_bag", "plastic_other", "metal", "general_trash"]
NEW_SOURCES = ("realwaste", "etid", "coxs_bazar", "plitter")


def classifier_scores(onnx_path: Path, folder: Path, only_new: bool = False) -> dict:
    import onnxruntime as ort
    from PIL import Image
    from sklearn.metrics import f1_score

    meta = json.loads(onnx_path.with_suffix(".json").read_text())
    classes, size, resize = meta["classes"], meta["image_size"], meta["resize"]
    mean, std = np.array(meta["mean"], np.float32), np.array(meta["std"], np.float32)
    sess = ort.InferenceSession(str(onnx_path), providers=["CUDAExecutionProvider", "CPUExecutionProvider"])
    files = [(p, classes.index(p.parent.name)) for p in sorted(folder.glob("*/*.jpg")) if p.parent.name in classes]
    if only_new:
        files = [f for f in files if f[0].name.startswith(NEW_SOURCES)]
    preds, labels = [], []
    for i in range(0, len(files), 64):
        batch = []
        for p, y in files[i:i + 64]:
            im = Image.open(p).convert("RGB")
            s = resize / min(im.size)
            im = im.resize((max(size, round(im.width * s)), max(size, round(im.height * s))), Image.BILINEAR)
            l, t = (im.width - size) // 2, (im.height - size) // 2
            a = (np.asarray(im.crop((l, t, l + size, t + size)), np.float32) / 255 - mean) / std
            batch.append(a.transpose(2, 0, 1))
            labels.append(y)
        preds += sess.run(None, {"image": np.stack(batch)})[0].argmax(1).tolist()
    per = f1_score(labels, preds, labels=list(range(len(classes))), average=None, zero_division=0)
    present = sorted(set(labels))
    return {
        "images": len(files), "accuracy": round(float(np.mean(np.array(preds) == np.array(labels))), 4),
        "macro_f1": round(float(f1_score(labels, preds, labels=present, average="macro", zero_division=0)), 4),
        "f1": {classes[c]: round(float(per[c]), 4) for c in present},
    }


def detector_scores(onnx_path: Path, data_yaml: Path) -> dict:
    from ultralytics import YOLO

    meta = json.loads(onnx_path.with_suffix(".json").read_text())
    r = YOLO(str(onnx_path), task="detect").val(data=str(data_yaml), split="test", imgsz=meta["imgsz"], batch=1, device="cpu",  # onnxruntime here is CPU-only
                                                plots=False, verbose=False, project=str(ML / "runs" / "compare"), name="val", exist_ok=True)
    names = meta["items"]
    ap50 = {names[int(c)]: round(float(r.box.ap50[i]), 4) for i, c in enumerate(r.box.ap_class_index)}
    return {"map50": round(float(r.box.map50), 4), "map50_95": round(float(r.box.map), 4), "ap50": ap50}


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("kind", choices=["classifier", "detector"])
    ap.add_argument("--candidate", required=True)
    ap.add_argument("--old-data", default=None)
    ap.add_argument("--new-data", default=None)
    a = ap.parse_args()
    cand = (ML / a.candidate).resolve()
    name = "waste_classifier.onnx" if a.kind == "classifier" else "waste_detector.onnx"
    models = {"live": ML / "models" / name, "candidate": cand / name}
    out = {}
    if a.kind == "classifier":
        old, new = ML / "data" / (a.old_data or "cls") / "test", ML / "data" / (a.new_data or "cls_v2") / "test"
        for m, path in models.items():
            out[m] = {"old_test": classifier_scores(path, old), "new_test": classifier_scores(path, new), "new_sources_only": classifier_scores(path, new, True)}
        key, watch, fmt = "macro_f1", WATCH_CLS, "f1"
    else:
        old, new = ML / "data" / (a.old_data or "det") / "data.yaml", ML / "data" / (a.new_data or "det_v2") / "data.yaml"
        for m, path in models.items():
            out[m] = {"old_test": detector_scores(path, old), "new_test": detector_scores(path, new)}
        key, watch, fmt = "map50", WATCH_DET, "ap50"

    drop = out["live"]["old_test"][key] - out["candidate"]["old_test"][key]
    gain = out["candidate"]["new_test"][key] - out["live"]["new_test"][key]
    out["rule"] = {"metric": key, "old_test_drop": round(drop, 4), "new_test_gain": round(gain, 4), "passes": bool(drop <= 0.01 and gain > 0)}
    (cand / f"comparison_{a.kind}.json").write_text(json.dumps(out, indent=2))

    print(f"\n{a.kind}: {key}")
    print(f"{'test set':22s} {'live':>8s} {'candidate':>10s}")
    for split in out["live"]:
        print(f"{split:22s} {out['live'][split][key]:8.4f} {out['candidate'][split][key]:10.4f}   ({out['live'][split].get('images', '')})")
        for c in watch:
            lv, cv = out["live"][split][fmt].get(c), out["candidate"][split][fmt].get(c)
            if lv is not None or cv is not None:
                print(f"  {c:20s} {lv if lv is not None else '-':>8} {cv if cv is not None else '-':>10}")
    print("rule:", out["rule"])


if __name__ == "__main__":
    main()

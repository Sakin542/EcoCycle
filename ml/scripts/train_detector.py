"""Trains EcoCycle's waste item detector (YOLO, 16 item classes) on the GPU.

Starts from YOLO11-small pretrained on COCO and fine-tunes on data/det.
Exports the best weights to ONNX for the EcoCycle vision service.

    PIN_MEMORY=False python scripts/train_detector.py   # defaults (pinned memory crashes on some Windows setups)
    python scripts/train_detector.py --epochs 80 --model yolo11m.pt
Output: runs/det/<name>/ (Ultralytics results, plots, confusion matrix)
        models/waste_detector.onnx, models/waste_detector.json

Note: Ultralytics YOLO is AGPL-3.0. Fine for study and open-source use; a closed
commercial product needs an Ultralytics licence or a differently licensed detector.
"""

import argparse
import json
import shutil
from pathlib import Path

import torch
from ultralytics import YOLO

import taxonomy as T

ML = Path(__file__).resolve().parents[1]
DATA = ML / "data" / "det" / "data.yaml"
RUNS = ML / "runs" / "det"
MODELS = ML / "models"


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--model", default="yolo11s.pt")
    ap.add_argument("--epochs", type=int, default=60)
    ap.add_argument("--imgsz", type=int, default=640)
    ap.add_argument("--batch", type=int, default=16)
    ap.add_argument("--workers", type=int, default=6)
    ap.add_argument("--name", default="waste")
    ap.add_argument("--data", default="det", help="dataset folder under data/")
    ap.add_argument("--out", default=None, help="candidate folder: model, metrics and runs go there, models/ is left alone")
    args = ap.parse_args()
    global DATA, RUNS, MODELS
    DATA = ML / "data" / args.data / "data.yaml"
    if args.out:
        MODELS = Path(args.out).resolve()
        RUNS = MODELS / "runs" / "det"

    assert torch.cuda.is_available(), "CUDA GPU not available"
    MODELS.mkdir(parents=True, exist_ok=True)

    model = YOLO(args.model)
    model.train(
        data=str(DATA), epochs=args.epochs, imgsz=args.imgsz, batch=args.batch, device=0, workers=args.workers,
        project=str(RUNS), name=args.name, exist_ok=True, patience=15, cos_lr=True, close_mosaic=10, seed=42,
        plots=True, amp=True,
    )

    best = RUNS / args.name / "weights" / "best.pt"
    trained = YOLO(str(best))
    test = trained.val(data=str(DATA), split="test", imgsz=args.imgsz, device=0, project=str(RUNS), name=args.name + "-test", exist_ok=True)
    per_class = {T.ITEM_NAMES[int(c)]: round(float(m), 4) for c, m in zip(test.box.ap_class_index, test.box.maps[test.box.ap_class_index])}
    metrics = {
        "model": args.model, "imgsz": args.imgsz, "epochs": args.epochs,
        "test_map50": round(float(test.box.map50), 4), "test_map50_95": round(float(test.box.map), 4),
        "test_precision": round(float(test.box.mp), 4), "test_recall": round(float(test.box.mr), 4),
        "per_item_map50_95": per_class,
    }
    (RUNS / args.name / "test_metrics.json").write_text(json.dumps(metrics, indent=2))

    onnx = Path(trained.export(format="onnx", imgsz=args.imgsz, opset=17, simplify=False, dynamic=False))
    shutil.copy(onnx, MODELS / "waste_detector.onnx")
    (MODELS / "waste_detector.json").write_text(json.dumps({
        "items": T.ITEM_NAMES, "item_category": T.ITEMS, "imgsz": args.imgsz, **{k: v for k, v in metrics.items() if k.startswith("test_")},
    }, indent=2))
    print(json.dumps(metrics, indent=2))


if __name__ == "__main__":
    main()

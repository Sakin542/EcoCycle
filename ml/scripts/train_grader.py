"""Trains EcoCycle's material QUALITY grader (A / B / C) from staff-graded center photos (STEP 18).

Nothing here runs automatically: train only when enough real, staff-graded photos exist.

    php artisan vision:export-grading-data          # in the backend container
    copy storage/app/private/grading-export  ->  ml/data/grading
    python scripts/train_grader.py --check          # counts only, no training
    python scripts/train_grader.py                  # train, test, export

Same recipe as train_classifier.py (pretrained EfficientNet-B0, head first, then fine-tuning,
balanced sampling, best epoch by validation macro-F1, ONE final test), with grading changes:
  * classes are A, B, C (never "rejected": rejecting is always a person's decision);
  * the split is by group id, so photos of the same submission never sit in both train and test;
  * no strong colour changes in training (colour can be the dirt the model must see);
  * every material needs at least --min-per-grade photos of each grade, or the script stops;
  * a material is ALLOWED in waste_grader.json only if its test macro-F1 >= --min-f1 and
    A and C are confused in less than --max-ac-confusion of its A/C test photos.
The service suggests grades only for allowed materials, and only when VISION_GRADING_ENABLED.

Input:  data/grading/labels.csv  (file, material, grade, group, suggestion_seen_before_choice)
        data/grading/<material>/<grade>/<file>
Output: runs/grading/  (checkpoint, metrics.json, confusion_matrix.png)
        models/waste_grader.onnx, models/waste_grader.json   (only with --export, see below)
"""

import argparse
import csv
import json
import sys
import time
from collections import Counter, defaultdict
from pathlib import Path

import numpy as np

ML = Path(__file__).resolve().parents[1]
DATA = ML / "data" / "grading"
RUNS = ML / "runs" / "grading"
MODELS = ML / "models"
MEAN, STD = (0.485, 0.456, 0.406), (0.229, 0.224, 0.225)
CLASSES = ["A", "B", "C"]


def read_labels(data: Path) -> list[dict]:
    labels = data / "labels.csv"
    if not labels.exists():
        sys.exit(f"No dataset: {labels} is missing. Run `php artisan vision:export-grading-data` and copy the folder to {data}.")
    with labels.open(newline="", encoding="utf-8") as f:
        rows = [r for r in csv.DictReader(f) if r["grade"] in CLASSES and (data / r["file"]).exists()]
    if not rows:
        sys.exit("The dataset has no usable photos (only grades A, B and C are used).")
    return rows


def check_counts(rows: list[dict], min_per_grade: int) -> dict[str, Counter]:
    """Stops with a clear message when any material has too few photos of a grade."""
    counts: dict[str, Counter] = defaultdict(Counter)
    for r in rows:
        counts[r["material"]][r["grade"]] += 1
    short = {m: {g: c[g] for g in CLASSES if c[g] < min_per_grade} for m, c in counts.items()}
    short = {m: s for m, s in short.items() if s}
    print("photos per material and grade:")
    for m, c in sorted(counts.items()):
        print(f"  {m:15s} " + "  ".join(f"{g}={c[g]}" for g in CLASSES))
    if short:
        lines = [f"  {m}: " + ", ".join(f"{g} has {n} (needs {min_per_grade})" for g, n in s.items()) for m, s in sorted(short.items())]
        sys.exit("Not enough photos to train a grader yet. Every material needs at least "
                 f"{min_per_grade} center photos of each grade (a starting point, not a promise of quality):\n" + "\n".join(lines)
                 + "\nKeep grading at the counter with photos, or train with --materials for the ones that are ready.")
    return counts


def split_by_group(rows: list[dict], seed: int, val: float = 0.15, test: float = 0.15):
    """Whole groups (one submission's photos) go to train, val or test, never across two."""
    rng = np.random.default_rng(seed)
    by_group: dict[str, list[dict]] = defaultdict(list)
    for r in rows:
        by_group[r["group"]].append(r)
    groups = list(by_group)
    rng.shuffle(groups)
    n = len(groups)
    n_test, n_val = max(1, round(n * test)), max(1, round(n * val))
    parts = {"test": groups[:n_test], "val": groups[n_test:n_test + n_val], "train": groups[n_test + n_val:]}
    out = {k: [r for g in v for r in by_group[g]] for k, v in parts.items()}
    assert not (set(parts["train"]) & set(parts["test"])), "a group is in both train and test"
    return out


class GradedPhotos:
    """Module level, so Windows can hand it to DataLoader worker processes (a local class cannot be pickled)."""

    def __init__(self, data: Path, rows, tf):
        self.data, self.rows, self.tf = data, rows, tf

    def __len__(self):
        return len(self.rows)

    def __getitem__(self, i):
        from PIL import Image

        r = self.rows[i]
        return self.tf(Image.open(self.data / r["file"]).convert("RGB")), CLASSES.index(r["grade"])


def make_loaders(data: Path, split: dict, size: int, batch: int, workers: int):
    import torch
    from PIL import Image
    from torch.utils.data import DataLoader, WeightedRandomSampler
    from torchvision import transforms

    # Shape and framing changes only: no ColorJitter / hue / saturation, colour can be the dirt.
    train_tf = transforms.Compose([
        transforms.RandomResizedCrop(size, scale=(0.7, 1.0)),
        transforms.RandomHorizontalFlip(),
        transforms.RandomRotation(10),
        transforms.ToTensor(),
        transforms.Normalize(MEAN, STD),
    ])
    eval_tf = transforms.Compose([transforms.Resize(int(size * 1.14)), transforms.CenterCrop(size), transforms.ToTensor(), transforms.Normalize(MEAN, STD)])

    train = GradedPhotos(data, split["train"], train_tf)
    # Balanced over material x grade, so a common material or grade does not dominate.
    key = Counter((r["material"], r["grade"]) for r in split["train"])
    weights = [1.0 / key[(r["material"], r["grade"])] for r in split["train"]]
    sampler = WeightedRandomSampler(weights, num_samples=len(weights), replacement=True)
    kw = dict(batch_size=batch, num_workers=workers, pin_memory=False, persistent_workers=workers > 0)
    return DataLoader(train, sampler=sampler, **kw), DataLoader(GradedPhotos(data, split["val"], eval_tf), shuffle=False, **kw), DataLoader(GradedPhotos(data, split["test"], eval_tf), shuffle=False, **kw), torch


def per_material(rows: list[dict], preds: np.ndarray, labels: np.ndarray, min_f1: float, max_ac: float) -> dict:
    from sklearn.metrics import f1_score

    out = {}
    for m in sorted({r["material"] for r in rows}):
        idx = np.array([i for i, r in enumerate(rows) if r["material"] == m])
        p, t = preds[idx], labels[idx]
        ac_mask = np.isin(t, [0, 2])  # A or C photos
        ac_confused = float(((t == 0) & (p == 2) | (t == 2) & (p == 0))[ac_mask].mean()) if ac_mask.any() else 0.0
        f1 = float(f1_score(t, p, average="macro", labels=[0, 1, 2], zero_division=0))
        out[m] = {"photos": int(len(idx)), "accuracy": float((p == t).mean()), "macro_f1": f1, "a_c_confusion": ac_confused,
                  "allowed": f1 >= min_f1 and ac_confused < max_ac}
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--data", type=Path, default=DATA)
    ap.add_argument("--materials", nargs="*", help="only these material slugs")
    ap.add_argument("--min-per-grade", type=int, default=200, help="photos of each grade per material (starting point)")
    ap.add_argument("--min-f1", type=float, default=0.75, help="test macro-F1 a material needs to be allowed")
    ap.add_argument("--max-ac-confusion", type=float, default=0.05, help="max share of A/C test photos confused with each other")
    ap.add_argument("--include-influenced", action="store_true", help="also use photos graded after the AI suggestion was shown")
    ap.add_argument("--check", action="store_true", help="only count photos and stop")
    ap.add_argument("--export", action="store_true", help="write models/waste_grader.onnx + .json (otherwise runs/grading only)")
    ap.add_argument("--model", default="efficientnet_b0")
    ap.add_argument("--size", type=int, default=224)
    ap.add_argument("--batch", type=int, default=32)
    ap.add_argument("--head-epochs", type=int, default=3)
    ap.add_argument("--epochs", type=int, default=20)
    ap.add_argument("--lr", type=float, default=3e-4)
    ap.add_argument("--workers", type=int, default=4)
    ap.add_argument("--patience", type=int, default=6)
    ap.add_argument("--seed", type=int, default=18)
    ap.add_argument("--out", type=Path, default=None, help="put runs and an exported model here instead of runs/ and models/ (tests, candidates)")
    ap.add_argument("--experimental", action="store_true",
                    help="EXPERIMENTAL plastic grader from data/grading_exp (training grades by an AI assistant, test grades by a person); "
                         "see grader_experimental.py. The normal limits below are not changed by this.")
    ap.add_argument("--finish-only", action="store_true", help="--experimental: reuse the saved checkpoints, no retraining")
    args = ap.parse_args()
    if args.experimental:
        import grader_experimental

        if args.data == DATA:
            args.data = None
        grader_experimental.run(args)
        return
    global RUNS, MODELS
    if args.out:
        MODELS = args.out.resolve()
        RUNS = MODELS / "runs" / "grading"

    rows = read_labels(args.data)
    if not args.include_influenced:
        rows = [r for r in rows if r.get("suggestion_seen_before_choice", "no") != "yes"]
    if args.materials:
        rows = [r for r in rows if r["material"] in args.materials]
    check_counts(rows, args.min_per_grade)
    if args.check:
        print("Enough photos for every material. Run without --check to train.")
        return

    import timm
    import torch.nn as nn
    from sklearn.metrics import classification_report, confusion_matrix

    from train_classifier import evaluate, plot_confusion, run_epoch  # same loop, same metrics

    split = split_by_group(rows, args.seed)
    train_dl, val_dl, test_dl, torch = make_loaders(args.data, split, args.size, args.batch, args.workers)
    assert torch.cuda.is_available(), "CUDA GPU not available"
    device = torch.device("cuda")
    RUNS.mkdir(parents=True, exist_ok=True)
    print({k: len(v) for k, v in split.items()}, "photos (split by group)")

    model = timm.create_model(args.model, pretrained=True, num_classes=3).to(device)
    loss_fn = nn.CrossEntropyLoss(label_smoothing=0.05)
    scaler = torch.amp.GradScaler("cuda")
    best_f1, best_epoch, history = -1.0, 0, []
    start = time.time()

    for p in model.parameters():
        p.requires_grad = False
    for p in model.get_classifier().parameters():
        p.requires_grad = True
    opt = torch.optim.AdamW(model.get_classifier().parameters(), lr=args.lr * 10)
    for epoch in range(1, args.head_epochs + 1):
        loss = run_epoch(model, train_dl, opt, scaler, loss_fn, device)
        _, _, acc, f1 = evaluate(model, val_dl, device)
        history.append({"phase": "head", "epoch": epoch, "loss": loss, "val_acc": acc, "val_f1": f1})
        print(f"[head {epoch}] loss {loss:.4f}  val acc {acc:.4f}  macro-F1 {f1:.4f}")

    for p in model.parameters():
        p.requires_grad = True
    opt = torch.optim.AdamW(model.parameters(), lr=args.lr, weight_decay=0.05)
    sched = torch.optim.lr_scheduler.OneCycleLR(opt, max_lr=args.lr, total_steps=args.epochs * len(train_dl), pct_start=0.1)
    for epoch in range(1, args.epochs + 1):
        loss = run_epoch(model, train_dl, opt, scaler, loss_fn, device, sched)
        _, _, acc, f1 = evaluate(model, val_dl, device)
        history.append({"phase": "finetune", "epoch": epoch, "loss": loss, "val_acc": acc, "val_f1": f1})
        if f1 > best_f1:
            best_f1, best_epoch = f1, epoch
            torch.save({"model": model.state_dict(), "args": {k: str(v) if isinstance(v, Path) else v for k, v in vars(args).items()}}, RUNS / "best.pt")  # plain values: torch.load(weights_only=True) refuses Path objects
        print(f"[tune {epoch}] loss {loss:.4f}  val acc {acc:.4f}  macro-F1 {f1:.4f}{'  <- best' if epoch == best_epoch else ''}")
        if epoch - best_epoch >= args.patience:
            print("early stop: validation F1 stopped improving")
            break

    # ONE final test on groups the model has never seen.
    model.load_state_dict(torch.load(RUNS / "best.pt", weights_only=True)["model"])
    preds, labels, acc, f1 = evaluate(model, test_dl, device)
    cm = confusion_matrix(labels, preds, labels=[0, 1, 2])
    print(classification_report(labels, preds, labels=[0, 1, 2], target_names=CLASSES, digits=3, zero_division=0))
    materials = per_material(split["test"], preds, labels, args.min_f1, args.max_ac_confusion)
    ac = cm[0, 2] + cm[2, 0]
    ac_total = cm[0].sum() + cm[2].sum()
    allowed = [m for m, r in materials.items() if r["allowed"]]
    metrics = {
        "model": args.model, "classes": CLASSES, "test_accuracy": acc, "test_macro_f1": f1, "best_val_macro_f1": best_f1, "best_epoch": best_epoch,
        "a_c_confusion": float(ac / ac_total) if ac_total else 0.0, "confusion_matrix": cm.tolist(), "per_material": materials,
        "allowed_materials": allowed, "rules": {"min_f1": args.min_f1, "max_ac_confusion": args.max_ac_confusion, "min_per_grade": args.min_per_grade},
        "train_minutes": round((time.time() - start) / 60, 1), "history": history,
    }
    (RUNS / "metrics.json").write_text(json.dumps(metrics, indent=2))
    plot_confusion(cm, CLASSES, RUNS / "confusion_matrix.png")
    print(f"test accuracy {acc:.4f}, macro-F1 {f1:.4f}, A<->C confused in {metrics['a_c_confusion']:.1%} of A/C photos")
    for m, r in materials.items():
        print(f"  {m:15s} F1 {r['macro_f1']:.3f}  A<->C {r['a_c_confusion']:.1%}  {'ALLOWED' if r['allowed'] else 'not allowed'}")

    if not allowed:
        print("No material reached the bar, so nothing is exported. Collect more graded photos and train again.")
        return
    if not args.export:
        print("Results are in runs/grading. Re-run with --export to install the model for the vision service.")
        return
    model.eval().float()
    dummy = torch.randn(1, 3, args.size, args.size, device=device)
    torch.onnx.export(model, dummy, MODELS / "waste_grader.onnx", input_names=["image"], output_names=["logits"],
                      dynamic_axes={"image": {0: "batch"}, "logits": {0: "batch"}}, opset_version=17, dynamo=False)
    version = f"grader-{args.model}-{time.strftime('%Y%m%d')}"
    (MODELS / "waste_grader.json").write_text(json.dumps({
        "classes": CLASSES, "materials": allowed, "image_size": args.size, "resize": int(args.size * 1.14), "mean": MEAN, "std": STD,
        "model": args.model, "version": version, "test_accuracy": round(acc, 4), "test_macro_f1": round(f1, 4),
        "a_c_confusion": round(metrics["a_c_confusion"], 4), "per_material": {m: {k: round(v, 4) if isinstance(v, float) else v for k, v in r.items()} for m, r in materials.items()},
    }, indent=2))
    print(f"Exported {MODELS / 'waste_grader.onnx'} ({version}) for: {', '.join(allowed)}. Restart the vision container, then set VISION_GRADING_ENABLED=true.")


if __name__ == "__main__":
    main()

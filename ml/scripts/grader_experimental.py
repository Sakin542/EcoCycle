"""EXPERIMENTAL plastic grader, run by `train_grader.py --experimental` (Step 18 follow-up).

PROVENANCE: Training grades were made by an AI assistant. Test grades were made by a person.

Data: data/grading_exp/dataset/labels.csv from prepare_grading_exp.py build (fixed train/val/test split by
item; test rows carry the owner's grades only). The test photos are used ONCE, after every choice is made:
the image size (224 vs 384) and the best epoch are chosen on the validation photos only.

Augmentation keeps the dirt: crops keep at least 80 % of the photo, flips and small rotations, small
brightness changes only, no colour changes.

Output goes to --out (default candidates/grader-exp), never to models/: nothing is installed here.
  waste_grader.onnx / waste_grader.json   ("experimental": true, plastic only, provenance, test results)
  report.json, confusion_matrix.png, wrong_answers.jpg (20), heatmaps.jpg (12 Grad-CAM)
"""

import json
import time
from collections import Counter
from pathlib import Path

import numpy as np

ML = Path(__file__).resolve().parents[1]
DATA = ML / "data" / "grading_exp" / "dataset" / "labels.csv"
CLASSES = ["A", "B", "C"]
MEAN, STD = (0.485, 0.456, 0.406), (0.229, 0.224, 0.225)
PROVENANCE = "Training grades were made by an AI assistant. Test grades were made by a person."
MIN_PER_GRADE = 150
SOURCES = [
    "RealWaste (Single, Iranmanesh & Raad 2023, UCI dataset 908, CC BY 4.0): Plastic folder, 921 photos. "
    "Train/validation grades by an AI assistant (the owner's A/B/C override where given); test grades by the owner."
]


def read_rows(path: Path) -> list[dict]:
    import csv

    with path.open(newline="", encoding="utf-8") as h:
        return [r for r in csv.DictReader(h) if r["grade"] in CLASSES and Path(r["file"]).exists()]


class Photos:
    """Module level, so Windows can hand it to DataLoader worker processes (a local class cannot be pickled)."""

    def __init__(self, rows, tf):
        self.rows, self.tf = rows, tf

    def __len__(self):
        return len(self.rows)

    def __getitem__(self, i):
        from PIL import Image

        r = self.rows[i]
        return self.tf(Image.open(r["file"]).convert("RGB")), CLASSES.index(r["grade"])


def make_loaders(rows, size, batch, workers):
    import torch
    from PIL import Image
    from torch.utils.data import DataLoader, WeightedRandomSampler
    from torchvision import transforms

    train_tf = transforms.Compose([
        transforms.RandomResizedCrop(size, scale=(0.8, 1.0), ratio=(0.9, 1.1)),
        transforms.RandomHorizontalFlip(), transforms.RandomVerticalFlip(), transforms.RandomRotation(15),
        transforms.ColorJitter(brightness=0.1),  # brightness only: colour can be the dirt
        transforms.ToTensor(), transforms.Normalize(MEAN, STD),
    ])
    eval_tf = transforms.Compose([transforms.Resize(int(size * 1.14)), transforms.CenterCrop(size), transforms.ToTensor(), transforms.Normalize(MEAN, STD)])

    part = {s: [r for r in rows if r["split"] == s] for s in ("train", "val", "test")}
    counts = Counter(r["grade"] for r in part["train"])
    sampler = WeightedRandomSampler([1.0 / counts[r["grade"]] for r in part["train"]], num_samples=len(part["train"]), replacement=True)
    kw = dict(batch_size=batch, num_workers=workers, pin_memory=False, persistent_workers=workers > 0)
    return (DataLoader(Photos(part["train"], train_tf), sampler=sampler, **kw),
            DataLoader(Photos(part["val"], eval_tf), shuffle=False, **kw),
            DataLoader(Photos(part["test"], eval_tf), shuffle=False, **kw), part, eval_tf)


def train_one(rows, size, args, runs: Path):
    """Trains at one image size; returns (best val macro F1, checkpoint path, history). Lowers the batch on OOM."""
    import timm
    import torch
    import torch.nn as nn

    from train_classifier import evaluate, run_epoch

    batch = args.batch if size <= 224 else max(8, args.batch // 2)
    while True:
        try:
            train_dl, val_dl, _, _, _ = make_loaders(rows, size, batch, args.workers)
            device = torch.device("cuda")
            model = timm.create_model(args.model, pretrained=True, num_classes=3).to(device)
            loss_fn = nn.CrossEntropyLoss(label_smoothing=0.05)
            scaler = torch.amp.GradScaler("cuda")
            best, best_epoch, history = -1.0, 0, []
            ckpt = runs / f"best_{size}.pt"
            for p in model.parameters():
                p.requires_grad = False
            for p in model.get_classifier().parameters():
                p.requires_grad = True
            opt = torch.optim.AdamW(model.get_classifier().parameters(), lr=args.lr * 10)
            for e in range(1, args.head_epochs + 1):
                loss = run_epoch(model, train_dl, opt, scaler, loss_fn, device)
                _, _, acc, f1 = evaluate(model, val_dl, device)
                history.append({"size": size, "phase": "head", "epoch": e, "loss": loss, "val_acc": acc, "val_f1": f1})
                print(f"[{size} head {e}] loss {loss:.4f}  val acc {acc:.3f}  macro-F1 {f1:.3f}")
            for p in model.parameters():
                p.requires_grad = True
            opt = torch.optim.AdamW(model.parameters(), lr=args.lr, weight_decay=0.05)
            sched = torch.optim.lr_scheduler.OneCycleLR(opt, max_lr=args.lr, total_steps=args.epochs * len(train_dl), pct_start=0.1)
            for e in range(1, args.epochs + 1):
                loss = run_epoch(model, train_dl, opt, scaler, loss_fn, device, sched)
                _, _, acc, f1 = evaluate(model, val_dl, device)
                history.append({"size": size, "phase": "finetune", "epoch": e, "loss": loss, "val_acc": acc, "val_f1": f1})
                if f1 > best:
                    best, best_epoch = f1, e
                    torch.save({"model": model.state_dict(), "size": size, "model_name": args.model}, ckpt)
                print(f"[{size} tune {e}] loss {loss:.4f}  val acc {acc:.3f}  macro-F1 {f1:.3f}{'  <- best' if e == best_epoch else ''}")
                if e - best_epoch >= args.patience:
                    print("early stop")
                    break
            return best, ckpt, history, batch
        except torch.cuda.OutOfMemoryError:
            torch.cuda.empty_cache()
            if batch <= 4:
                raise
            batch //= 2
            print(f"GPU memory full at size {size}: batch lowered to {batch}")


def metrics(preds, labels, rows):
    from sklearn.metrics import confusion_matrix, f1_score

    cm = confusion_matrix(labels, preds, labels=[0, 1, 2])
    ac_mask = np.isin(labels, [0, 2])
    majority = Counter(labels.tolist()).most_common(1)[0][0]
    base = np.full_like(labels, majority)
    return {
        "photos": int(len(labels)), "items": len({r["group"] for r in rows}),
        "accuracy": round(float((preds == labels).mean()), 4),
        "macro_f1": round(float(f1_score(labels, preds, average="macro", labels=[0, 1, 2], zero_division=0)), 4),
        "per_grade_f1": dict(zip(CLASSES, [round(float(x), 4) for x in f1_score(labels, preds, average=None, labels=[0, 1, 2], zero_division=0)])),
        "confusion_matrix_rows_true_cols_pred": cm.tolist(),
        "a_c_confused": round(float((((labels == 0) & (preds == 2)) | ((labels == 2) & (preds == 0)))[ac_mask].mean()), 4) if ac_mask.any() else 0.0,
        "baseline_most_common_grade": {"grade": CLASSES[majority], "accuracy": round(float((base == labels).mean()), 4),
                                       "macro_f1": round(float(f1_score(labels, base, average="macro", labels=[0, 1, 2], zero_division=0)), 4)},
    }


def predict(model, loader, device):
    import torch

    model.eval()
    out, ys = [], []
    with torch.no_grad():
        for x, y in loader:
            with torch.autocast("cuda", dtype=torch.float16):
                out.append(torch.softmax(model(x.to(device)).float(), 1).cpu())
            ys.append(y)
    p = torch.cat(out).numpy()
    return p.argmax(1), torch.cat(ys).numpy(), p


def picture_grid(items, path: Path, cols=5, tile=220, title=None):
    from PIL import Image, ImageDraw

    rows_n = (len(items) + cols - 1) // cols
    sheet = Image.new("RGB", (cols * tile, rows_n * (tile + 28) + (30 if title else 0)), "white")
    d = ImageDraw.Draw(sheet)
    y0 = 30 if title else 0
    if title:
        d.text((8, 8), title, fill="black")
    for k, (im, caption) in enumerate(items):
        x, y = (k % cols) * tile, y0 + (k // cols) * (tile + 28)
        sheet.paste(im.resize((tile - 6, tile - 6)), (x + 3, y + 3))
        d.text((x + 6, y + tile - 2), caption, fill="black")
    sheet.save(path, quality=90)


def gradcam(model, x, target, layer):
    """Grad-CAM heat map (where the model looks) for one image tensor [1,3,H,W]."""
    import torch

    acts, grads = {}, {}

    def fwd(m, i, o):  # keep the activation and catch its gradient; returning None leaves both unchanged
        acts["a"] = o
        o.register_hook(lambda g: grads.__setitem__("g", g))

    h = layer.register_forward_hook(fwd)
    model.zero_grad()
    out = model(x)
    out[0, target].backward()
    h.remove()
    w = grads["g"].mean(dim=(2, 3), keepdim=True)
    cam = torch.relu((w * acts["a"]).sum(1))[0]
    cam = cam / (cam.max() + 1e-8)
    return cam.detach().cpu().numpy()


def run(args):
    import torch
    from PIL import Image

    rows = read_rows(Path(args.data) if args.data and str(args.data).endswith(".csv") else DATA)
    counts = Counter(r["grade"] for r in rows)
    print("photos per grade (all parts):", dict(counts), "| per part:", {s: dict(Counter(r["grade"] for r in rows if r["split"] == s)) for s in ("train", "val", "test")})
    short = {g: counts[g] for g in CLASSES if counts[g] < MIN_PER_GRADE}
    if short:
        raise SystemExit(f"Not enough photos: every grade needs at least {MIN_PER_GRADE}. Have: {short}")
    test_rows = [r for r in rows if r["split"] == "test"]
    global PROVENANCE
    if all(r["grade_source"] == "person" for r in test_rows):
        PROVENANCE = "Training grades were made by an AI assistant. Test grades were made by a person."
    else:
        n_person = sum(1 for r in test_rows if r["grade_source"] == "person")
        PROVENANCE = ("Training and test grades were made by an AI assistant (the owner's choice); the owner's own grades "
                      f"replace the assistant's where given ({n_person} of {len(test_rows)} test photos). No person has checked "
                      "the other grades yet: the test shows how well the model copies the assistant.")
    print("PROVENANCE:", PROVENANCE)
    assert torch.cuda.is_available(), "CUDA GPU not available"
    out = (ML / args.out).resolve() if args.out else (ML / "candidates" / "grader-exp")
    runs = out / "runs"
    runs.mkdir(parents=True, exist_ok=True)
    start = time.time()

    # 1) choose the image size on VALIDATION photos only
    results = {}
    if getattr(args, "finish_only", False):
        # Reuse the checkpoints of a run that stopped after testing (no retraining, nothing re-chosen).
        val = json.loads((runs / "validation.json").read_text())
        for size in (224, 384):
            results[size] = {"val_macro_f1": val[str(size)], "ckpt": runs / f"best_{size}.pt", "history": [], "batch": None}
    else:
        for size in (224, 384):
            best, ckpt, history, batch = train_one(rows, size, args, runs)
            results[size] = {"val_macro_f1": round(best, 4), "ckpt": ckpt, "history": history, "batch": batch}
            print(f"size {size}: best validation macro-F1 {best:.4f}")
        (runs / "validation.json").write_text(json.dumps({str(s): results[s]["val_macro_f1"] for s in results}))
    size = max(results, key=lambda s: results[s]["val_macro_f1"])
    print(f"chosen on validation: size {size}")

    # 2) ONE test, after every choice is made
    import timm

    device = torch.device("cuda")
    model = timm.create_model(args.model, pretrained=False, num_classes=3).to(device)
    model.load_state_dict(torch.load(results[size]["ckpt"], weights_only=True)["model"])
    _, _, test_dl, part, eval_tf = make_loaders(rows, size, 16, 0)
    preds, labels, probs = predict(model, test_dl, device)
    test = metrics(preds, labels, part["test"])
    print(json.dumps(test, indent=1))

    from train_classifier import plot_confusion

    plot_confusion(np.array(test["confusion_matrix_rows_true_cols_pred"]), CLASSES, out / "confusion_matrix.png")
    wrong = [i for i in range(len(labels)) if preds[i] != labels[i]][:20]
    picture_grid([(Image.open(part["test"][i]["file"]).convert("RGB"),
                   f"{Path(part['test'][i]['file']).name}: label {CLASSES[labels[i]]}, model {CLASSES[preds[i]]} {probs[i].max():.0%}") for i in wrong],
                 out / "wrong_answers.jpg", title=f"{len(wrong)} wrong answers on the test (test label vs model; see provenance)")

    # heat maps: 12 test photos, 4 per grade where possible
    layer = model.conv_head if hasattr(model, "conv_head") else list(model.children())[-3]
    pick, per = [], Counter()
    for i in range(len(labels)):
        if per[labels[i]] < 4:
            pick.append(i)
            per[labels[i]] += 1
    tiles = []
    model.eval()
    for i in pick[:12]:
        im = Image.open(part["test"][i]["file"]).convert("RGB")
        x = eval_tf(im).unsqueeze(0).to(device).requires_grad_(True)
        cam = gradcam(model.float(), x, int(preds[i]), layer)
        base = im.resize((size, size))
        heat = Image.fromarray(np.uint8(cam * 255)).resize((size, size)).convert("L")
        red = Image.new("RGB", (size, size), (255, 0, 0))
        tiles.append((Image.composite(red, base, heat.point(lambda v: int(v * 0.55))), f"label {CLASSES[labels[i]]} model {CLASSES[preds[i]]}"))
    picture_grid(tiles, out / "heatmaps.jpg", cols=4, title="Where the model looks (red): the item or the table?")

    # 3) export to the candidate folder only (not installed)
    model.eval().float()
    dummy = torch.randn(1, 3, size, size, device=device)
    torch.onnx.export(model, dummy, out / "waste_grader.onnx", input_names=["image"], output_names=["logits"],
                      dynamic_axes={"image": {0: "batch"}, "logits": {0: "batch"}}, opset_version=17, dynamo=False)
    version = f"grader-exp-{args.model}-{size}-{time.strftime('%Y%m%d')}"
    meta = {
        "experimental": True, "provenance": PROVENANCE, "test_grades_by": dict(Counter(r["grade_source"] for r in test_rows)), "classes": CLASSES, "materials": ["plastic"],
        "image_size": size, "resize": int(size * 1.14), "mean": MEAN, "std": STD, "model": args.model, "version": version,
        "sources": SOURCES,
        "tests": {"realwaste": test, "home": None},
        "note": "Small test: the numbers are not exact. Not installed. Home test still to come (10 items held out).",
        "validation": {str(s): results[s]["val_macro_f1"] for s in results},
    }
    (out / "waste_grader.json").write_text(json.dumps(meta, indent=2))
    report = {**meta, "train_minutes": round((time.time() - start) / 60, 1),
              "history": results[224]["history"] + results[384]["history"],
              "files": ["confusion_matrix.png", "wrong_answers.jpg", "heatmaps.jpg"]}
    (out / "report.json").write_text(json.dumps(report, indent=2))
    print(f"\n{PROVENANCE}\nSaved to {out} (NOT installed). Test macro-F1 {test['macro_f1']} vs most-common-grade baseline {test['baseline_most_common_grade']['macro_f1']}.")

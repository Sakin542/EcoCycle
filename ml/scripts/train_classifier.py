"""Trains EcoCycle's waste category classifier (9 categories) on the GPU.

Transfer learning: EfficientNet-B0 pretrained on ImageNet, new 9-way head.
  phase 1: only the new head learns (a few epochs, higher learning rate)
  phase 2: the whole network is fine-tuned at a low learning rate
Balanced sampling keeps small categories (hazardous, e-waste) from being ignored.
The checkpoint with the best validation macro-F1 is kept, evaluated on the test
split, and exported to ONNX for the EcoCycle vision service.

    python scripts/train_classifier.py              # defaults
    python scripts/train_classifier.py --epochs 25 --batch 64
Input:  data/cls/{train,val,test}/<category>/*.jpg   (from prepare_classification.py)
Output: runs/cls/  (checkpoints, metrics, confusion matrix)
        models/waste_classifier.onnx, models/waste_classifier.json
"""

import argparse
import json
import time
from collections import Counter
from pathlib import Path

import numpy as np
import timm
import torch
import torch.nn as nn
from sklearn.metrics import classification_report, confusion_matrix, f1_score
from torch.utils.data import DataLoader, WeightedRandomSampler
from torchvision import datasets, transforms

ML = Path(__file__).resolve().parents[1]
DATA = ML / "data" / "cls"
RUNS = ML / "runs" / "cls"
MODELS = ML / "models"
MEAN, STD = (0.485, 0.456, 0.406), (0.229, 0.224, 0.225)


def loaders(size: int, batch: int, workers: int, DATA: Path = DATA):
    train_tf = transforms.Compose([
        transforms.RandomResizedCrop(size, scale=(0.6, 1.0)),
        transforms.RandomHorizontalFlip(),
        transforms.RandomRotation(15),
        transforms.ColorJitter(0.3, 0.3, 0.3, 0.05),
        transforms.ToTensor(),
        transforms.Normalize(MEAN, STD),
    ])
    eval_tf = transforms.Compose([
        transforms.Resize(int(size * 1.14)),
        transforms.CenterCrop(size),
        transforms.ToTensor(),
        transforms.Normalize(MEAN, STD),
    ])
    train = datasets.ImageFolder(DATA / "train", train_tf)
    val = datasets.ImageFolder(DATA / "val", eval_tf)
    test = datasets.ImageFolder(DATA / "test", eval_tf)
    assert train.classes == val.classes == test.classes, "split folders differ"

    counts = Counter(train.targets)
    weights = [1.0 / counts[t] for t in train.targets]
    sampler = WeightedRandomSampler(weights, num_samples=len(weights), replacement=True)
    # pin_memory off: on Windows it intermittently fails with "CUDA error: resource already mapped".
    kw = dict(batch_size=batch, num_workers=workers, pin_memory=False, persistent_workers=workers > 0)
    return (
        DataLoader(train, sampler=sampler, **kw),
        DataLoader(val, shuffle=False, **kw),
        DataLoader(test, shuffle=False, **kw),
        train.classes,
        counts,
    )


@torch.no_grad()
def evaluate(model, loader, device):
    model.eval()
    preds, labels = [], []
    for x, y in loader:
        with torch.autocast("cuda", dtype=torch.float16):
            out = model(x.to(device, non_blocking=True))
        preds.append(out.argmax(1).cpu())
        labels.append(y)
    p, t = torch.cat(preds).numpy(), torch.cat(labels).numpy()
    return p, t, float((p == t).mean()), float(f1_score(t, p, average="macro"))


def run_epoch(model, loader, opt, scaler, loss_fn, device, sched=None):
    model.train()
    total, n = 0.0, 0
    for x, y in loader:
        x, y = x.to(device, non_blocking=True), y.to(device, non_blocking=True)
        with torch.autocast("cuda", dtype=torch.float16):
            loss = loss_fn(model(x), y)
        opt.zero_grad(set_to_none=True)
        scaler.scale(loss).backward()
        scaler.step(opt)
        scaler.update()
        if sched:
            sched.step()
        total += loss.item() * len(y)
        n += len(y)
    return total / n


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--model", default="efficientnet_b0")
    ap.add_argument("--size", type=int, default=224)
    ap.add_argument("--batch", type=int, default=64)
    ap.add_argument("--head-epochs", type=int, default=3)
    ap.add_argument("--epochs", type=int, default=20, help="full fine-tuning epochs")
    ap.add_argument("--lr", type=float, default=3e-4)
    ap.add_argument("--workers", type=int, default=6)
    ap.add_argument("--patience", type=int, default=6)
    ap.add_argument("--data", default="cls", help="dataset folder under data/")
    ap.add_argument("--out", default=None, help="candidate folder: model, metrics and runs go there, models/ is left alone")
    args = ap.parse_args()
    global RUNS, MODELS
    if args.out:
        MODELS = Path(args.out).resolve()
        RUNS = MODELS / "runs" / "cls"

    assert torch.cuda.is_available(), "CUDA GPU not available"
    device = torch.device("cuda")
    torch.backends.cudnn.benchmark = True
    RUNS.mkdir(parents=True, exist_ok=True)
    MODELS.mkdir(parents=True, exist_ok=True)

    train_dl, val_dl, test_dl, classes, counts = loaders(args.size, args.batch, args.workers, ML / "data" / args.data)
    print("classes:", classes)
    print("train images per class:", {classes[k]: v for k, v in sorted(counts.items())})
    print("GPU:", torch.cuda.get_device_name(0))

    model = timm.create_model(args.model, pretrained=True, num_classes=len(classes)).to(device)
    loss_fn = nn.CrossEntropyLoss(label_smoothing=0.1)
    scaler = torch.amp.GradScaler("cuda")
    history, best_f1, best_epoch = [], -1.0, 0
    start = time.time()

    # Phase 1: train only the classifier head.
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

    # Phase 2: fine-tune everything with a cosine schedule.
    for p in model.parameters():
        p.requires_grad = True
    opt = torch.optim.AdamW(model.parameters(), lr=args.lr, weight_decay=0.05)
    sched = torch.optim.lr_scheduler.OneCycleLR(opt, max_lr=args.lr, total_steps=args.epochs * len(train_dl), pct_start=0.1)
    for epoch in range(1, args.epochs + 1):
        loss = run_epoch(model, train_dl, opt, scaler, loss_fn, device, sched)
        _, _, acc, f1 = evaluate(model, val_dl, device)
        history.append({"phase": "finetune", "epoch": epoch, "loss": loss, "val_acc": acc, "val_f1": f1})
        flag = ""
        if f1 > best_f1:
            best_f1, best_epoch = f1, epoch
            torch.save({"model": model.state_dict(), "classes": classes, "args": vars(args)}, RUNS / "best.pt")
            flag = "  <- best"
        print(f"[tune {epoch}] loss {loss:.4f}  val acc {acc:.4f}  macro-F1 {f1:.4f}{flag}")
        if epoch - best_epoch >= args.patience:
            print("early stop: validation F1 stopped improving")
            break

    # Test the best checkpoint on photos it has never seen.
    model.load_state_dict(torch.load(RUNS / "best.pt", weights_only=True)["model"])
    preds, labels, acc, f1 = evaluate(model, test_dl, device)
    report = classification_report(labels, preds, target_names=classes, digits=3, output_dict=True)
    cm = confusion_matrix(labels, preds)
    print(classification_report(labels, preds, target_names=classes, digits=3))
    minutes = (time.time() - start) / 60

    metrics = {
        "model": args.model, "image_size": args.size, "classes": classes,
        "test_accuracy": acc, "test_macro_f1": f1, "best_val_macro_f1": best_f1, "best_epoch": best_epoch,
        "train_minutes": round(minutes, 1), "train_counts": {classes[k]: v for k, v in counts.items()},
        "per_class": {c: report[c] for c in classes}, "confusion_matrix": cm.tolist(), "history": history,
    }
    (RUNS / "metrics.json").write_text(json.dumps(metrics, indent=2))
    plot_confusion(cm, classes, RUNS / "confusion_matrix.png")

    # Export for the vision service (CPU inference with onnxruntime).
    model.eval().float()
    dummy = torch.randn(1, 3, args.size, args.size, device=device)
    onnx_path = MODELS / "waste_classifier.onnx"
    torch.onnx.export(model, dummy, onnx_path, input_names=["image"], output_names=["logits"],
                      dynamic_axes={"image": {0: "batch"}, "logits": {0: "batch"}}, opset_version=17, dynamo=False)
    (MODELS / "waste_classifier.json").write_text(json.dumps({
        "classes": classes, "image_size": args.size, "mean": MEAN, "std": STD, "resize": int(args.size * 1.14),
        "model": args.model, "test_accuracy": round(acc, 4), "test_macro_f1": round(f1, 4),
    }, indent=2))
    print(f"test accuracy {acc:.4f}, macro-F1 {f1:.4f}, {minutes:.1f} min. Exported {onnx_path}")


def plot_confusion(cm: np.ndarray, classes, path: Path) -> None:
    import matplotlib
    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    norm = cm / cm.sum(axis=1, keepdims=True).clip(min=1)
    fig, ax = plt.subplots(figsize=(8, 7))
    ax.imshow(norm, cmap="Greens", vmin=0, vmax=1)
    ax.set_xticks(range(len(classes)), classes, rotation=45, ha="right")
    ax.set_yticks(range(len(classes)), classes)
    ax.set_xlabel("Predicted")
    ax.set_ylabel("Actual")
    for i in range(len(classes)):
        for j in range(len(classes)):
            ax.text(j, i, f"{norm[i, j]:.2f}", ha="center", va="center", fontsize=8, color="white" if norm[i, j] > 0.5 else "black")
    ax.set_title("Waste classifier, test set (row-normalised)")
    fig.tight_layout()
    fig.savefig(path, dpi=150)


if __name__ == "__main__":
    main()

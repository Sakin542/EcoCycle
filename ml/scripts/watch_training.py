"""Live view of a training run: epoch, accuracy so far and the estimated finish time. Read-only.

    python scripts/watch_training.py                      # the newest run under candidates/
    python scripts/watch_training.py <run folder>         # e.g. candidates/step18-followup/runs/det/waste

Refreshes every 30 s; stop it with Ctrl+C (the training keeps running).
"""

import csv
import datetime as dt
import sys
import time
from pathlib import Path

ML = Path(__file__).resolve().parents[1]


def newest_run() -> Path | None:
    runs = [p.parent for p in (ML / "candidates").rglob("results.csv")] + [p.parent for p in (ML / "candidates").rglob("metrics_live.csv")]
    return max(runs, key=lambda p: max(f.stat().st_mtime for f in p.iterdir()), default=None)


def show(run: Path) -> None:
    rows = list(csv.DictReader((run / "results.csv").open(encoding="utf-8")))
    args = (run / "args.yaml").read_text(encoding="utf-8") if (run / "args.yaml").exists() else ""
    total = int(next((line.split(":")[1] for line in args.splitlines() if line.startswith("epochs:")), "60"))
    patience = int(next((line.split(":")[1] for line in args.splitlines() if line.startswith("patience:")), "15"))
    print("\033[2J\033[H", end="")  # clear the screen (ANSI), no shell involved
    print(f"Run: {run.relative_to(ML)}    {dt.datetime.now():%H:%M:%S}")
    if not rows:
        print("Starting... no epoch finished yet.")
        return
    key = "metrics/mAP50(B)"
    done = int(rows[-1]["epoch"])
    secs = float(rows[-1]["time"])
    per_epoch = secs / done
    best = max(rows, key=lambda r: float(r[key]))
    left = (total - done) * per_epoch
    finish = dt.datetime.now() + dt.timedelta(seconds=left)
    bar = "#" * round(30 * done / total)
    print(f"Epoch {done}/{total}  [{bar:<30}]  {per_epoch / 60:.1f} min per epoch")
    print(f"mAP@50 now {float(rows[-1][key]):.3f}   best {float(best[key]):.3f} (epoch {best['epoch']})   live model: 0.788")
    print(f"Finish at the latest about {finish:%H:%M} (in {left / 60:.0f} min), then the test-set check and export (~3 min).")
    since_best = done - int(best["epoch"])
    print(f"It stops early if no better epoch for {patience} epochs (now {since_best}).")
    print("\nLast epochs:")
    for r in rows[-5:]:
        print(f"  epoch {int(r['epoch']):3d}   mAP@50 {float(r[key]):.3f}   mAP@50-95 {float(r['metrics/mAP50-95(B)']):.3f}")
    if (run.parent / f"{run.name}-test").exists() or (run / "weights" / "best.onnx").exists():
        print("\nTraining finished; testing / exporting.")


def main():
    run = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else newest_run()
    if not run or not (run / "results.csv").exists():
        sys.exit("No training run with results.csv found yet.")
    while True:
        try:
            show(run)
        except Exception as e:  # the file is being written: try again next round
            print("reading...", e)
        time.sleep(30)


if __name__ == "__main__":
    try:
        main()
    except KeyboardInterrupt:
        pass

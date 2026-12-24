"""EXPERIMENTAL plastic grader (Step 18 follow-up): split, check and build the dataset.

Training grades were made by an AI assistant. Test grades were made by a person.

    python scripts/prepare_grading_exp.py split     # 70/15/15 by item (and near-identical photos), balanced by grade
    python scripts/prepare_grading_exp.py compare   # the owner's test grades vs the assistant's, per grade (stops below 80 %)
    python scripts/prepare_grading_exp.py build     # data/grading_exp/dataset/labels.csv for train_grader.py --experimental

Inputs (data/grading_exp/, outside git):
  claude_labels.csv        file, item_id, grade, grader=claude   (the assistant's grades, all 921 photos)
  realwaste_labels.csv     the owner's grades from the grading page (A/B/C override the assistant's)
  test_owner_labels.csv    the owner's grades of the TEST photos only (grading page --test)
The test photos are never used to train or to choose settings: `build` uses only the owner's grade for them.
"""

import argparse
import csv
import random
import sys
from collections import Counter, defaultdict
from pathlib import Path

from PIL import Image

ML = Path(__file__).resolve().parents[1]
EXP = ML / "data" / "grading_exp"
PHOTOS = ML / "data" / "raw" / "realwaste" / "realwaste" / "realwaste-main" / "RealWaste" / "Plastic"
SPLIT = EXP / "split.csv"
GRADES = ["A", "B", "C"]
NEAR = 10  # dHash bits of 256: at or below, two photos count as the same picture
SEED = 18
AGREE_MIN = 0.80


def read(path: Path) -> dict[str, dict]:
    if not path.exists():
        return {}
    with path.open(newline="", encoding="utf-8") as h:
        return {r["file"]: r for r in csv.DictReader(h)}


def train_grades() -> dict[str, dict]:
    """The assistant's grade, replaced by the owner's A/B/C where the owner graded the photo on the page."""
    rows = read(EXP / "claude_labels.csv")
    if not rows:
        sys.exit("data/grading_exp/claude_labels.csv is missing.")
    owner = read(EXP / "realwaste_labels.csv")
    for f, r in rows.items():
        o = owner.get(f, {}).get("grade")
        r["source"] = "owner" if o in GRADES else "assistant"
        if o in GRADES:
            r["grade"] = o
    return rows


def dhash(p: Path, n: int = 16) -> int:
    g = Image.open(p).convert("L").resize((n + 1, n))
    px = g.load()
    return int("".join("1" if px[x, y] > px[x + 1, y] else "0" for y in range(n) for x in range(n)), 2)


def split() -> None:
    rows = {f: r for f, r in train_grades().items() if r["grade"] in GRADES}
    parent = {f: f for f in rows}

    def find(x):
        while parent[x] != x:
            parent[x] = parent[parent[x]]
            x = parent[x]
        return x

    def union(a, b):
        parent[find(a)] = find(b)

    by_item = defaultdict(list)
    for f, r in rows.items():
        by_item[r["item_id"]].append(f)
    for fs in by_item.values():
        for f in fs[1:]:
            union(fs[0], f)
    hashes = {f: dhash(PHOTOS / f) for f in rows}
    files = sorted(rows)
    near_pairs = 0
    for i, a in enumerate(files):
        for b in files[i + 1:]:
            if bin(hashes[a] ^ hashes[b]).count("1") <= NEAR:
                union(a, b)
                near_pairs += 1
    groups = defaultdict(list)
    for f in rows:
        groups[find(f)].append(f)

    # Balanced by grade: each group goes into the bucket of its most common grade.
    buckets = defaultdict(list)
    for g, fs in groups.items():
        buckets[Counter(rows[f]["grade"] for f in fs).most_common(1)[0][0]].append(g)
    rng = random.Random(SEED)
    part = {}
    for grade, gs in sorted(buckets.items()):
        gs.sort()
        rng.shuffle(gs)
        total = sum(len(groups[g]) for g in gs)
        n_test = n_val = 0
        for g in gs:
            if n_test < 0.15 * total:
                part[g], n_test = "test", n_test + len(groups[g])
            elif n_val < 0.15 * total:
                part[g], n_val = "val", n_val + len(groups[g])
            else:
                part[g] = "train"
    with SPLIT.open("w", newline="", encoding="utf-8") as h:
        w = csv.writer(h)
        w.writerow(["file", "item_id", "group", "split"])
        for f in sorted(rows, key=lambda x: int(x[8:-4])):
            w.writerow([f, rows[f]["item_id"], "g-" + find(f)[8:-4], part[find(f)]])
    print(f"{len(rows)} photos (skips left out), {len(groups)} groups after joining items and {near_pairs} near-identical pair(s)")
    table({f: {"split": part[find(f)], "grade": rows[f]["grade"], "group": find(f)} for f in rows}, "the assistant's grades")


def table(rows: dict, whose: str) -> None:
    print(f"\nPhotos (groups) per grade and part, by {whose}:")
    print(f"  {'part':6s}" + "".join(f"{g:>14s}" for g in GRADES) + f"{'total':>14s}")
    for s in ("train", "val", "test"):
        sel = [r for r in rows.values() if r["split"] == s]
        cells = []
        for g in GRADES:
            ph = [r for r in sel if r["grade"] == g]
            cells.append(f"{len(ph)} ({len({r['group'] for r in ph})})")
        print(f"  {s:6s}" + "".join(f"{c:>14s}" for c in cells) + f"{len(sel):>8d} ({len({r['group'] for r in sel})})")


def compare() -> None:
    split_rows = read(SPLIT)
    test = [f for f, r in split_rows.items() if r["split"] == "test"]
    owner = read(EXP / "test_owner_labels.csv")
    mine = train_grades()
    done = [f for f in test if owner.get(f, {}).get("grade")]
    print(f"Test photos: {len(test)}, graded by the owner: {len(done)}")
    if len(done) < len(test):
        sys.exit(f"{len(test) - len(done)} test photo(s) still need your grade on the grading page (--test).")
    pairs = [(owner[f]["grade"], mine[f]["grade"], f) for f in test]
    print(f"\nThe assistant's grade compared with YOURS (your grade is the correct answer):")
    ok_all = True
    for g in GRADES + ["skip"]:
        sel = [p for p in pairs if p[0] == g]
        if not sel:
            continue
        same = sum(1 for o, m, _ in sel if o == m)
        rate = same / len(sel)
        ok_all &= rate >= AGREE_MIN or g == "skip"
        print(f"  you said {g:5s}: {len(sel):3d} photos, assistant agreed {same:3d} = {rate:.0%}")
    overall = sum(1 for o, m, _ in pairs if o == m) / len(pairs)
    print(f"  overall: {overall:.0%}")
    diff = [p for p in pairs if p[0] != p[1]]
    if not ok_all or overall < AGREE_MIN:
        print(f"\nBelow {AGREE_MIN:.0%}: STOP before training. The differences ({len(diff)}):")
        for o, m, f in sorted(diff, key=lambda p: int(p[2][8:-4])):
            print(f"  {f:18s} you {o:5s} assistant {m}")
        sys.exit(1)
    print(f"\nAt least {AGREE_MIN:.0%} for every grade: training may start. Differences ({len(diff)}):")
    for o, m, f in sorted(diff, key=lambda p: int(p[2][8:-4])):
        print(f"  {f:18s} you {o:5s} assistant {m}")


def build(test_by_assistant: bool = False) -> None:
    """labels.csv for train_grader.py --experimental: train/val = assistant (owner overrides), test = owner only.
    With --test-by-assistant (the owner's choice) the test also uses the assistant's grades, marked as such."""
    split_rows = read(SPLIT)
    grades = train_grades()
    owner_test = read(EXP / "test_owner_labels.csv")
    out = EXP / "dataset"
    out.mkdir(parents=True, exist_ok=True)
    rows = []
    for f, s in split_rows.items():
        if s["split"] == "test" and not test_by_assistant:
            g, src = owner_test.get(f, {}).get("grade"), "person"
        else:
            g, src = grades[f]["grade"], "person" if grades[f]["source"] == "owner" else "ai-assistant"
        if g not in GRADES:
            continue
        rows.append({"file": str((PHOTOS / f).resolve()), "material": "plastic", "grade": g, "group": s["group"],
                     "split": s["split"], "grade_source": src, "suggestion_seen_before_choice": "no"})
    with (out / "labels.csv").open("w", newline="", encoding="utf-8") as h:
        w = csv.DictWriter(h, fieldnames=list(rows[0]))
        w.writeheader()
        w.writerows(rows)
    print(f"Wrote {len(rows)} rows to {out / 'labels.csv'}")
    table({r["file"]: {"split": r["split"], "grade": r["grade"], "group": r["group"]} for r in rows}, "the grades used (test = " + ("the assistant's, marked" if test_by_assistant else "yours") + ")")
    short = [(s, g) for s in ("train",) for g in GRADES if sum(1 for r in rows if r["split"] == s and r["grade"] == g) < 150 * 0.7]
    if short:
        print("Note: fewer than about 105 training photos for", short)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("cmd", choices=["split", "compare", "build"])
    ap.add_argument("--test-by-assistant", action="store_true", help="build: test grades by the assistant too (the owner's choice; marked in every output)")
    a = ap.parse_args()
    if a.cmd == "build":
        build(a.test_by_assistant)
    else:
        {"split": split, "compare": compare}[a.cmd]()


if __name__ == "__main__":
    main()

"""Imports YOUR OWN graded photos (taken at real centers or sorting places, graded by a person) into the
grading dataset, and joins them with the photos exported from EcoCycle (Step 18 follow-up, Part 3).

Grades come only from people: the grade column of your CSV. Nothing here guesses, fills in or changes
a grade, and AI suggestions are never used as grades.

    python scripts/import_grading_photos.py import <photo folder> <photos.csv>   # checks, then copies
    python scripts/import_grading_photos.py import <photo folder> <photos.csv> --dry-run
    python scripts/import_grading_photos.py join [--export <folder>]            # builds data/grading
    python scripts/import_grading_photos.py progress                            # the table only

CSV columns (UTF-8, header row), one row per photo:
    file          path of the photo inside <photo folder>
    material      EcoCycle material slug: plastic, paper, metal, glass, organic, e-waste, ...
    grade         A, B or C, chosen by the grader
    lot_id        your id for one lot (one bag, bale or batch). All its photos stay together.
    place_code    a short code for the place (no addresses), e.g. P1, P2, P3
    date          YYYY-MM-DD, the day the photo was taken
    grader_code   a short code for the person who graded (no names), e.g. G1
    second_grade  optional: a second person's grade for the same lot, for the agreement check
    permission    "yes" only if the place and the people in it agreed to the photo being used

What it does:
  * rejects rows with a missing or unreadable photo, an unknown material, a grade that is not A/B/C,
    a bad or future date, an empty lot/place/grader code, or permission other than "yes";
  * rejects exact and near duplicates (inside the import and against photos already imported);
  * strips EXIF and every other piece of metadata (GPS, phone model, time) by re-encoding the image;
  * warns about photos that show a person (possible faces) and about phone numbers in file names or
    in the CSV. Text INSIDE photos is not read (no OCR is installed): look through the photos yourself;
  * prints a table: photos, lots and places per material and grade, against the target
    (200 photos and 50 lots from at least 3 places per grade), and the graders' agreement.

Output: data/grading_own/<material>/<grade>/<lot group>_<n>.jpg and data/grading_own/labels.csv.
`join` combines data/grading_export (from `php artisan vision:export-grading-data`) and data/grading_own
into data/grading (what train_grader.py reads), recording each photo's source. It never trains.
"""

import argparse
import csv
import datetime as dt
import hashlib
import json
import re
import shutil
import sys
from collections import Counter, defaultdict
from pathlib import Path

from PIL import Image, ImageOps

try:
    import pillow_heif

    pillow_heif.register_heif_opener()
except ImportError:
    pass

sys.path.insert(0, str(Path(__file__).resolve().parent))
import taxonomy as T  # noqa: E402

ML = Path(__file__).resolve().parents[1]
import os  # noqa: E402

# Folders can be moved with environment variables (used by the self-test, which works in a temporary folder).
OWN = Path(os.environ.get("GRADING_OWN", ML / "data" / "grading_own"))
EXPORT = Path(os.environ.get("GRADING_EXPORT", ML / "data" / "grading_export"))
JOINED = Path(os.environ.get("GRADING_JOINED", ML / "data" / "grading"))
# Counts only, read by the admin "AI grading accuracy" page (backend private storage, outside git).
SUMMARY = Path(os.environ.get("GRADING_SUMMARY", ML.parent / "backend" / "storage" / "app" / "private" / "grading" / "own-progress.json"))
GRADES = ["A", "B", "C"]
TARGET = {"photos": 200, "lots": 50, "places": 3}  # per material and grade
COLUMNS = ["file", "material", "grade", "lot_id", "place_code", "date", "grader_code", "second_grade", "permission"]
OWN_LABELS = ["file", "material", "grade", "group", "suggestion_seen_before_choice", "source", "place", "grader", "second_grade", "date", "dhash"]
PHONE = re.compile(r"(?:\+?880[\s-]?|\b0)1[3-9]\d{2}[\s-]?\d{6}\b|\+?\d[\d\s-]{9,}\d")
MAX_SIDE = 1600
NEAR = 6  # dHash bits of 256: at or below this, two photos are treated as the same picture


def dhash(im: Image.Image, n: int = 16) -> int:
    g = im.convert("L").resize((n + 1, n))
    px = g.load()
    return int("".join("1" if px[x, y] > px[x + 1, y] else "0" for y in range(n) for x in range(n)), 2)


def lot_group(place: str, lot: str) -> str:
    """One id per lot: train_grader.py keeps a whole group in train, val or test, never in two."""
    return "lot" + hashlib.sha1(f"{place.strip().lower()}|{lot.strip().lower()}".encode()).hexdigest()[:12]


def read_own() -> list[dict]:
    f = OWN / "labels.csv"
    if not f.exists():
        return []
    with f.open(newline="", encoding="utf-8") as h:
        return list(csv.DictReader(h))


class PersonCheck:
    """Warns when a photo shows a person, using the COCO-trained YOLO weights already in ml/scripts."""

    def __init__(self):
        self.model, self.problem = None, ""
        weights = ML / "scripts" / "yolo11s.pt"
        if not weights.exists():
            self.problem = f"{weights} is missing"
            return
        try:
            from ultralytics import YOLO

            self.model = YOLO(str(weights))
        except Exception as e:  # e.g. not enough memory while a training run uses the GPU
            self.problem = f"{type(e).__name__}: {str(e)[:120]}"

    def people(self, path: Path) -> int | None:
        if not self.model:
            return None
        r = self.model.predict(str(path), classes=[0], conf=0.4, verbose=False)[0]
        return len(r.boxes)


def check_rows(folder: Path, rows: list[dict], known_hashes: dict[int, str]) -> tuple[list[dict], list[tuple[int, str]], list[str]]:
    ok, rejected, warnings = [], [], []
    today = dt.date.today()
    seen_md5, seen_dhash = {}, dict(known_hashes)
    for n, r in enumerate(rows, start=2):  # line 1 is the header
        r = {k: (r.get(k) or "").strip() for k in COLUMNS}
        problems = []
        if r["material"] not in T.CATEGORIES:
            problems.append(f"unknown material '{r['material']}' (use one of {', '.join(T.CATEGORIES)})")
        if r["grade"] not in GRADES:
            problems.append(f"grade '{r['grade']}' is not A, B or C")
        if r["second_grade"] and r["second_grade"] not in GRADES:
            problems.append(f"second_grade '{r['second_grade']}' is not A, B, C or empty")
        for k in ("lot_id", "place_code", "grader_code"):
            if not r[k]:
                problems.append(f"{k} is empty")
        if r["permission"].lower() != "yes":
            problems.append("permission is not 'yes'")
        try:
            if dt.date.fromisoformat(r["date"]) > today:
                problems.append("date is in the future")
        except ValueError:
            problems.append(f"date '{r['date']}' is not YYYY-MM-DD")
        for k in ("file", "lot_id", "place_code", "grader_code"):
            if PHONE.search(r[k]):
                warnings.append(f"line {n}: {k} looks like it contains a phone number: use a code instead")
        path = (folder / r["file"]).resolve()
        if not r["file"] or folder.resolve() not in path.parents or not path.is_file():
            problems.append(f"photo '{r['file']}' not found in the folder")
        elif not problems:
            try:
                raw = path.read_bytes()
                md5 = hashlib.md5(raw).hexdigest()
                with Image.open(path) as im:
                    im = ImageOps.exif_transpose(im).convert("RGB")
                    h = dhash(im)
                if md5 in seen_md5:
                    problems.append(f"same file as line {seen_md5[md5]}")
                else:
                    near = next((where for k, where in seen_dhash.items() if bin(k ^ h).count("1") <= NEAR), None)
                    if near:
                        problems.append(f"near duplicate of {near}")
                seen_md5.setdefault(md5, n)
                seen_dhash.setdefault(h, f"line {n}")
                r["_path"], r["_dhash"] = path, h
            except Exception as e:
                problems.append(f"photo cannot be opened ({type(e).__name__})")
        if problems:
            rejected.append((n, "; ".join(problems)))
        else:
            ok.append(r)
    return ok, rejected, warnings


def do_import(folder: Path, csv_path: Path, dry_run: bool) -> None:
    with csv_path.open(newline="", encoding="utf-8-sig") as h:
        reader = csv.DictReader(h)
        missing = [c for c in COLUMNS if c != "second_grade" and c not in (reader.fieldnames or [])]
        if missing:
            sys.exit(f"The CSV is missing column(s): {', '.join(missing)}. Expected: {', '.join(COLUMNS)}")
        rows = list(reader)
    existing = read_own()
    known = {int(r["dhash"]): f"already imported {r['file']}" for r in existing if r.get("dhash")}
    ok, rejected, warnings = check_rows(folder, rows, known)

    people = PersonCheck()
    if people.model is None:
        warnings.append(f"person check unavailable ({people.problem}): look for faces yourself, or run again later")
    for r in ok:
        found = people.people(r["_path"])
        if found:
            warnings.append(f"{r['file']}: {found} person(s) visible: blur or crop faces, or leave the photo out")
    warnings.append("text inside photos (phone numbers, names, labels) is NOT checked: no OCR is installed. Look through the photos.")

    print(f"\n{len(rows)} row(s): {len(ok)} accepted, {len(rejected)} rejected")
    for n, why in rejected:
        print(f"  REJECTED line {n}: {why}")
    for w in warnings:
        print(f"  WARNING {w}")
    if dry_run:
        print("\nDry run: nothing was copied.")
        progress(existing + [{"material": r["material"], "grade": r["grade"], "group": lot_group(r["place_code"], r["lot_id"]),
                              "place": r["place_code"], "grader": r["grader_code"], "second_grade": r["second_grade"], "source": "own"} for r in ok])
        return

    counter = Counter(Path(r["file"]).stem.rsplit("_", 1)[0] for r in existing)
    new_rows = []
    for r in ok:
        group = lot_group(r["place_code"], r["lot_id"])
        counter[group] += 1
        rel = f"{r['material']}/{r['grade']}/{group}_{counter[group]:03d}.jpg"
        dest = OWN / rel
        dest.parent.mkdir(parents=True, exist_ok=True)
        with Image.open(r["_path"]) as im:
            im = ImageOps.exif_transpose(im).convert("RGB")
            im.thumbnail((MAX_SIDE, MAX_SIDE))
            clean = Image.new("RGB", im.size)  # a fresh image: no EXIF, GPS, ICC or other metadata is carried over
            clean.paste(im)
            clean.save(dest, "JPEG", quality=92)
        new_rows.append({"file": rel, "material": r["material"], "grade": r["grade"], "group": group,
                         "suggestion_seen_before_choice": "no", "source": "own", "place": r["place_code"], "grader": r["grader_code"],
                         "second_grade": r["second_grade"], "date": r["date"], "dhash": str(r["_dhash"])})
    all_rows = existing + new_rows
    OWN.mkdir(parents=True, exist_ok=True)
    with (OWN / "labels.csv").open("w", newline="", encoding="utf-8") as h:
        w = csv.DictWriter(h, fieldnames=OWN_LABELS)
        w.writeheader()
        w.writerows({k: r.get(k, "") for k in OWN_LABELS} for r in all_rows)
    print(f"\nCopied {len(new_rows)} photo(s) to {OWN} (metadata removed).")
    write_summary(all_rows)
    progress(all_rows)


def write_summary(rows: list[dict]) -> None:
    """Photos, lots and places per material and grade of YOUR photos: no files, codes or names."""
    if not SUMMARY.parent.parent.exists():
        print(f"(admin page summary not written: {SUMMARY.parent.parent} does not exist)")
        return
    stats = defaultdict(lambda: {"photos": 0, "lots": set(), "places": set()})
    for r in rows:
        s = stats[(r["material"], r["grade"])]
        s["photos"] += 1
        s["lots"].add(r.get("group", ""))
        s["places"].add(r.get("place", ""))
    materials = defaultdict(dict)
    for (m, g), s in stats.items():
        materials[m][g] = {"photos": s["photos"], "lots": len(s["lots"]), "places": len(s["places"] - {""})}
    SUMMARY.parent.mkdir(parents=True, exist_ok=True)
    SUMMARY.write_text(json.dumps({"updated_at": dt.datetime.now().astimezone().isoformat(timespec="seconds"), "materials": materials}, indent=2))
    print(f"Progress summary for the admin page: {SUMMARY}")


def agreement(rows: list[dict]) -> None:
    pairs = defaultdict(list)
    for r in rows:
        if r.get("second_grade") in GRADES:
            pairs[r["material"]].append((r["grade"], r["second_grade"]))
    print("\nGrader agreement (rows with a second grade):")
    if not pairs:
        print("  none yet: add a second person's grade (second_grade) for some lots to measure it")
        return
    for m, p in sorted(pairs.items()):
        n = len(p)
        po = sum(a == b for a, b in p) / n
        ca, cb = Counter(a for a, _ in p), Counter(b for _, b in p)
        pe = sum(ca[g] * cb[g] for g in GRADES) / (n * n)
        kappa = (po - pe) / (1 - pe) if pe < 1 else 1.0
        ac = sum({a, b} == {"A", "C"} for a, b in p)
        print(f"  {m:14s} {n:4d} pairs  agree {po:.0%}  Cohen's kappa {kappa:.2f}  A-vs-C disagreements {ac}")


def progress(rows: list[dict]) -> None:
    stats = defaultdict(lambda: {"photos": 0, "lots": set(), "places": set(), "sources": Counter()})
    for r in rows:
        s = stats[(r["material"], r["grade"])]
        s["photos"] += 1
        s["lots"].add(r.get("group", ""))
        if r.get("place"):
            s["places"].add(r["place"])
        s["sources"][r.get("source", "?")] += 1
    print(f"\nProgress against the target (per material and grade: {TARGET['photos']} photos, {TARGET['lots']} lots, {TARGET['places']}+ places):")
    print(f"  {'material':14s} {'grade':5s} {'photos':>7s} {'lots':>5s} {'places':>6s}  status / missing")
    materials = sorted({m for m, _ in stats}) or ["(none yet)"]
    ready = []
    for m in materials:
        full = True
        for g in GRADES:
            s = stats.get((m, g), {"photos": 0, "lots": set(), "places": set(), "sources": Counter()})
            miss = [f"{TARGET['photos'] - s['photos']} photos" if s["photos"] < TARGET["photos"] else "",
                    f"{TARGET['lots'] - len(s['lots'])} lots" if len(s["lots"]) < TARGET["lots"] else "",
                    f"{TARGET['places'] - len(s['places'])} places" if len(s["places"]) < TARGET["places"] else ""]
            miss = [x for x in miss if x]
            full &= not miss
            print(f"  {m:14s} {g:5s} {s['photos']:7d} {len(s['lots']):5d} {len(s['places']):6d}  {'ready' if not miss else 'needs ' + ', '.join(miss)}")
        if full and m != "(none yet)":
            ready.append(m)
    print("  materials ready to train:", ", ".join(ready) if ready else "none")
    agreement(rows)


def do_join(export: Path) -> None:
    """data/grading = center photos exported from EcoCycle + your own photos, each with its source."""
    rows = []
    if (export / "labels.csv").exists():
        with (export / "labels.csv").open(newline="", encoding="utf-8") as h:
            for r in csv.DictReader(h):
                if r.get("grade") not in GRADES or not (export / r["file"]).is_file():
                    continue
                rows.append({**r, "source": "ecocycle-center", "place": r.get("place", ""), "file": f"center/{r['file']}", "_from": export / r["file"]})
    else:
        print(f"No export at {export} (run `php artisan vision:export-grading-data` and copy storage/app/private/grading-export there).")
    for r in read_own():
        rows.append({**r, "file": f"own/{r['file']}", "_from": OWN / r["file"]})
    if JOINED.exists():
        shutil.rmtree(JOINED)
    for r in rows:
        dest = JOINED / r["file"]
        dest.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(r["_from"], dest)
    cols = ["file", "material", "grade", "group", "suggestion_seen_before_choice", "source", "place"]
    JOINED.mkdir(parents=True, exist_ok=True)
    with (JOINED / "labels.csv").open("w", newline="", encoding="utf-8") as h:
        w = csv.DictWriter(h, fieldnames=cols)
        w.writeheader()
        w.writerows({k: r.get(k, "") for k in cols} for r in rows)
    by_source = Counter(r["source"] for r in rows)
    (JOINED / "sources.json").write_text(json.dumps({"photos": len(rows), "by_source": by_source}, indent=2))
    print(f"Joined {len(rows)} photo(s) into {JOINED}: {dict(by_source)}. Nothing was trained.")
    progress(rows)


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest="cmd", required=True)
    i = sub.add_parser("import")
    i.add_argument("folder", type=Path)
    i.add_argument("csv", type=Path)
    i.add_argument("--dry-run", action="store_true")
    j = sub.add_parser("join")
    j.add_argument("--export", type=Path, default=EXPORT)
    sub.add_parser("progress")
    a = ap.parse_args()
    if a.cmd == "import":
        do_import(a.folder, a.csv, a.dry_run)
    elif a.cmd == "join":
        do_join(a.export)
    else:
        write_summary(read_own())
        progress(read_own())


if __name__ == "__main__":
    main()

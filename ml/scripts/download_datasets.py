"""Downloads the public waste datasets used to train EcoCycle's models into ml/data/raw/.

Every source is openly licensed (CC BY 4.0 or MIT); see DATASETS.md (repository root) for attribution.
Safe to re-run: finished files are skipped, so an interrupted download just resumes.
Only images and annotation files are fetched; nothing downloaded is ever executed.

    python scripts/download_datasets.py            # everything
    python scripts/download_datasets.py taco codd  # selected sources
"""

import json
import sys
import time
import zipfile
from pathlib import Path

import requests

ROOT = Path(__file__).resolve().parents[1] / "data" / "raw"
MENDELEY = "https://data.mendeley.com/public-api/datasets"
SESSION = requests.Session()
SESSION.headers["User-Agent"] = "EcoCycle-dataset-downloader/1.0"

# name: (mendeley id, version, folders to fetch or None for root files)
MENDELEY_SETS = {
    "codd": ("wds85kt64j", 3, {"training", "validation", "testing"}),
    "bdwaste": ("96g5pgfnfw", 1, {"Digestive", "Indigestive"}),
    "bwisd": ("9s7tbyg9h2", 1, None),
    "dhaka": ("d4vsy9c9wk", 2, {"Glass", "Leather", "Organic", "Paper", "Plastic"}),
    "bd_ewaste": ("77383kmdnw", 1, None),
    "bd_food": ("w68f9w6jmm", 1, None),
    # Cox's Bazar sea-beach plastic: phone + DSLR photos, COCO boxes, own train/valid/test (CC BY 4.0).
    "coxs_bazar": ("bdzg4tjy63", 3, None),
    # E-Tadweer Image Dataset v2: 14,055 recycling photos, 23 classes (CC BY 4.0). 5.3 GB.
    "etid": ("bndsgcspbx", 2, None),
}


def fetch(url: str, dest: Path, size: int | None = None) -> None:
    if dest.exists() and (size is None or dest.stat().st_size == size):
        return
    dest.parent.mkdir(parents=True, exist_ok=True)
    tmp = dest.with_suffix(dest.suffix + ".part")
    for attempt in range(5):
        try:
            with SESSION.get(url, stream=True, timeout=60) as r:
                r.raise_for_status()
                with open(tmp, "wb") as f:
                    for chunk in r.iter_content(1 << 20):
                        f.write(chunk)
            tmp.replace(dest)
            return
        except Exception as e:  # network hiccups: retry with backoff
            print(f"    retry {attempt + 1} for {dest.name}: {e}")
            time.sleep(3 * (attempt + 1))
    raise RuntimeError(f"failed: {url}")


def unzip(path: Path) -> None:
    marker = path.with_suffix(".unzipped")
    if marker.exists():
        return
    out = path.with_suffix("")
    with zipfile.ZipFile(path) as z:
        for member in z.infolist():
            target = (out / member.filename).resolve()
            if not str(target).startswith(str(out.resolve())):  # no path traversal
                continue
            z.extract(member, out)
    marker.touch()


def mendeley(name: str) -> None:
    ds, version, wanted = MENDELEY_SETS[name]
    base = ROOT / name
    folders = [{"id": "root", "name": ""}]
    if wanted:
        all_folders = SESSION.get(f"{MENDELEY}/{ds}/folders/{version}", timeout=60).json()
        folders = [f for f in all_folders if f["name"].strip() in wanted]
    for folder in folders:
        files = SESSION.get(f"{MENDELEY}/{ds}/files", params={"folder_id": folder["id"], "version": version}, timeout=60).json()
        print(f"  {name}/{folder['name'] or '.'}: {len(files)} files")
        for f in files:
            dest = base / folder["name"].strip() / f["filename"].strip()
            fetch(f["content_details"]["download_url"], dest, f.get("size"))
            if dest.suffix.lower() == ".zip":
                unzip(dest)


def trashnet() -> None:
    dest = ROOT / "trashnet" / "dataset-resized.zip"
    fetch("https://huggingface.co/datasets/garythung/trashnet/resolve/main/dataset-resized.zip", dest)
    unzip(dest)


def taco() -> None:
    base = ROOT / "taco"
    ann = base / "annotations.json"
    fetch("https://raw.githubusercontent.com/pedropro/TACO/master/data/annotations.json", ann)
    data = json.loads(ann.read_text(encoding="utf-8"))
    images = data["images"]
    print(f"  taco: {len(images)} images from Flickr")
    for i, img in enumerate(images):
        # The 640 px copy is enough for training; boxes are rescaled in prepare_detection.py.
        url = img.get("flickr_640_url") or img.get("flickr_url")
        if not url:
            continue
        try:
            fetch(url, base / "images" / img["file_name"])
        except RuntimeError as e:
            print("   ", e)
        if i % 200 == 0:
            print(f"    {i}/{len(images)}")


def realwaste() -> None:
    """RealWaste (UCI 908, CC BY 4.0): 4,752 landfill photos in 9 material folders."""
    dest = ROOT / "realwaste" / "realwaste.zip"
    fetch("https://archive.ics.uci.edu/static/public/908/realwaste.zip", dest)
    unzip(dest)
    # The UCI zip wraps a second zip of the images.
    for inner in (dest.with_suffix("")).rglob("*.zip"):
        unzip(inner)


def plitter() -> None:
    """pLitterStreet (Zenodo 8288500, CC BY 4.0): 13,000+ street plastic litter photos, COCO boxes. 13.7 GB."""
    base = ROOT / "plitter"
    for name in ("annotations.zip", "images.zip"):
        dest = base / name
        fetch(f"https://zenodo.org/records/8288500/files/{name}?download=1", dest)
        unzip(dest)


SOURCES = {"trashnet": trashnet, "taco": taco, "realwaste": realwaste, "plitter": plitter, **{n: (lambda n=n: mendeley(n)) for n in MENDELEY_SETS}}

if __name__ == "__main__":
    for name in sys.argv[1:] or SOURCES:
        print(f"== {name}")
        SOURCES[name]()
    print("done")

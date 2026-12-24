"""How often is a classifier confident but wrong? (Step 18 follow-up)

At or above the confidence EcoCycle uses (services.vision.confident_threshold, 0.85) the app names a category;
below it the AI says "not sure". This counts, on one test folder, for each model: confident answers, confident
and wrong, and which confusions they are. Measures only; nothing is trained or changed.

    python scripts/check_confident_errors.py --old backup/pre-step19-20261224/models/waste_classifier.onnx \
        --new models/waste_classifier.onnx --test data/cls/test --limit 0.85
"""

import argparse
import json
from collections import Counter
from pathlib import Path

import numpy as np
import onnxruntime as ort
from PIL import Image

ML = Path(__file__).resolve().parents[1]


def probs(onnx: Path, files):
    meta = json.loads(onnx.with_suffix(".json").read_text())
    size, resize = meta["image_size"], meta["resize"]
    mean, std = np.array(meta["mean"], np.float32), np.array(meta["std"], np.float32)
    opts = ort.SessionOptions()
    opts.intra_op_num_threads = 4
    s = ort.InferenceSession(str(onnx), opts, providers=["CPUExecutionProvider"])
    out = []
    for i in range(0, len(files), 64):
        batch = []
        for p in files[i:i + 64]:
            im = Image.open(p).convert("RGB")
            k = resize / min(im.size)
            im = im.resize((max(size, round(im.width * k)), max(size, round(im.height * k))), Image.BILINEAR)
            l, t = (im.width - size) // 2, (im.height - size) // 2
            batch.append(((np.asarray(im.crop((l, t, l + size, t + size)), np.float32) / 255 - mean) / std).transpose(2, 0, 1))
        z = s.run(None, {"image": np.stack(batch)})[0]
        e = np.exp(z - z.max(1, keepdims=True))
        out.append(e / e.sum(1, keepdims=True))
    return meta["classes"], np.concatenate(out)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--old", default="backup/pre-step19-20261224/models/waste_classifier.onnx")
    ap.add_argument("--new", default="models/waste_classifier.onnx")
    ap.add_argument("--test", default="data/cls/test")
    ap.add_argument("--limit", type=float, default=0.85)
    a = ap.parse_args()
    report = {"test": a.test, "limit": a.limit}
    for name, path in (("old", a.old), ("new", a.new)):
        classes, _ = probs(ML / path, [])  if False else (json.loads((ML / path).with_suffix(".json").read_text())["classes"], None)
        files = sorted(p for p in (ML / a.test).glob("*/*.jpg") if p.parent.name in classes)
        truth = np.array([classes.index(p.parent.name) for p in files])
        classes, P = probs(ML / path, files)
        pred, conf = P.argmax(1), P.max(1)
        sure = conf >= a.limit
        wrong = sure & (pred != truth)
        report[name] = {
            "photos": int(len(files)), "confident": int(sure.sum()), "confident_share": round(float(sure.mean()), 4),
            "confident_and_wrong": int(wrong.sum()), "confident_wrong_of_all": round(float(wrong.mean()), 4),
            "wrong_among_confident": round(float(wrong.sum() / max(1, sure.sum())), 4),
            "not_sure": int((~sure).sum()),
            "top_confident_mistakes": {f"{classes[t]} -> {classes[p]}": n for (t, p), n in Counter(zip(truth[wrong].tolist(), pred[wrong].tolist())).most_common(8)},
        }
    print(json.dumps(report, indent=2))
    (ML / "candidates" / "step19" / "confident_errors.json").write_text(json.dumps(report, indent=2))


if __name__ == "__main__":
    main()

"""EcoCycle vision service: analyses a waste photo with the trained models.

POST /analyze   multipart "image" -> category suggestion + detected items
GET  /health    which models are loaded

Runs on CPU with onnxruntime. Only reachable inside the Docker network; every
request must carry the shared secret in the X-Vision-Token header.
"""

import io
import json
import os
import secrets
from pathlib import Path

import numpy as np
import onnxruntime as ort
from fastapi import FastAPI, File, Header, HTTPException, UploadFile
from PIL import Image, ImageOps

MODELS = Path(os.environ.get("MODELS_DIR", "/models"))
TOKEN = os.environ.get("VISION_TOKEN", "")
MAX_BYTES = 10 * 1024 * 1024
DET_CONF = float(os.environ.get("DETECTOR_CONFIDENCE", "0.30"))
DET_IOU = 0.5
MAX_DETECTIONS = 50

app = FastAPI(title="EcoCycle vision", docs_url=None, redoc_url=None, openapi_url=None)


def load(name: str):
    onnx, meta = MODELS / f"{name}.onnx", MODELS / f"{name}.json"
    if not onnx.exists() or not meta.exists():
        return None, None
    session = ort.InferenceSession(str(onnx), providers=["CPUExecutionProvider"])
    return session, json.loads(meta.read_text())


classifier, cls_meta = load("waste_classifier")
detector, det_meta = load("waste_detector")


def check_token(token: str | None) -> None:
    if not TOKEN or not token or not secrets.compare_digest(token, TOKEN):
        raise HTTPException(status_code=401, detail="invalid token")


@app.get("/health")
def health():
    return {
        "status": "ok",
        "classifier": bool(classifier),
        "detector": bool(detector),
        "classifier_version": cls_meta and cls_meta.get("model"),
        "detector_items": det_meta and len(det_meta.get("items", [])),
    }


def classify(img: Image.Image) -> dict:
    m = cls_meta
    size, resize = m["image_size"], m["resize"]
    w, h = img.size
    scale = resize / min(w, h)
    im = img.resize((max(size, round(w * scale)), max(size, round(h * scale))), Image.BILINEAR)
    left, top = (im.width - size) // 2, (im.height - size) // 2
    im = im.crop((left, top, left + size, top + size))
    x = (np.asarray(im, dtype=np.float32) / 255.0 - np.array(m["mean"], np.float32)) / np.array(m["std"], np.float32)
    logits = classifier.run(None, {"image": x.transpose(2, 0, 1)[None]})[0][0]
    probs = np.exp(logits - logits.max())
    probs /= probs.sum()
    order = np.argsort(-probs)
    return {
        "category": m["classes"][int(order[0])],
        "confidence": round(float(probs[order[0]]), 4),
        "top": [{"category": m["classes"][int(i)], "confidence": round(float(probs[i]), 4)} for i in order[:3]],
    }


def nms(boxes: np.ndarray, scores: np.ndarray, iou: float) -> list[int]:
    keep, order = [], scores.argsort()[::-1]
    while order.size:
        i = order[0]
        keep.append(int(i))
        xx1 = np.maximum(boxes[i, 0], boxes[order[1:], 0])
        yy1 = np.maximum(boxes[i, 1], boxes[order[1:], 1])
        xx2 = np.minimum(boxes[i, 2], boxes[order[1:], 2])
        yy2 = np.minimum(boxes[i, 3], boxes[order[1:], 3])
        inter = np.clip(xx2 - xx1, 0, None) * np.clip(yy2 - yy1, 0, None)
        area = lambda b: (b[..., 2] - b[..., 0]) * (b[..., 3] - b[..., 1])
        overlap = inter / (area(boxes[i]) + area(boxes[order[1:]]) - inter + 1e-9)
        order = order[1:][overlap < iou]
    return keep


def detect(img: Image.Image) -> list[dict]:
    m = det_meta
    size = m["imgsz"]
    w, h = img.size
    r = size / max(w, h)
    nw, nh = round(w * r), round(h * r)
    canvas = Image.new("RGB", (size, size), (114, 114, 114))  # letterbox, as in YOLO training
    px, py = (size - nw) // 2, (size - nh) // 2
    canvas.paste(img.resize((nw, nh), Image.BILINEAR), (px, py))
    x = (np.asarray(canvas, dtype=np.float32) / 255.0).transpose(2, 0, 1)[None]
    out = detector.run(None, {detector.get_inputs()[0].name: x})[0][0]  # (4 + classes, anchors)
    out = out.T
    scores_all = out[:, 4:]
    cls = scores_all.argmax(1)
    scores = scores_all[np.arange(len(cls)), cls]
    mask = scores >= DET_CONF
    if not mask.any():
        return []
    b, scores, cls = out[mask, :4], scores[mask], cls[mask]
    xyxy = np.stack([b[:, 0] - b[:, 2] / 2, b[:, 1] - b[:, 3] / 2, b[:, 0] + b[:, 2] / 2, b[:, 1] + b[:, 3] / 2], 1)
    results = []
    for c in np.unique(cls):  # per-class NMS
        idx = np.where(cls == c)[0]
        for k in nms(xyxy[idx], scores[idx], DET_IOU):
            i = idx[k]
            x1, y1, x2, y2 = (xyxy[i] - [px, py, px, py]) / r
            item = m["items"][int(c)]
            results.append({
                "item": item,
                "category": m["item_category"][item],
                "confidence": round(float(scores[i]), 4),
                # normalised 0..1 so the frontend can draw on any display size
                "box": [round(float(np.clip(v, 0, lim)) / lim, 4) for v, lim in ((x1, w), (y1, h), (x2, w), (y2, h))],
            })
    results.sort(key=lambda d: -d["confidence"])
    return results[:MAX_DETECTIONS]


@app.post("/analyze")
async def analyze(image: UploadFile = File(...), x_vision_token: str | None = Header(default=None)):
    check_token(x_vision_token)
    if not classifier and not detector:
        raise HTTPException(status_code=503, detail="no models loaded")
    data = await image.read(MAX_BYTES + 1)
    if len(data) > MAX_BYTES:
        raise HTTPException(status_code=413, detail="image too large")
    try:
        img = ImageOps.exif_transpose(Image.open(io.BytesIO(data))).convert("RGB")
    except Exception:
        raise HTTPException(status_code=422, detail="not a readable image")

    result = {"width": img.width, "height": img.height}
    if classifier:
        result["classification"] = classify(img)
        result["classifier_model"] = cls_meta.get("model")
    if detector:
        result["detections"] = detect(img)
        result["detector_model"] = "yolo"
    return result

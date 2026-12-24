"""Tests for the vision service's optional grader (STEP 18). No training, no downloads.

A tiny 3-class ONNX model is built in a temporary folder (never in ml/models) so the
/grade endpoint can be checked with and without a grader:

    cd ml && .venv/Scripts/python -m unittest service/test_app.py -v
"""

import importlib
import io
import json
import os
import sys
import tempfile
import unittest
from pathlib import Path

import numpy as np
import onnx
from onnx import TensorProto, helper
from PIL import Image

SERVICE = Path(__file__).resolve().parent
TOKEN = "test-token"


def tiny_grader(folder: Path, materials=("plastic",)) -> None:
    """GlobalAveragePool -> Flatten -> MatMul(identity) + bias: always prefers grade A."""
    x = helper.make_tensor_value_info("image", TensorProto.FLOAT, [None, 3, 8, 8])
    y = helper.make_tensor_value_info("logits", TensorProto.FLOAT, [None, 3])
    w = helper.make_tensor("w", TensorProto.FLOAT, [3, 3], np.eye(3, dtype=np.float32).flatten().tolist())
    b = helper.make_tensor("b", TensorProto.FLOAT, [3], [4.0, 0.0, 0.0])
    nodes = [
        helper.make_node("GlobalAveragePool", ["image"], ["p"]),
        helper.make_node("Flatten", ["p"], ["f"]),
        helper.make_node("MatMul", ["f", "w"], ["m"]),
        helper.make_node("Add", ["m", "b"], ["logits"]),
    ]
    model = helper.make_model(helper.make_graph(nodes, "tiny_grader", [x], [y], [w, b]), opset_imports=[helper.make_opsetid("", 17)])
    model.ir_version = 8
    onnx.save(model, folder / "waste_grader.onnx")
    (folder / "waste_grader.json").write_text(json.dumps({
        "classes": ["A", "B", "C"], "materials": list(materials), "image_size": 8, "resize": 9,
        "mean": [0.5, 0.5, 0.5], "std": [0.5, 0.5, 0.5], "version": "tiny-test-grader",
    }))


def load_app(models: Path):
    os.environ["MODELS_DIR"] = str(models)
    os.environ["VISION_TOKEN"] = TOKEN
    sys.path.insert(0, str(SERVICE))
    sys.modules.pop("app", None)
    module = importlib.import_module("app")
    from fastapi.testclient import TestClient

    return TestClient(module.app)


def photo() -> bytes:
    buf = io.BytesIO()
    Image.new("RGB", (40, 30), (120, 160, 90)).save(buf, format="JPEG")
    return buf.getvalue()


class GraderTests(unittest.TestCase):
    def test_starts_and_answers_without_a_grader(self):
        with tempfile.TemporaryDirectory() as d:
            client = load_app(Path(d))
            health = client.get("/health").json()
            self.assertEqual(health["status"], "ok")
            self.assertFalse(health["grader"])
            r = client.post("/grade", headers={"X-Vision-Token": TOKEN}, files={"image": ("a.jpg", photo(), "image/jpeg")}, data={"material": "plastic"})
            self.assertEqual(r.status_code, 200)
            self.assertIsNone(r.json()["grade"])
            self.assertIn("no grading model", r.json()["reason"])

    def test_grades_a_supported_material_with_a_grader(self):
        with tempfile.TemporaryDirectory() as d:
            tiny_grader(Path(d))
            client = load_app(Path(d))
            health = client.get("/health").json()
            self.assertTrue(health["grader"])
            self.assertEqual(health["grader_version"], "tiny-test-grader")
            self.assertEqual(health["grader_materials"], ["plastic"])
            r = client.post("/grade", headers={"X-Vision-Token": TOKEN}, files={"image": ("a.jpg", photo(), "image/jpeg")}, data={"material": "plastic"}).json()
            self.assertEqual(r["grade"], "A")
            self.assertAlmostEqual(sum(r["probabilities"].values()), 1.0, places=3)
            self.assertNotIn("rejected", r["probabilities"])

    def test_unsupported_material_token_and_bad_images(self):
        with tempfile.TemporaryDirectory() as d:
            tiny_grader(Path(d))
            client = load_app(Path(d))
            r = client.post("/grade", headers={"X-Vision-Token": TOKEN}, files={"image": ("a.jpg", photo(), "image/jpeg")}, data={"material": "glass"}).json()
            self.assertIsNone(r["grade"])
            self.assertIn("not trained for glass", r["reason"])
            self.assertEqual(client.post("/grade", files={"image": ("a.jpg", photo(), "image/jpeg")}, data={"material": "plastic"}).status_code, 401)
            bad = client.post("/grade", headers={"X-Vision-Token": TOKEN}, files={"image": ("a.jpg", b"not an image", "image/jpeg")}, data={"material": "plastic"})
            self.assertEqual(bad.status_code, 422)

    def test_a_broken_grader_file_does_not_stop_the_service(self):
        with tempfile.TemporaryDirectory() as d:
            (Path(d) / "waste_grader.onnx").write_bytes(b"broken")
            (Path(d) / "waste_grader.json").write_text("{}")
            client = load_app(Path(d))
            self.assertFalse(client.get("/health").json()["grader"])


if __name__ == "__main__":
    unittest.main()

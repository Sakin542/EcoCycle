# EcoCycle waste vision models

Two models trained on public waste photos (mostly from Bangladesh), used by the EcoCycle
vision service to suggest a category and spot items in waste report photos.

| Model | Task | Architecture | Output |
| --- | --- | --- | --- |
| `models/waste_classifier.onnx` | What kind of waste is this photo? | EfficientNet-B0, ImageNet-pretrained, fine-tuned | one of 9 categories + confidence |
| `models/waste_detector.onnx` | Which items are in it, and where? | YOLO11-small, COCO-pretrained, fine-tuned | boxes for 16 item classes, each mapped to a category |

Results and how they were measured: see **Results** below and `runs/` after training.

## Layout

```text
ml/
├── scripts/
│   ├── download_datasets.py      fetch the public datasets into data/raw/ (resumable)
│   ├── taxonomy.py               EcoCycle categories/items + every dataset's label mapping
│   ├── sources.py                readers for each dataset format (folders, COCO, YOLO, VOC)
│   ├── prepare_classification.py build data/cls/{train,val,test}/<category>/
│   ├── prepare_detection.py      build data/det/ in YOLO format
│   ├── train_classifier.py       train + evaluate + export the classifier
│   └── train_detector.py         train + evaluate + export the detector
├── service/                      FastAPI + onnxruntime service (Docker: ecocycle-vision)
├── models/                       exported ONNX models + metadata (used by the service)
├── DATASETS.md                   sources, licences, credits
├── data/   (git-ignored)         raw downloads and prepared datasets
└── runs/   (git-ignored)         training logs, plots, checkpoints
```

## Train it yourself

Requires an NVIDIA GPU (developed on an RTX 5060 Ti, 8 GB) and ~20 GB of disk.

```bash
cd ml
python -m venv .venv
.venv/Scripts/python -m pip install torch torchvision --index-url https://download.pytorch.org/whl/cu128
.venv/Scripts/python -m pip install timm ultralytics onnx onnxruntime scikit-learn matplotlib pandas pyyaml tqdm requests pillow-heif defusedxml

.venv/Scripts/python scripts/download_datasets.py       # ~13 GB, resumable
cd scripts
../.venv/Scripts/python prepare_classification.py
../.venv/Scripts/python prepare_detection.py
../.venv/Scripts/python train_classifier.py --workers 2   # ~15 min (more workers can exhaust RAM on 16 GB machines)
PIN_MEMORY=False ../.venv/Scripts/python train_detector.py --workers 3   # ~1 h
```

Then `docker compose restart vision` and, optionally,
`docker exec ecocycle-backend php artisan vision:analyze --all`.

### How the training works

**Classifier.** Transfer learning: the ImageNet-pretrained network already recognises shapes
and textures, so only its last layer is replaced with a 9-way output. Phase 1 trains just that
layer; phase 2 fine-tunes the whole network at a low learning rate with a one-cycle schedule.
Photos are randomly cropped, flipped, rotated and colour-shifted so the model copes with phone
photos in any light. A weighted sampler shows every category equally often, so small
categories (hazardous, e-waste, general waste) aren't ignored. The checkpoint with the best
validation macro-F1 is kept and evaluated once on the untouched test split.

**Detector.** YOLO11-small, pretrained on COCO, fine-tuned on boxes from four datasets merged
into 16 EcoCycle item classes, with mosaic augmentation, a cosine learning rate and early
stopping. Evaluated with mAP on the test split.

**Splits.** Datasets that ship their own train/validation/test split keep it (several contain
augmented copies, and mixing those across splits would inflate the scores). The rest are
split 70/15/15 by a hash of the file path, so re-running gives the same split. Each
(source, category, split) is capped so one large dataset can't dominate.

## Results

Measured once on test photos the models never saw during training (December 2026,
RTX 5060 Ti). Full numbers in `results/`.

### Classifier (EfficientNet-B0, 224 px)

- **Test accuracy 85.9%**, macro-F1 **0.879** on 3233 photos.
- Trained on 15840 photos; best epoch 25 of 25 fine-tuning epochs; 14.6 min.
- Confusion matrix: `results/classifier_confusion_matrix.png`.

| Category | Precision | Recall | F1 | Test photos |
| --- | --- | --- | --- | --- |
| construction | 0.82 | 0.92 | 0.87 | 600 |
| e-waste | 0.97 | 1.00 | 0.99 | 111 |
| general-waste | 0.88 | 0.43 | 0.58 | 349 |
| glass | 0.96 | 0.95 | 0.95 | 291 |
| hazardous | 0.98 | 0.99 | 0.98 | 91 |
| metal | 0.76 | 0.91 | 0.83 | 260 |
| organic | 0.99 | 0.99 | 0.99 | 298 |
| paper | 0.95 | 0.93 | 0.94 | 530 |
| plastic | 0.75 | 0.81 | 0.78 | 703 |

General waste is the weak spot: it is a mixed "everything else" class, and the model often
files it as plastic or metal. Confidence rarely exceeds ~93% because training used label
smoothing (it keeps the model from being over-confident).

### Detector (YOLO11-small, 640 px)

- **mAP@50 0.788**, mAP@50-95 **0.698**, precision 0.783, recall 0.771.
- 60 epochs, about 1 hour. Confusion matrix: `results/detector_confusion_matrix.svg`; sample predictions: `results/detector_sample_predictions.jpg`.

| Item | mAP@50-95 |
| --- | --- |
| plastic_bottle | 0.29 |
| plastic_bag | 0.65 |
| plastic_other | 0.58 |
| metal | 0.69 |
| glass | 0.81 |
| paper | 0.81 |
| organic | 0.15 |
| battery | 0.73 |
| medical_waste | 0.83 |
| light_bulb | 0.88 |
| electronics | 0.84 |
| circuit_board | 0.90 |
| rubble | 0.97 |
| wood | 0.85 |
| construction_other | 0.81 |
| general_trash | 0.38 |

Strong on hazardous and electronic items (batteries, medical waste, light bulbs, circuit
boards, devices) and on construction debris. Weak on plastic bottles, organic waste and general
trash, which have few or inconsistent boxes in the source data.

A first detector run scored mAP@50 0.694 with wood at 0.0: CODD's own split put every wood
box in validation/test and none in training. CODD is now re-split by hash (it has no
augmented copies), which fixed wood (0.85) and lifted overall mAP@50 to 0.788.

## Limitations

- Mixed piles are hard: the classifier gives one answer per photo. The detector helps by
  listing items, but only for its 16 item classes.
- Hazardous and e-waste have far fewer training photos than plastic or paper; expect lower
  accuracy there. Medicines, paint and chemicals are barely represented.
- Most construction photos come from one recycling plant in Cyprus (CODD); street rubble in
  Bangladesh looks different.
- Models suggest; staff decide. Never act on a prediction without checking the photo.

## Improving it

- `php artisan vision:export-training-data` exports photos staff have confirmed; copy them to
  `data/raw/ecocycle/<category>/`, add a reader in `sources.py`, and retrain. Real EcoCycle
  photos are the best way to improve accuracy on local waste.
- Add the Kaggle *Garbage Classification (12 classes)* set (needs your Kaggle account).

## Licences

Training data: see `DATASETS.md`. The detector uses Ultralytics YOLO, which is **AGPL-3.0**:
fine for study and open-source projects; a closed-source commercial deployment needs an
Ultralytics licence or another detector. The classifier uses `timm` (Apache-2.0) and PyTorch.

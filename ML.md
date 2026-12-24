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
│   ├── train_classifier.py       train + evaluate + export the classifier (--data, --out)
│   ├── train_detector.py         train + evaluate + export the detector (--data, --out)
│   ├── compare_models.py         live model vs candidate on the same test photos
│   ├── clean_overlap.py          removes photos that would make that comparison unfair
│   ├── watch_training.py         live progress of a training run
│   ├── train_grader.py           optional A/B/C grader from people-graded photos
│   └── import_grading_photos.py  your own graded photos: checks, EXIF removal, join, progress
├── service/                      FastAPI + onnxruntime service (Docker: ecocycle-vision)
├── models/                       exported ONNX models + metadata (used by the service)
├── candidates/ (git-ignored)     new models waiting for the owner's decision
├── backup/     (git-ignored)     copies of models, results and test sets before a change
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

### Step 18 follow-up results (December 2026, measured with `compare_models.py`, ONNX on CPU)

| Model | Test set | Live before | Candidate | Status |
| --- | --- | --- | --- | --- |
| Detector (YOLO11s) mAP@50 | old test (1,364 photos) | 0.782 | 0.793 | **installed** (owner's yes); old one in `backup/pre-step19-20261224/` |
| Detector mAP@50 | new test (1,723, + Cox's Bazar) | 0.724 | 0.809 | |
| Classifier (EfficientNet-B0) macro F1 | old test (3,233) | 0.879 | 0.934 | **installed** (owner's yes); old one in `backup/pre-step19-20261224/` |
| Classifier macro F1 | new test (4,267, + RealWaste, ETID-v2) | 0.720 | 0.946 | |

Classifier, confident but wrong on the old test set at the app's limit 0.85 (`scripts/check_confident_errors.py`):
old 46 of 3,233 photos (2.1 % of its confident answers), new 21 (0.9 %); the most common is still
general waste called plastic (17 → 6).

Detector, plastic_bottle on the old test set: mAP@50 0.465 → 0.420; at the confidence EcoCycle uses (0.30) the
old detector found 26 and the new one 25 of 68 bottles (see Limitations).

### Tried and rejected: detector with pLitterStreet (December 2026)

Candidate `candidates/step19b`: the installed detector's data (`det_v2`) plus 1,314 clean pLitterStreet street
photos (`det_v3`), YOLO11s, 60 epochs. Same photos, ONNX on CPU, mAP@50; bottles at confidence 0.30 with
`check_item_detections.py`. **Rejected** (owner's decision): it is worse on every check, bottles included.
The installed detector is unchanged.

| Check | Installed detector | pLitterStreet candidate |
| --- | --- | --- |
| Old test set (1,364 photos), mAP@50 | **0.793** | 0.781 |
| … plastic bottle | **0.420** | 0.322 |
| Newer test set (1,723 photos), mAP@50 | **0.809** | 0.798 |
| … plastic bottle | **0.535** | 0.467 |
| Test set with pLitterStreet (1,851 photos), mAP@50 | **0.795** | 0.793 |
| Bottles found (of 68, old test set) | **25** | 19 |
| Bottles missed | **43** | 49 |
| Wrong boxes called "bottle" | **18** | 20 |

It was slightly better only on plastic bags and general trash. No pLitterStreet test photo was an exact or
near copy of a training photo.

### Improving the models safely (Step 18 follow-up)

New data never replaces a model directly:

1. Back up `models/`, `results/` and the prepared test sets (`backup/<name>/`).
2. Build new datasets next to the old ones: `prepare_classification.py --out cls_v2`,
   `prepare_detection.py --out det_v2`. New sources are added last, so the old sources keep the same
   samples and splits.
3. Remove overlaps with the old test set: `clean_overlap.py cls cls_v2` (an earlier build split
   CODD differently, and 652 old test photos had landed in the new training set).
4. Train into a candidate folder: `train_detector.py --data det_v2 --out candidates/<name> --workers 2`
   and `train_classifier.py --data cls_v2 --out candidates/<name> --workers 2`. Watch with
   `watch_training.py`. On a 16 GB Windows machine more than 2 data workers can run out of
   paging-file memory.
5. Compare on the same photos: `compare_models.py detector|classifier --candidate candidates/<name>`.
   A candidate may replace the live model only if its result on the **old** test set drops by at most
   0.01 **and** its result on the new test set improves, and only after the owner says yes.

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
- Plastic bottles: at the confidence EcoCycle uses (0.30), the detector finds only **25 of 68 bottles** in the
  old test set (46 photos with bottles, 1,364 photos; measured December 2026 for the Step 18 follow-up
  detector with `scripts/check_item_detections.py`). Of the 43 it misses, 9 are still detected as another
  plastic item, 6 as metal and 27 not at all. The previous detector found 26 of 68. Small, distant or
  hand-held bottles in street photos are the hardest.

- Near-copies in the e-waste and hazardous test photos (checked December 2026: 64-bit picture hash, at most
  4 bits apart, mirror included, then sample pairs checked by eye). The photos from `bd_ewaste` (and its
  classifier crops) and `bdwaste` include repeat shots of the same objects, and the copies sit on both
  sides of the train/test split. So the **electronics, circuit board, battery, medical waste and light bulb**
  scores are probably too high, for the installed and the earlier models alike.
  - Detector: 180 of the 1,364 old test photos are near copies of training photos, all from `bd_ewaste`
    (CODD also matched 157 photos, but by eye those show different objects on the same fixed background).
  - Classifier, newer test set: e-waste at least 52 of 410 photos (49 bd_ewaste crops, 3 BDWaste);
    hazardous at least 27 of 342 (bd_ewaste crops). ETID-v2 matched another 31 e-waste and 133 hazardous
    photos, but most are different items on its fixed photo board; of 6 ETID pairs checked by eye, 2 were the
    same object.
  - Classifier, old test set: e-waste 52 of 111 photos, hazardous 27 of 91, all from bd_ewaste or BDWaste.
  - Not fixed yet: a fair score needs those photos removed from the test sets (or the duplicates grouped
    into one split) and the models measured again.

## Improving it

- `php artisan vision:export-training-data` exports photos staff have confirmed; copy them to
  `data/raw/ecocycle/<category>/`, add a reader in `sources.py`, and retrain. Real EcoCycle
  photos are the best way to improve accuracy on local waste.
- Add the Kaggle *Garbage Classification (12 classes)* set (needs your Kaggle account).

## Licences

Training data: see [DATASETS.md](DATASETS.md) (repository root). The detector uses Ultralytics YOLO, which is **AGPL-3.0**:
fine for study and open-source projects; a closed-source commercial deployment needs an
Ultralytics licence or another detector. The classifier uses `timm` (Apache-2.0) and PyTorch.

## Grading model (STEP 18, not trained yet)

`scripts/train_grader.py` trains an optional **quality grader** (A, B, C) from staff-graded
**center** photos exported with `php artisan vision:export-grading-data`. It reuses the classifier's
training loop (EfficientNet-B0, head then fine-tuning, balanced sampling, best epoch by validation
macro-F1, one final test) with these changes: the split is **by group id** (one submission's photos
never sit in both train and test), there are **no strong colour changes** (colour can be the dirt),
it **stops** when a material has fewer than `--min-per-grade` (200) photos of any grade, and a
material is **allowed** only with test macro-F1 ≥ 0.75 and A↔C confusion < 5 %. It reports accuracy,
macro-F1, a confusion matrix, per-material results and the A↔C rate, and writes
`models/waste_grader.onnx` + `.json` only with `--export`.

No grading model ships with EcoCycle and none was trained for this step: there is no
quality-labelled data yet. Until one exists, staff grade by hand. Steps:
[recycling-management.md](recycling-management.md#train-and-switch-on-grading).

## Experimental plastic grader (Step 18 follow-up, not installed)

**Current baseline: training and test grades were made by an AI assistant (the owner's choice). No person has checked these grades yet.** The planned version uses test grades made by a person ("Training grades were made by an AI assistant. Test grades were made by a person."); the home test, graded by the owner, is the person check before any install.

A first baseline for grading plastic A / B / C, separate from the real grader that will later be trained on
staff-graded center photos (those limits are unchanged: 200 photos, 50 lots, 3 places per grade).

- **Photos:** RealWaste's Plastic folder (921 photos, CC BY 4.0). Rules: A = clean, B = a little dirt,
  C = clearly dirty (also bottles with drink or sauce left inside), skip = not plastic, unclear, or an
  unopened snack pack. Look at the item only, not the table.
- **Grades:** the assistant graded all photos (`data/grading_exp/claude_labels.csv`); the owner's own A/B/C
  from the grading page override them. 762 items: photos of one item share an item id.
- **Split:** 70/15/15 by item and near-identical photos, balanced by grade
  (`scripts/prepare_grading_exp.py split`).
- **Test grades by a person:** the owner grades the test photos alone, in random order, without seeing the
  assistant's grades: `.venv/Scripts/python tools/grade_labeller.py --test` (http://127.0.0.1:8765).
  `prepare_grading_exp.py compare` reports how often the assistant agrees with the owner per grade and stops
  below 80 %. The owner's grades are the correct answers.
- **Train:** `prepare_grading_exp.py build`, then `train_grader.py --experimental --workers 2`. EfficientNet-B0,
  image size 224 vs 384 chosen on validation only, crops keep at least 80 % of the photo, brightness only
  (no colour changes). The test photos are used once. Output: `candidates/grader-exp/` (never `models/`):
  `waste_grader.onnx` + `.json` with `"experimental": true`, the provenance line and the test results,
  plus `report.json`, `confusion_matrix.png`, `wrong_answers.jpg` and `heatmaps.jpg`.
- **Home test:** photos in `data/raw/grading_home/` named `item01_A_1.jpg`
  (`tools/check_home_photos.py --clean` removes location data). 10 items train, the other 10 only test.
- **First baseline (measured once, 139 test photos, 123 items; small test, numbers not exact):** size 224 chosen on
  validation (macro F1 0.665 vs 0.655 at 384). Test accuracy 60.4 %, macro F1 **0.614** (A 0.632, B 0.533,
  C 0.678), A and C confused in 7.1 % of A/C photos; always guessing the most common grade (B): 39.6 %, macro F1
  0.189. Heat maps show the model often looks at the table around the item; several mistakes are made at
  95–100 % confidence. Not installed; the home test (graded by the owner) comes first.
- **Install:** only after the owner's yes, and only if macro F1 is at least 0.60 on both tests and better
  than always guessing the most common grade. The service then needs `VISION_GRADING_ALLOW_EXPERIMENTAL=true`.

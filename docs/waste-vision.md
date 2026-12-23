# AI photo analysis (STEP 08b)

Every waste report photo is analysed by two models trained for EcoCycle:

- a **classifier** (EfficientNet-B0) that suggests one of the nine waste categories with a
  confidence score;
- a **detector** (YOLO11-small) that draws boxes around items such as bottles, cans,
  batteries, medical waste, circuit boards and rubble, each belonging to a category.

The results are **suggestions for staff only**. They never change a report's category,
priority or status, and reporters never see them.

Training, datasets and accuracy are documented in [`ml/README.md`](../ml/README.md) and
[`ml/DATASETS.md`](../ml/DATASETS.md).

## How it runs

```text
resident uploads photo ──▶ Laravel stores it (private disk)
                           └─▶ queues AnalyzeWasteReportImage on the "vision" queue
queue worker (ecocycle-queue) ──▶ POST http://vision:8000/analyze  (X-Vision-Token)
vision service (ecocycle-vision, CPU, ONNX models from ml/models) ──▶ category + items
Laravel saves waste_report_image_analyses ──▶ admin review drawer shows suggestion + boxes
```

- `ecocycle-vision` is only reachable inside the Docker network (no host port) and rejects
  requests without the shared token. The token lives in the git-ignored root `.env`
  (`VISION_TOKEN`), and docker-compose passes it to the backend, queue and vision containers.
- `ecocycle-queue` runs **only the `vision` queue**. Report emails stay on the default queue,
  so they are still not sent until you run `php artisan queue:work` yourself.
- If the service is down, the job retries twice and then marks the analysis `failed`; the
  upload and the report are never affected. With no `VISION_URL`/`VISION_TOKEN`, nothing is
  queued at all.
- The service's response is treated as untrusted input: only expected fields are stored,
  numbers are clamped to 0–1 and at most 50 detections are kept.

## Data

Table `waste_report_image_analyses`, one row per photo: `status` (`pending`, `completed`,
`failed`), `predicted_category` (slug), `confidence`, `top_predictions` (top 3), `detections`
(`item`, `category`, `confidence`, `box` as `[x1, y1, x2, y2]` fractions of the image),
model names, `error`, `attempts`, `analysed_at`.

## API

Staff only (`GET /admin/waste-reports/{id}`):

- `images[].analysis`: the per-photo result above.
- `ai_suggestion`: one summary for the report: `status`, `category`, `confidence` (the most
  confident photo), `matches_reporter`, `items` (detected items with counts),
  `possibly_hazardous`, `analysed_photos` / `total_photos`.

The resident endpoints (`/waste-reports/...`) never include these fields.

## Commands

```bash
php artisan vision:analyze                 # queue photos that have no completed analysis
php artisan vision:analyze --report=12     # one report
php artisan vision:analyze --all           # re-analyse everything (e.g. after retraining)
php artisan vision:export-training-data    # staff-confirmed photos -> storage/app/private/training-export/<category>/
```

The export only includes reports staff have verified (or moved further), and only the
image and category, so EcoCycle's own photos can improve the next model without exposing
reporters.

## Updating the models

1. Retrain in `ml/` (see its README); the scripts write `ml/models/waste_classifier.onnx`,
   `waste_detector.onnx` and their `.json` metadata.
2. `docker compose restart vision` to load them.
3. Optionally `php artisan vision:analyze --all`.

## Tests

`tests/Feature/Api/WasteReportVisionTest.php` (vision service faked with `Http::fake`):
queueing on upload, nothing queued when the service is off, results stored and shown to
staff, hidden from reporters, untrusted output cleaned, failures don't break uploads, and both
commands.

## Confidence limit, detailed suggestion and staff corrections

**Not sure instead of guessing.** A report's category is the average of its photos'
predictions. It is shown as an answer only when that average reaches
`services.vision.confident_threshold` (`VISION_CONFIDENT_THRESHOLD`, default 0.85). Below
that, staff see "Not sure: please check the photos" with the best guess. On 891 held-out
test photos, answers at 0.85 or higher were 97.9% correct, and 74% of photos got one.

**Detailed suggestion** (`VisionSuggestionService`, staff only):

- the verdict: confident, uncertain or corrected;
- the top three guesses with percentages, and how many photos agree;
- every detected item with its count and highest confidence, grouped by material;
- hazard warnings naming the items that raised them;
- handling advice from the waste catalogue: recyclable, biodegradable, disposal guidance,
  recycling information and safety notice.

**Staff corrections.** `PATCH /admin/waste-reports/{id}/ai-correction` with `category` (a
catalogue slug, or `null` to clear) and an optional `note` records the right category on the
report's analysed photos. The model's own answer is kept beside it. Each change is written to
`audit_logs`. `php artisan vision:export-training-data` labels corrected photos with the
correction, even before the report is confirmed; `--corrections-only` exports just those.
Retrain with that export to improve the model where it was wrong.


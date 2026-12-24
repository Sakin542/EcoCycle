# Recycling management (STEP 18)

Residents submit sorted recyclables to a verified recycling center: as a **drop-off** (they show
a code at the counter) or as a **pickup** (one normal EcoCycle collection request). The center
weighs and grades every material, and each material gets one processing record (Step 17) and one
ledger row for the resident. Built on [recycling center management](recycling-center-management.md).

Software only: no connected scales or sensors. Staff enter weights by hand.

**AI grading is not active until you train a grading model.** The photo check works now, with the
existing models; grade suggestions need a model trained on your own graded center photos. See
[What the AI can and cannot do](#what-the-ai-can-and-cannot-do).

Everything is live. Every change to a submission, its materials, photos or photo checks pushes
`record.changed` (topic `recycling-submissions`) to the resident and the center manager on their
own `users.{id}` channel, and to admins on `live.recycling-submissions`. Pages then fetch again
through the API, so every access rule still applies.

## Submissions

```
draft → submitted → accepted → received → completed
            ↘ rejected (center)   ↘ cancelled (resident, or with the pickup)   ↘ expired (drop-off)
```

- A resident adds **1 to 10 materials** with a quantity in kg, items or litres and up to
  **3 photos** each, then chooses a center and a day. At most **5 open** submissions per resident.
- Only active, recyclable materials are offered. **Hazardous waste and e-waste** show their safety
  text and are not accepted here yet (Steps 24 and 25).
- The center must be verified, active, taking waste and **open that day**, must accept **every**
  material, and each kg quantity must be inside its limits. Errors name the material, for example
  "Glass: Tejgaon Depot does not accept it."
- **Drop-off:** the resident shows the code (for example `RS-261225-K7QXM`) at the counter.
- **Pickup:** submitting creates **one normal collection request** through `CollectionRequestService`
  (the resident's address and a time slot). There is no second pickup system. The submission follows
  the pickup:

  | Pickup | Submission |
  | --- | --- |
  | rejected by staff | rejected, with the reason |
  | cancelled (resident, staff, or because the center rejected it) | cancelled |
  | rescheduled | date and slot follow |
  | missed | stays open; history note |
  | collected | history note; the center receives it at the counter |

- The resident edits until the center **accepts** it, and cancels until it is **received**.
- A drop-off that did not arrive **expires 7 days** after its planned date
  (`ecocycle:recycling-submissions`, daily 07:00, safe to run twice). The same command sends one
  **reminder** the day before a drop-off.

## Receiving, grading and the record

At the counter (`/manage/recycling-counter`, made for tablets):

1. Find the submission by code (or pick it from **expected today**). Accept or reject (with a reason).
2. **Receive** it. A pickup must have been collected first.
3. For each material enter **received, accepted and rejected kg** (accepted + rejected must equal
   received), the **grade** and, for C and rejected, the **reason**. Take center photos.
   - Items and litres become kg only by weighing; an estimate is never a final weight.
   - Weighed more than **50 %** away from the resident's kg estimate: staff confirm.
   - Staff can change a material or add one that really arrived. The resident's original entry stays
     visible. 0 kg = did not arrive (no record).
4. **Complete.** One transaction, on a locked submission:
   - one `recycling_transactions` row per material (UNIQUE `recycling_submission_item_id`), with the
     Step 17 steps and logs; fully rejected material starts and ends as "rejected";
   - one `waste_transactions` row per accepted material for the resident (kg, type `drop_off` or
     `collection`);
   - for a pickup, the run becomes "delivered" with its tracking event; Step 17's single-pickup
     receive points to the submission instead, so the same waste has only one record;
   - history, then (after commit) `RecyclingSubmissionCompleted` with the submission id, for the
     Waste Bank in Step 19. No money, prices or points yet.
   A double click, a retry or a second worker finds it completed and changes nothing.

**Processing** uses the Step 17 `ProcessingStatus` rules and logs. The resident sees: submitted,
accepted, received, being processed, recycled. Recycled kg comes only from completed records; the
rest is "In process". recycled + rejected can never be more than received.

**Grades** (always decided by the person at the center):

| Grade | Meaning |
| --- | --- |
| ★ A | clean, dry and sorted |
| ◆ B | a little dirt or mixing |
| ▲ C | needs cleaning or sorting (reason needed) |
| ✕ Rejected | cannot be recycled (reason needed; accepted = 0 kg) |

Reasons: dirty, wet, mixed materials, damaged, wrong material, other (with text). Admins edit a
**grading guide** per material (Admin › Recycling › Grading guides); it shows beside the grade
buttons and to residents before they submit.

After completion only an **admin** changes a weight or grade, with a reason. The old values stay in
the history, and the processing record and the ledger row are updated.

**Impact:** `UserImpactService` now counts recycled kg through `collection_id` (as before) **and**
`recycling_submission_item_id`. A pickup submission's records carry only the item key, so nothing
is counted twice and existing totals stay the same.

## Nearest-center suggestion

Input: a saved address, the phone's position (this request only, never stored) or an area; the
materials and the day. Only verified, active centers that accept **all** the materials and are open
that day; ordered by distance, then free storage, then rating; up to 5, each with a reason such as
"2.4 km, open 08:00–18:00, accepts all 3 materials". The search area is cut in SQL (a bounding box)
before distances are worked out. Distances are straight-line, so approximate. When nobody takes
everything, the best center for each material is shown and the resident can split the submission.

## What the AI can and cannot do

| | Works now? | What it is |
| --- | --- | --- |
| **Photo check** | Yes | The existing models (9-category classifier, 16-item detector) say which **material** a photo looks like. |
| **Grade suggestion** | **No, until you train a model** | Needs `ml/models/waste_grader.onnx`, trained on your own staff-graded center photos. |

The existing models know the **material**, not quality, dirt or water. So:

- **Photo check** (`AnalyzeRecyclingPhoto`, on the `vision` queue): `ok`, `different_material`
  (confident at ≥ 0.85 and not the chosen material), `mixed` (another category detected at ≥ 0.5) or
  `unclear` (not confident). Answers about plastic, metal and general waste use careful words
  ("This may be metal. Please check."). It is **only a hint**: it never blocks, rejects, changes a
  material or chooses a grade. If the vision service is off, slow or failing, submission and grading
  work normally.
- **Grade suggestion** is shown to center staff only when **all** of these hold: grading is switched on
  (`VISION_GRADING_ENABLED=true`), a grading model is loaded, the material is one it was allowed for,
  the photo check is `ok`, and the confidence reaches `VISION_GRADE_THRESHOLD` (0.80). Center photos
  are preferred; several photos are averaged. Only A, B or C, never "rejected". There is **no
  rule-based or invented grade**: without a model the screen says "No AI grade yet. Please grade by hand."
- The counter never selects a grade. By default the suggestion shows **after** staff choose
  (`RECYCLING_SUGGESTION_AFTER_CHOICE=true`) and only asks "keep or change" when the two differ.
- Residents see only a friendly photo tip ("This may be mixed with other materials"), never an AI
  grade, a confidence or a model name. Enforced in the API.

Counter messages: "AI suggests grade B (87%). Please check it." · "Not sure. Please grade by hand." ·
"No AI grade yet. Please grade by hand." · "AI check is not available."

The admin **AI accuracy** page shows graded photos per material and grade, how many are still needed,
how often staff agreed, a suggested-against-final table and results per model version.

## Train and switch on grading

1. **Collect.** Grade at the counter with **center photos**, and add your own graded photos from other
   places with `ml/scripts/import_grading_photos.py` (CSV with lot, place code, date, grader code,
   optional second grade and permission; see [grading-photo-guide.md](grading-photo-guide.md), English and
   Bangla). Target per material **and** grade: **200 photos from 50 lots at 3 or more places**
   (`ecocycle.recycling.grading_target`; a starting point, not a promise). Admin › Recycling › AI accuracy
   shows photos / lots / places per grade from both sources (center photos: a lot is a submission, a
   place a center; your own photos: from the counts-only summary the import script leaves in
   `storage/app/private/grading/own-progress.json`). The import rejects bad rows and duplicates, strips
   EXIF, warns about people in photos and phone numbers in names, and reports grader agreement.
2. **Export** (no personal data; only center photos with a final staff grade from completed
   submissions; photos graded after the AI suggestion was shown are left out by default; all photos
   of one submission share a random group id):
   ```
   docker exec ecocycle-backend php artisan vision:export-grading-data
   ```
   Copy `backend/storage/app/private/grading-export` to `ml/data/grading_export`, then join it with
   your own photos (each row keeps its `source`; nothing is trained):
   ```
   cd ml && .venv/Scripts/python scripts/import_grading_photos.py join
   ```
   The export has an anonymous place code per center (a short hash) so places can be counted.
3. **Train** on a CUDA GPU (EfficientNet-B0, split by group, balanced, no strong colour changes, best
   epoch by validation macro-F1, one final test):
   ```
   cd ml
   .venv/Scripts/python scripts/train_grader.py --check      # counts only
   .venv/Scripts/python scripts/train_grader.py              # train and test (runs/grading)
   .venv/Scripts/python scripts/train_grader.py --export     # also write models/waste_grader.*
   ```
   It stops with a clear message when a material has fewer than 200 photos of any grade. It reports
   accuracy, macro-F1, a confusion matrix, results per material and how often A and C are confused.
   A material is **allowed** only with test macro-F1 ≥ 0.75 and A/C confused in < 5 % of cases;
   `waste_grader.json` lists only allowed materials.
4. **Switch on.** Restart the vision container (`docker compose restart vision`), check
   `GET /health` shows `"grader": true`, set `VISION_GRADING_ENABLED=true` in `backend/.env`, then
   restart the queue workers (`docker compose restart queue backend`).

## Checks (Step 18 follow-up)

Measured on the separate e2e stack (`docker-compose.e2e.yml`: API on :8090/:8091, database
`ecocycle_e2e`, storage `/tmp/e2e-storage`, broadcasting and mail to the log), never the normal data.

- **Browser tests** (Playwright, desktop 1440×900, tablet 820×1180, phone 390×844): the resident wizard
  with two materials and photos, edit, cancel, history without AI data; the counter: find by code,
  accept, receive, photo with the real vision service, grade rules, double-click Complete (one record and
  ledger row per material), reject with a reason, wrong code, a photo over 5 MB, the vision service
  switched off; and the rate-limit checks below. `cd frontend && npm run e2e` (33 passed). Screenshots,
  report and the 429 log go to `frontend/e2e-output/` (git-ignored).
- **The 429**: `GET /admin/recycling/statistics` (the page's own numbers) shared the 5-a-minute CSV
  export limit, so three quick loads of the admin page (two requests each in development) were refused.
  Now only the CSV download (`format=csv`) counts against the export limits (`recycling-exports`,
  `vehicle-exports`); the numbers are ordinary reads under `api`. A 429 shows "Too many attempts. Please
  wait a minute and try again." (downloads: "Too many downloads. Please wait a minute."). Diagnostics:
  `npm run e2e:diag`.
- **Completing at the same moment**: `node backend/tests/Concurrency/run-concurrent-completion.mjs 20`
  starts two real PHP processes with a shared start signal, 20 rounds each for the same submission and
  for two submissions of one center. Result: 240 of 240 checks passed (one completes, one event, one
  record and ledger row per material, one history row, capacity grows once; both different ones
  complete). The loser waits on the row lock, then sees the submission completed.
- **Uploads**: PHP now accepts files up to 12 MB (48 MB per request) in `docker/backend/Dockerfile`;
  rebuild the backend containers once (`docker compose up -d --build backend queue queue-default scheduler reverb`).

## Access

| Role | Can |
| --- | --- |
| Resident (`recycling.submit`) | Their own submissions only. |
| Center manager (`recycling-center.manage-own` + `incoming-waste.view`, `recycling.record`, `processing.update-status`, `recycling-records.view`) | Submissions to their own centers only. |
| Admin (`recycling-centers.manage`) | Everything, including corrections, guides and AI accuracy. |
| Collector | Only the pickups linked to them, through the normal collection screens. |

Another person's or center's submission answers **404**. Photos use 10-minute links. AI details are
returned to center staff and admins only.

## API

Full details: [API.md](API.md#recycling-submissions-step-18) and `backend/docs/openapi.yaml`.

| Who | Endpoints |
| --- | --- |
| Residents | `/recycling`: `GET /materials`, `POST /center-suggestions`, `GET /statistics`, `GET /export` (CSV), `GET` and `POST /submissions`, `GET` and `PUT /submissions/{id}`, `POST /submissions/{id}/submit`, `POST /submissions/{id}/cancel`, `POST /submissions/{id}/items/{item}/photos`, `DELETE /submissions/{id}/photos/{photo}` |
| Center managers | `/recycling-center/submissions`: `GET` (expected, open, all), `GET /find?code=`, `GET /statistics` (`format=csv`), `GET /{id}`, `GET /{id}/guides`, `POST /{id}/accept`, `/reject`, `/receive`, `PUT /{id}/items`, `POST /{id}/items/{item}/photos`, `POST /{id}/complete` |
| Admins | `/admin/recycling`: `GET /submissions`, `GET /submissions/{id}`, `PATCH /items/{item}/correct`, `GET` and `POST /grading-guides`, `DELETE /grading-guides/{guide}`, `GET /statistics` (`format=csv`), `GET /accuracy` |

Rate limits: uploads (`recycling-photos`), code search (`recycling-code-search`), exports
(`recycling-exports`) and submissions (`recycling-submissions`).

## Pages

| Page | For |
| --- | --- |
| `/dashboard/recycling/new` | Residents: step by step (materials and photos, center and day with suggestions, check and send). |
| `/dashboard/recycling` | Residents: history with filters, kg by material, grades, CSV. |
| `/dashboard/recycling/:id` | Residents: the code, progress, weights and grades, photo tips, timeline, cancel. |
| `/manage/recycling-counter` | Managers: expected today, find by code, weigh, photograph, grade, complete. |
| `/admin/recycling` | Admins: overview, submissions with corrections, grading guides, AI accuracy. |

## Configuration

`config/ecocycle.php` → `recycling`: `max_items` (10), `max_photos_per_item` (3), `expire_after_days`
(7, `RECYCLING_EXPIRE_AFTER_DAYS`), `max_open_per_resident` (5, `RECYCLING_MAX_OPEN_SUBMISSIONS`),
`weight_difference_confirm_percent` (50), `suggestion_radius_km` (25), `suggestion_limit` (5),
`mixed_min_confidence` (0.5), `blocked_category_slugs` (hazardous, e-waste), `suggestion_after_choice`
(`RECYCLING_SUGGESTION_AFTER_CHOICE`), `grading_min_photos_per_grade` (200).
`config/services.php` → `vision.grading_enabled` (`VISION_GRADING_ENABLED`, false) and
`vision.grade_threshold` (`VISION_GRADE_THRESHOLD`, 0.80).

## Database

Migration `2027_01_09_000001_add_recycling_management` (up and down tested): `recycling_submissions`,
`recycling_submission_items`, `recycling_item_photos`, `recycling_item_photo_analyses`,
`recycling_submission_histories` (never edited), `material_grading_guides`, and
`recycling_submission_item_id` (UNIQUE) on `recycling_transactions` (plus `grade`) and
`waste_transactions`. Weights are DECIMAL kg. See [database-architecture.md](database-architecture.md).

## Sample data

Grading guides for plastic, paper, metal and glass, and four submissions to Tejgaon (submitted,
accepted, completed with records and ledger rows, rejected), with fixed codes `RS-DEV-0001` to
`RS-DEV-0004` and `firstOrCreate`. Seeding sends no messages and adds **no AI results**.

## Left for later

Money, prices and points (Step 19, which listens to `RecyclingSubmissionCompleted`), selling
(Step 20), QR codes (Step 22), hazardous waste and e-waste (Steps 24 and 25), larger datasets and model
improvements (Steps 34 to 37).

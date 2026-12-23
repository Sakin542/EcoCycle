# Waste report verification and cleanup assignment (STEP 09)

Staff verify each waste report before any work is sent out. Approved reports get a cleanup
job for a collector, who documents the site with before and after photos. A report is
resolved only after a staff member checks and approves the finished work. Every decision
is recorded with who made it and when.

## Who can do what

| Permission | Granted to | Allows |
| --- | --- | --- |
| `waste-reports.verify` | Admin, Super Admin | the verification queue, approve / reject / request evidence, evidence review, duplicate review |
| `cleanups.manage` | Admin, Super Admin | create, assign, reassign, schedule and cancel cleanup jobs; review completed cleanups |
| `waste-reports.handle` | Collection Agent | can be assigned cleanup jobs; sees and works **only their current** jobs |
| `evidence.upload` | Collection Agent | upload before/after photos to their own job |
| `waste-reports.create` | Resident | answer a request for more evidence on **their own** report |

Extra rules:

- Staff can't verify a report they submitted themselves (403), and a collector can't review
  their own cleanup.
- Another collector's job, or another person's report, answers 404, so ids can't be probed.
- Internal notes, verification history and cleanup evidence are staff-only. Collectors see
  the site, the description and the photos, never the reporter's identity. Reporter email and
  phone are shown only to staff who also hold `users.view`.

After pulling this step, run `php artisan migrate` and
`php artisan db:seed --class=RolePermissionSeeder` (the backend container does both on start).

## Two statuses, kept apart

**Verification status** (`waste_reports.verification_status`) decides *whether* a report goes forward:

| Value | Meaning |
| --- | --- |
| `pending` | not looked at yet |
| `under_review` | a staff member is checking it |
| `needs_more_evidence` | the reporter was asked for more photos or information |
| `approved` | confirmed: eligible for cleanup |
| `rejected` | not accepted; `rejection_reason` is shown to the reporter |
| `duplicate` | same problem as `duplicate_of_id`; both reports are kept |

**Operational status** (`waste_reports.status`, unchanged from STEP 08) tracks the work.
The cleanup job and its completion review carry the finer steps:

| Spec step | Where it is recorded |
| --- | --- |
| Submitted / Pending verification | `status = submitted`, `verification_status = pending` |
| Under review | `status = under_review`, `verification_status = under_review` |
| Approved / Rejected | `verification_status = approved` (`status = verified`) / `rejected` |
| Cleanup assignment | `cleanup_assignments.status = pending_assignment` or `assigned`; `status = assigned` |
| Cleanup scheduled | `cleanup_assignments.status = scheduled` |
| Cleanup in progress | `cleanup_assignments.status = in_progress`; `status = in_progress` |
| Awaiting completion review | `cleanup_assignments.status = completed`, review `awaiting_review` |
| Resolved | review `completion_approved` → `status = resolved` |
| Closed | `status = closed`, via the existing STEP 08 status endpoint |

```mermaid
flowchart TD
    S[Submitted] --> P[Pending verification]
    P --> R[Under review]
    R -->|request evidence| E[Needs more evidence]
    E -->|reporter adds photos / info| R
    R --> A[Approved]
    R --> X[Rejected]
    R -->|staff confirm duplicate| D[Duplicate]
    A --> CA[Cleanup assignment]
    CA --> CS[Cleanup scheduled]
    CA --> CP[Cleanup in progress]
    CS --> CP
    CP -->|after photos + submit| AR[Awaiting completion review]
    AR -->|reject / more evidence| CP
    AR -->|approve| RS[Resolved]
    RS --> CL[Closed]
```

The STEP 08 endpoint `PATCH /admin/waste-reports/{id}/status` still works. Moving a report to
`under_review`, `verified` or `rejected` through it now goes through the verification service,
so the two statuses can't drift apart. `verified` and `rejected` also need `waste-reports.verify`.

## Verification decisions

Each decision runs in a transaction on a locked report row and writes one row to
`waste_report_verification_histories`: `admin_id`, `event`, old and new status,
`decision_reason` (may be shown to the reporter) and `internal_notes` (staff only). The table
is append-only; the model refuses updates and deletes.

- **Approve**: sets `verified_by`, `verified_at`, `verification_notes`. A submitted report passes
  silently through Under review, so the reporter gets one message: "verified".
- **Reject**: `reason` is required (422 without it). It is stored in `rejection_reason`, shown to
  the reporter and emailed. Photos and history are kept. An approved report can still be rejected
  until a cleanup job exists.
- **Request more evidence**: `reason` is required and stored in `evidence_request_reason`. The
  reporter can then call `POST /waste-reports/{id}/additional-evidence` with `information` and/or
  `images[]` (up to 10 photos in total). Existing photos can't be removed in this phase, and the
  original description is never edited; the reply is recorded as an `evidence_submitted` history
  row. The report goes back to Under review and the requesting admin is notified.
- **Evidence review**: `evidence_status` is `sufficient` or `insufficient`, with who and when
  (`evidence_reviewed_by`, `evidence_reviewed_at`) and an internal note.

Uploaded report photos are never modified by verification.

## Duplicate detection

`DuplicateDetectionService` runs after every new report is submitted (it is dispatched after
the HTTP response, so it never slows or blocks the submission and needs no queue worker). It
can also be run on demand: `POST /admin/waste-reports/{id}/detect-duplicates`.

It compares the report with others submitted within `window_days`, using:

| Signal | How |
| --- | --- |
| Location | haversine distance; at most `distance_meters` counts as nearby |
| Text | normalised word overlap (Jaccard) of title and description: lower-cased, punctuation and common words removed, simple plurals folded |
| Category and report type | small score boost when they match |
| Time | the score fades slightly as the reports get further apart |
| Photos | `App\Contracts\ImageSimilarity` (default `NullImageSimilarity`: none yet) |

A pair is suggested only when the reports are nearby **or** the text is similar. Text matches are
looked for out to `text_radius_meters`. Photo similarity can nudge a score but never raise a
suggestion on its own. Confirmed duplicates and rejected reports are not used as candidates.

Settings (`config/ecocycle.php` → `duplicates`, overridable with env):

| Key | Env | Default |
| --- | --- | --- |
| `distance_meters` | `DUPLICATE_DISTANCE_METERS` | 150 |
| `text_radius_meters` | `DUPLICATE_TEXT_RADIUS_METERS` | 2000 |
| `window_days` | `DUPLICATE_WINDOW_DAYS` | 30 |
| `text_threshold` | `DUPLICATE_TEXT_THRESHOLD` | 0.45 |
| `min_score` | `DUPLICATE_MIN_SCORE` | 0.35 |

Suggestions are stored in `waste_report_duplicates` as `pending`, with `similarity_score`,
`distance_meters`, `detection_method` (`location`, `text`, `location_text`; `image` and `manual`
reserved) and the score breakdown in `signals`. The earlier report is the original.

**Nothing is marked a duplicate automatically.** Staff decide with
`PATCH /admin/waste-report-duplicates/{id}/review`:

- `confirmed`: the newer report becomes `verification_status = duplicate` with
  `duplicate_of_id`, and is closed operationally (rejected with an explanatory reason). The
  reporter is told which reference it matches. This decision is final.
- `separate`: different incidents; both carry on independently.
- `related`: linked for context, but each still needs its own cleanup.

Database guarantees: one row per pair in either order (unique on generated
`pair_low`/`pair_high`), and a `CHECK` constraint so a report can't be paired with itself.
Foreign keys are `RESTRICT`, so neither report can be hard-deleted while linked. Every change is
written to `audit_logs`.

**Future photo comparison.** Bind a class implementing `App\Contracts\ImageSimilarity` in
`AppServiceProvider` (for example pHash/dHash, image embeddings, or a call to the vision
container). A Python/FastAPI text-similarity service could replace `textSimilarity()` the same way.

## Cleanup assignment

`CleanupAssignment` is a separate model because the existing `Collection` model requires a
pickup `collection_request_id`.

| Status | Meaning |
| --- | --- |
| `pending_assignment` | job created, no collector yet |
| `assigned` | collector chosen |
| `scheduled` | has a date/time (`scheduled_at`); rescheduling stays `scheduled` |
| `in_progress` | the collector started (`started_at`) |
| `completed` | handed in (`completed_at`, `completion_notes`), awaiting review |
| `cancelled` | stopped by staff (`cancellation_reason`); the report returns to Verified |
| `reassigned` | ended because the work went to another collector |

Rules:

- Only reports with `verification_status = approved` can be assigned (422 otherwise).
- At most one active job per report. The service checks this, and so does a unique index on
  `(waste_report_id, active_slot)`, where `active_slot` is NULL for cancelled/reassigned jobs.
- Collectors must be active users with `waste-reports.handle`. Vehicles in `maintenance` or
  `retired` are refused.
- Reassigning ends the job as `reassigned` and opens a new one (`reassigned_from_id`), so each
  collector's photos and actions stay attributable.
- Moves are validated (`CleanupAssignmentStatus::nextStatuses()`). Collectors can only start
  their own job; scheduling and cancelling are staff actions. `completed` is reached only
  through submit-completion.
- The report follows the job through the STEP 08 workflow and history: assigned → in_progress
  → resolved.

Every change to a job, its photos and its reviews is written to `audit_logs` (`RecordsAudit`).

## Before and after photos (`cleanup_evidences`)

`POST /cleanup-assignments/{id}/evidence` (multipart): `image_type` (`before`|`after`),
`images[]`, and optional `description`, `latitude`, `longitude`, `captured_at`.

- Before photos: while assigned, scheduled or in progress. After photos: only while in progress.
- JPG, JPEG, PNG or WebP; at most 5 MB each (`cleanup.max_photo_kb`), 100×100 to 8192×8192
  pixels, and at most 10 photos per type (`cleanup.max_photos_per_type`). Rate limited per user.
- Each file must also decode as a real image of its declared type.
- **Originals are kept byte for byte.** Report photos are re-encoded; cleanup evidence is not.
  Each row stores the file's SHA-256 (`file_hash`). EXIF capture time and GPS fill
  `captured_at` and the coordinates when the client sends none.
- Stored on the private `local` disk as `cleanup-evidence/{assignment}/{uuid}.{ext}`. They are
  served only through 30-minute signed URLs, to staff and the assigned collector.
- Rows are never edited. Withdrawing a photo (`DELETE .../evidence/{evidenceId}`) is allowed
  only for its uploader or staff, and only while the job is still open. It soft-deletes the row
  (`deleted_by`), keeps the file, and is audited. After hand-in, photos are frozen.

## Completion verification

1. The collector calls `POST /cleanup-assignments/{id}/submit-completion` with optional
   `completion_notes`. The job must be in progress and have at least one after photo (422
   otherwise). The job becomes `completed` and a `cleanup_completion_reviews` row is opened
   with status `awaiting_review`. The report stays In progress.
2. Staff call `PATCH /admin/cleanup-assignments/{id}/review-completion` with `decision`:
   - `approve` → `completion_approved`; the report becomes **Resolved** and the reporter is told.
   - `reject` → `completion_rejected`; `request_evidence` → `evidence_required` (stored value;
     label "Additional evidence required"). Both need `review_notes` and send the job back to
     In progress for the collector.

Each submission opens a new review row, so earlier rounds stay on record. Photos never resolve
a report by themselves; a person approves it.

## Notifications

Existing system: an in-app row in `user_notifications` plus a queued email.

| Event | Recipient |
| --- | --- |
| report approved, rejected, under review, assigned, work started, resolved | reporter (existing STEP 08 emails) |
| more evidence requested | reporter |
| reporter sent more evidence | the admin who asked |
| duplicate confirmed | reporter of the duplicate |
| cleanup assigned / scheduled / rescheduled / cancelled | collector (reporter also in-app on a reschedule) |
| cleanup started | the assigning admin (in-app) |
| completion submitted | the assigning admin |
| completion approved / rejected / more evidence needed | collector |

Notifications are sent only after a real change commits. `WorkflowNotifier` also drops a repeat
of the same event for the same user and report within 10 minutes. Run `php artisan queue:work`
to deliver the emails.

## API

Base URL `http://127.0.0.1:8080/api/v1`. Every route needs `auth:sanctum`, an active account and
a verified email. Responses use the standard `{ success, message, data, meta }` envelope.

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/admin/waste-reports/pending` | waste-reports.verify |
| GET | `/admin/waste-reports/verification-stats` | waste-reports.verify |
| GET | `/admin/waste-reports/{id}/verification` | waste-reports.verify |
| PATCH | `/admin/waste-reports/{id}/start-review` | waste-reports.verify |
| PATCH | `/admin/waste-reports/{id}/approve` | waste-reports.verify |
| PATCH | `/admin/waste-reports/{id}/reject` | waste-reports.verify |
| PATCH | `/admin/waste-reports/{id}/request-evidence` | waste-reports.verify |
| PATCH | `/admin/waste-reports/{id}/evidence-review` | waste-reports.verify |
| GET | `/admin/waste-reports/{id}/duplicates` | waste-reports.verify |
| POST | `/admin/waste-reports/{id}/detect-duplicates` | waste-reports.verify |
| GET | `/admin/waste-report-duplicates/{id}` | waste-reports.verify |
| PATCH | `/admin/waste-report-duplicates/{id}/review` | waste-reports.verify |
| GET | `/admin/cleanup-assignments` | cleanups.manage |
| GET | `/admin/cleanup-assignments/options` | cleanups.manage |
| POST | `/admin/cleanup-assignments` | cleanups.manage |
| GET | `/admin/cleanup-assignments/{id}` | cleanups.manage |
| PATCH | `/admin/cleanup-assignments/{id}/assign` | cleanups.manage |
| PATCH | `/admin/cleanup-assignments/{id}/review-completion` | cleanups.manage |
| GET | `/cleanup-assignments` | waste-reports.handle (own jobs) |
| GET | `/cleanup-assignments/{id}` | assigned collector or cleanups.manage |
| PATCH | `/cleanup-assignments/{id}/status` | assigned collector (start) or staff |
| POST | `/cleanup-assignments/{id}/evidence` | assigned collector (evidence.upload) or staff |
| GET | `/cleanup-assignments/{id}/evidence` | assigned collector or staff |
| DELETE | `/cleanup-assignments/{id}/evidence/{evidenceId}` | uploader or staff, while open |
| POST | `/cleanup-assignments/{id}/submit-completion` | assigned collector |
| POST | `/waste-reports/{id}/additional-evidence` | the reporter (waste-reports.create) |

Queue filters on `/admin/waste-reports/pending`: `search` (reference, title, place, reporter),
`waste_category_id`, `priority`, `report_type`, `verification_status`, `from`/`to`
(submission date, `Y-m-d`), `district` (address district/upazila/area or location text),
`scope=open|all`, `sort`, `page`, `per_page`.

Request bodies:

| Endpoint | Fields |
| --- | --- |
| approve | `reason?` (to reporter), `internal_notes?` |
| reject, request-evidence | `reason` (required, 5–1000), `internal_notes?` |
| evidence-review | `evidence_status` (`sufficient`/`insufficient`), `internal_notes?` |
| duplicate review | `decision` (`confirmed`/`separate`/`related`), `review_notes?` |
| create cleanup | `waste_report_id`, `collector_id?`, `vehicle_id?`, `scheduled_at?` (future), `priority?`, `instructions?` |
| assign | `collector_id`, `vehicle_id?`, `scheduled_at?`, `note?` |
| status | `status` (`scheduled`/`in_progress`/`cancelled`), `scheduled_at` (for scheduled), `reason` (for cancelled) |
| submit-completion | `completion_notes?` |
| review-completion | `decision` (`approve`/`reject`/`request_evidence`), `review_notes` (required unless approve) |

## Database

New columns on `waste_reports`: `verification_status`, `verified_by`, `verification_notes`,
`rejection_reason`, `evidence_request_reason`, `evidence_status`, `evidence_reviewed_by`,
`evidence_reviewed_at`, `duplicate_of_id` (`verified_at` already existed). Existing reports are
backfilled from their status.

New tables: `waste_report_verification_histories`, `waste_report_duplicates`,
`cleanup_assignments`, `cleanup_evidences`, `cleanup_completion_reviews`. History and evidence
foreign keys are `RESTRICT`. Reports and users are only ever soft-deleted, so no verification
or cleanup record is lost when either is archived.

Code layout follows the existing project: controllers in `app/Http/Controllers/API` and
`API/Admin`, requests in `app/Http/Requests/Verification` and `Requests/Cleanup`, business logic
in `WasteReportVerificationService`, `DuplicateDetectionService`, `CleanupAssignmentService` and
`CleanupEvidenceService`, and access rules in `CleanupAssignmentPolicy`.

## Frontend

| Route | Page |
| --- | --- |
| `/admin/waste-report-verification` | statistics cards, verification queue with search, filters and pagination |
| `/admin/waste-report-verification/:id` | report, reporter, evidence gallery, AI hints, map, duplicate suggestions, evidence review, approve / reject / request evidence, history |
| `/admin/waste-report-duplicates/:id` | side-by-side comparison: both locations on one map, photos, descriptions, similarity; confirm / separate / related |
| `/admin/cleanup-assignments` | approved reports awaiting cleanup, assignment form (collector, vehicle, schedule, instructions), job list; job drawer with reschedule, reassign, cancel, before/after comparison and completion review |
| `/collector/cleanup-assignments` | the collector's tasks, map and directions, instructions, start, before/after upload, submit completion |

Residents see the verification status on their report page, answer evidence requests there,
and are told when their report was a duplicate.

## Testing

```bash
php artisan test   # whole suite (MySQL test database: ecocycle_testing)
php artisan test --filter='WasteReportVerification|WasteReportDuplicate|CleanupAssignment|CleanupEvidenceAndCompletion'
```

| File | Covers |
| --- | --- |
| `tests/Feature/Api/Admin/WasteReportVerificationTest.php` | queue, filters, stats; approve; reject needs a reason; evidence request and the reporter's reply; evidence review; residents, collectors and self-reporters can't verify; history; legacy endpoint stays consistent |
| `tests/Feature/Api/Admin/WasteReportDuplicateTest.php` | nearby and similar-text suggestions; detection on submit never rejects; confirm, separate and related; self and reversed pairs refused by the database; access control |
| `tests/Feature/Api/CleanupAssignmentTest.php` | only approved reports; only authorised collectors and usable vehicles; one active job; pending → assign → reassign with history and audit; status transitions; collectors see only their jobs |
| `tests/Feature/Api/CleanupEvidenceAndCompletionTest.php` | multiple before/after photos; invalid uploads; restricted access; photos tied to their job and soft-deleted with audit; completion needs after photos; approve resolves; request evidence / reject reopen; notification de-duplication |

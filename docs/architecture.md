# Architecture

Laravel 13, PHP 8.3+, MySQL 8+, Blade, Tailwind CSS 4 and Vite. The application is server rendered and uses session authentication. No public API or public registration is exposed.

## Access

| Role | Dashboard/profile | User CRUD, roles, blocks | Activity log |
| --- | --- | --- | --- |
| Admin | Yes | Yes | Yes |
| Moderator | Yes | No | No |
| User | Yes | No | No |

Moderator is an explicit role ready for future domain permissions. It has no user-administration privilege. User roles are fixed enum values; users cannot create arbitrary roles.

`auth`, `active` and `role:admin` middleware protect routes. UserPolicy checks each management action; FormRequests validate and whitelist input. The active middleware reloads the account and compares the session version to reject blocked, deleted or revoked sessions.

## Administration consistency

All account administration, including initial bootstrap, runs through UserManager. An InnoDB row in `administration_lock` serializes changes inside a transaction. After acquiring it, the service reloads and authorizes the actor, locks the subject and checks the last-active-admin invariant. All writers must use this service. Direct SQL changes bypass application safeguards.

Self-block and self-delete are forbidden. Self-demotion is allowed only when another active admin remains. Blocked admins do not count. Role, password, email and status changes rotate the session version and remember token and remove database sessions and password reset tokens. Remember-me login is not offered.

Password reset uses Laravel's broker with a 60-minute single-use token, active-account restriction and trusted APP_URL. Reset changes the password and revokes sessions inside a user-row transaction. Throttling applies per account and IP. Reset email requests return a generic result.

## Audit

Administrative changes and their audit entries share a transaction. Audit failure rolls back the mutation. Authentication events are logged synchronously. Records contain event names, actor/subject IDs and whitelisted changed field names, without names, email addresses, passwords, hashes, tokens, session payloads or request bodies. IDs survive account deletion. There is no web endpoint to edit or delete audit entries.

The application audit trail is not tamper-proof against database administrators. Set an appropriate log retention policy and protect database backups.

## Roboflow model catalog and classification Workflow adapter

Roboflow is the standard provider for the prototype. Admin → Vision models registers a trained model and a classification Workflow, with passing/failing class names, optional other trained classes, minimum score and automatic-decision opt-in. Segmentation and spatial rules are not supported by this adapter. Object detection (for example RF-DETR) is supported as a count rule: the revision names a target class (the passing class) and a minimum number of objects; at least that many detections at or above the minimum score is a present result, fewer is absent, and a count that is only reached with detections below the score is uncertain. Other detected classes are ignored, no boxes are stored, and the number of confident detections is saved as `detected_count`. A detection output must contain the image size and a detection list with class and confidence; a returned `resolved_model.model_id` must match the revision, but a Workflow that omits it cannot be checked for model substitution, so pin the model inside a dedicated Workflow ID. The actual terminal-tested model is `lisettes-workspace/silicone-shelf-status-2-resnet18-t1`, with observed classes `occupied` and `empty`. Classification produces no object boxes and does not verify that a specific holder or region was photographed. Handheld phone capture does not rely on fixed image coordinates.

The catalog has mutable identity/status records and retained immutable model/rule revisions. A settings change creates a revision rather than editing history. Templates explicitly select a revision; a later model update does not silently upgrade templates. One trained model can be registered under several named rules (for example, occupied required versus empty required) without retraining. New supported classification models can be registered through Admin without code changes. Unsupported analysis types need a separate parser/rule implementation.

Assignment snapshots the selected model/rule settings into each check, and attempts copy that snapshot. The snapshot includes the expected Model ID, Workflow route/identifiers, input/output names, class mappings, threshold and advisory policy, but never credentials. Catalog edits or disabled models do not rewrite existing assignments. Disabled/draft models cannot be selected for new assignments; existing references/history remain accessible. Catalog writes and assignments share the administration lock; actor authorization, revisions and audit commit together. A stale model edit with a superseded revision is rejected. Eloquent revision update/delete is prohibited; database operators can still bypass application protections.

`VisionClient` routes Roboflow attempts to a fixed trusted `https://serverless.roboflow.com` host. The current documented route is `/infer/workflows/{workspace}/{workflow}`; the terminal-style `/{workspace}/workflows/{workflow}` route is also supported through server configuration snapshotted into each revision. There is no redirect or automatic route/provider fallback. The server-only key travels as `api_key` in the POST JSON body (the documented Workflow transport; an Authorization header is not accepted by the Workflow endpoint). POST JSON is `{"api_key":"<server key>","inputs":{"<image input name>":{"type":"base64","value":"<private image bytes encoded as base64>"}}}`. No public photo URL, reference image or user-supplied result is needed. The Workflow input/output names are explicit catalog settings.

The adapter requires exactly one `outputs` entry, with its configured output containing `prediction_type=classification`, a matching `resolved_model.model_id`, image dimensions, a prediction list and consistent numeric top/confidence fields. Decisions use class names, never `class_id`. Unknown classes, wrong model/type, malformed/missing output or a response over 64 KiB produce an analysis error. Low scores, configured review classes or tied top scores are inconclusive. No raw body, profiler trace, image data or arbitrary provider fields are retained; normalized class/score/outcome and effective decision mode are saved. Standard queue leases, retries, latest-attempt and closed-shift protection apply to both providers.

Two gates control automatic Roboflow decisions: the immutable revision must opt in and the server `ROBOFLOW_AUTOMATIC_DECISIONS` flag must be true. Both default to advisory. Disabling the server flag suppresses new automatic outcomes even for queued opted-in attempts; it does not retroactively change completed results. Enabling the server flag never upgrades an advisory revision. Advisory results remain inconclusive and can use the existing worker request/Admin review workflow. UI calls the confidence a model score rather than measured accuracy.

A binary occupied/empty classifier can confidently misclassify a wrong scene, obstruction or unrelated object; the adapter cannot derive target visibility from that score. Validate real held-out photos and, where appropriate, train additional invalid/unclear classes before enabling automatic decisions. A reference photo in a template remains worker guidance and does not train or constrain the classifier. Saved Roboflow Workflows themselves can be edited remotely: use separate Workflow IDs for deployed revisions and pin their model; returned model mismatch is rejected, but identical-model Workflow logic changes cannot be detected by this API contract.

Photo pre-check (gate) and preprocessing: before the main model, an enabled gate (`config/inspections.php` → `gates`, env `SHELF_GATE_*`) classifies the photo with its own Roboflow Workflow. A class other than `accept_class`, or a score below `min_confidence`, ends the attempt as `invalid_photo` (retake) and the main model is not called. Any gate or model error ends as `analysis_error`; there is no mock or fallback path that can produce a pass. Every Roboflow call goes through `RoboflowTransport`, which stores the HTTP status and raw JSON in `inspection_attempt_calls`. Every call sends the same preprocessed JPEG (EXIF rotation, long side at most 1280 px, quality 90, HEIC only if the server has Imagick with HEIC), kept as the attempt's `sent_path` so a result can be reproduced in Roboflow Test. The copy and raw bodies are removed with the photo by retention. `php artisan gate:eval <folder>` measures a gate on `good/` and `bad/` photos at thresholds 0.50 to 0.95.


Protocol references: [Workflow HTTP API](https://docs.roboflow.com/workflows/deploy/deploy-a-workflow), [API key transport](https://docs.roboflow.com/reference/inference/inference-sdk/configuration).

## Legacy custom vision service contract v1

Laravel sends a server-to-server multipart POST to the configured trusted HTTPS endpoint. Headers: `Authorization: Bearer <server token>`, `Accept: application/json`, `Idempotency-Key: <attempt UUID>`. Fields: `protocol_version=1`, `attempt_id=<same UUID>`, `check_key=silicone_holder`, `model_version=<configured immutable version>`, and binary `image` with its verified JPEG/PNG/WebP MIME type. No public photo URL or worker-supplied endpoint/result is trusted. Redirects are disabled.

Return HTTP 200 with JSON (maximum 64 KiB):

```json
{
  "protocol_version": 1,
  "attempt_id": "<same UUID>",
  "check_key": "silicone_holder",
  "model_version": "<same immutable version>",
  "outcome": "present",
  "class": "holder_stocked",
  "confidence": 0.95,
  "boxes": [{"x": 0.1, "y": 0.2, "width": 0.3, "height": 0.4}]
}
```

For `absent`, class must be `holder_empty`; for `uncertain`, class must be null. Confidence is 0–1, with a server-side threshold of 0.8 for this check. Below threshold, both present/absent become inconclusive. The service must use uncertain when the target holder/area cannot be located or assessed; lack of a stocked-object detection alone is not evidence of an empty holder. Configure/train these classes accordingly before real acceptance. Boxes are optional detections represented by a required list (empty is valid), at most 100, using normalized top-left x/y and positive width/height inside image bounds. Unknown response fields are ignored and never persisted. Mismatched attempt/check/model/class, malformed JSON or invalid boxes are infrastructure errors, not missing objects.

An attempt preserves normalized result, class, confidence, boxes, model version, timestamps and sanitized error code. The queue contains only the attempt ID; private bytes and bearer tokens stay out of the payload. No raw provider body is retained. Result/audit/check changes commit together. Only the newest attempt can change an editable shift check, and a processing-token comparison prevents an expired worker from committing after a replacement claim. Closed or under-review shifts are never silently changed by late analysis. The browser shows attempt status and confidence; refreshing retrieves the latest server state. No live camera inference is implemented.

## Inspection completion and review

These states describe checklist verification, not attendance, working hours or payroll. Each assigned worker has an independent shift/checklist. `completed_at` is the time the inspection was closed.

| Action | Allowed source | Evidence / authorization | Target |
| --- | --- | --- | --- |
| Complete inspection | assigned, in_progress, returned_for_check | Active assigned worker; every required item has a valid latest passing analysis and private photo | completed |
| Request review | same editable states | Active assigned worker; every required item has a photo and terminal analysis, at least one is not confirmed; explanation required | awaiting_review |
| Approve with remarks | awaiting_review | Active Admin other than the assigned worker; unchanged request/evidence; recorded explanation | completed_with_remarks |
| Return for checking | awaiting_review | Active Admin other than the assigned worker; recorded instructions | returned_for_check |

Unscanned required items, queued/processing latest attempts (including optional items), empty/no-required checklists and invalid or missing evidence cannot be submitted as completed or for review. Assignment now rejects templates without required items, avoiding unfinishable new checklists. Legacy zero-required assignments need a new correctly configured assignment, not a status override. A finished analysis error is eligible for **manual review only**, never normal completion. Optional unscanned/terminal nonpassing items do not block normal completion. Superseded attempts do not satisfy required evidence and do not block a newer terminal result. After return, every required item that was unconfirmed at that decision needs a new photo and finished analysis before the next submission; already-passed items need not be rescanned.

The workflow rechecks the actor and locks the shift before checking the latest attempts. Photo submissions, applicable terminal analyses and workflow actions increment the shift revision. POSTs require the displayed revision and a UUID scoped to the shift. Identical retries return the original transition; key reuse for a changed actor/action/comment/revision is rejected. Stale pages and competing decisions cannot silently finalize newer evidence. Shift/check locks serialize workflow changes against photo uploads and analysis commits. The database unique action key provides a second guard.

Awaiting-review and closed checklists reject photo uploads. Closed shifts have no edit/reopen workflow. A return is permitted even if an evidence file has disappeared, allowing a new capture; approval without valid photo evidence is forbidden. Admin approval never changes analysis/check results to passed. Each transition stores actor, previous/next state, timestamp, comment, revisions and the exact check/attempt/result snapshot. Worker/Admin pages show paginated decision history and scoped links to those photos. Attempt/decision records survive photo retention; comments are escaped, access-controlled and excluded from general audit metadata. Reviewer accounts with decision history must be blocked rather than deleted.

Workflow endpoints use session authentication, active-account policies, CSRF protection, validated fields and a 30/minute per-account throttle. Terminal state/history/audit updates share one transaction. MySQL CI tests real simultaneous duplicate completion, photo-upload/finalize races and competing administrator decisions; SQLite skips these row-locking tests.

A new upload is a new attempt, not proof that the image was freshly captured during the shift. Gallery selection is supported; there is no liveness/anti-replay attestation. Passing analysis also does not establish real-world model accuracy: that requires the separate real-image acceptance tests.

## Verification

See [security.md](security.md) for SEC-001–SEC-007 and [deployment.md](deployment.md) for deployment. CI tests supported PHP versions against MySQL 8.4, including multi-process race tests; SQLite local tests skip MySQL-only row-locking tests.

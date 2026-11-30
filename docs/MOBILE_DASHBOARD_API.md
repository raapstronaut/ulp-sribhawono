# Mobile POSKO dashboard API — V1B

Additive to `MOBILE_API_GUIDE.md`. `GET /api/v1/mobile/dashboard` uses the existing field Bearer token and middleware. POSKO only; other roles return 403, missing authentication 401. No date, shift, POSKO or pagination parameters are needed. The server selects the current operational shift in WIB (C belongs to the previous operational date). GET does not create shift instances, sessions, allocations or work orders and never invokes the generator.

## Response example (illustrative)

```json
{
  "data": {
    "current_shift": {"code":"A","name":"Pagi","time":"08:00–16:00 WIB","index":"1/3","operational_date":"2026-11-30"},
    "apkuk": {
      "quota": {"target":6,"system_created_original_shift":4,"allocation_status":"RECORDED","shortfall":2},
      "execution": {
        "scheduled":7,"completed":3,"forwarded":0,"cancelled":0,"remaining":4,
        "by_status":{"DITUGASKAN":3,"DIKERJAKAN":1,"MENUNGGU_VERIFIKASI":0,"RESCHEDULE_DIAJUKAN":0,"DIJADWALKAN_ULANG":0,"SELESAI":3,"SELESAI_DITERUSKAN":0,"DIBATALKAN":0},
        "carry_over":2,"system_scheduled":4,"manual_scheduled":1,"other_scheduled":0
      }
    },
    "pasila":{"session_id":null,"status":null,"section_status":null,"patrol_status":null,"finding_count":null},
    "p0":{"target":null,"scheduled":0,"completed":0,"forwarded":0,"cancelled":0,"remaining":0,"by_status":{"DITUGASKAN":0,"DIKERJAKAN":0,"MENUNGGU_VERIFIKASI":0,"RESCHEDULE_DIAJUKAN":0,"DIJADWALKAN_ULANG":0,"SELESAI":0,"SELESAI_DITERUSKAN":0,"DIBATALKAN":0}}
  },
  "meta":{"server_time":"2026-11-30T09:00:00+07:00"}
}
```

## Rules for Flutter

- `apkuk.quota` is a POSKO-wide aggregate, not per-team execution progress. `system_created_original_shift` counts SYSTEM APKUK via generation-run shift provenance, including cancelled or moved-out WOs, matching the existing inspection pilot count. It is not a count of completed work. Legacy SYSTEM generation with provenance may also appear in this count; it must not be interpreted as inspection-only output.
- `allocation_status`: `RECORDED` for an allocation from the inspection pilot strategy; `LEGACY` for other allocation strategies; `NOT_RECORDED` if no allocation exists. `shortfall` is the recorded inspection allocation shortfall, otherwise null. Do not calculate a shortage of eligible findings just because no run has taken place. No operational generator is enabled by this endpoint.
- `apkuk.execution` is scoped to the authenticated account using `FieldWorkScope`, using actual `work_date` and `shift_code`. It includes all pages of scheduled WOs. `scheduled` excludes cancelled WOs. `completed` counts SELESAI only. `forwarded` counts SELESAI_DITERUSKAN separately; `remaining = scheduled - completed - forwarded`. `by_status` includes cancelled WOs. Pending verification is not completed. Progress may display `completed / scheduled` (if scheduled is zero, display no work, not 100%). Forwarded work should be shown separately.
- `carry_over` counts non-cancelled scheduled WOs with approved cross-shift reschedule history into this schedule, once per WO. The remaining scheduled WOs are split by source into `system_scheduled`, `manual_scheduled`, and `other_scheduled`. These four categories sum to `scheduled`. An admin schedule change without an approved reschedule is not labelled carry-over. This breakdown is distinct from original-shift quota.
- `pasila`: null fields mean no current session exists, not a completed or nihil patrol. Otherwise `status` is the session state and `patrol_status` is the real report state from the model.
- `p0` counts issued P0 work orders in the same execution scope and schedule, not pending proposals. No quota (`target: null`). Same status-count rules as APKUK.
- The dashboard is a read-only summary, not an atomic scheduling decision. Concurrent updates may change counts between requests. Continue using existing detail/list/action endpoints for execution and history.

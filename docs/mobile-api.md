# Mobile API (driver / warehouse apps)

Base URL: `https://<host>/api/mobile/v1` — JSON, `Accept: application/json`.
Auth: `Authorization: Bearer <token>` from `/auth/login`. One token per (user, device); it expires after 30 days.
Errors: `{"error": {"code": "...", "message": "..."}}` (message is localized). Validation errors are Laravel
style: HTTP 422 `{"message": "...", "errors": {"field": ["..."]}}`.

| HTTP | code | meaning / app reaction |
|---|---|---|
| 401 | `unauthenticated` | token missing/expired → go to login |
| 403 | `account_disabled`, `device_blocked`, `forbidden`, `no_driver_profile` | show message, log out |
| 409 | `trip_not_started`, `outside_geofence`, `location_required`, `sequence`, `stop_done`, `cash_not_allowed`, `cannot_start`, `cannot_finish` | show message, **do not retry automatically** |
| 422 | validation | show message, do not retry |
| 429 | rate limited | retry later |
| 5xx / network | — | keep in offline queue, retry with backoff |

## Auth

`POST /auth/login`
```json
{"email": "driver@company.az", "password": "...", "device_id": "stable-uuid-per-install",
 "device_name": "Samsung A54", "platform": "android", "app_version": "1.0.0", "push_token": null}
```
→ 200
```json
{"token": "1|abc...", "expires_at": "2026-11-21T10:00:00+04:00",
 "user": {"id": 5, "name": "Elçin", "email": "...", "locale": "az"},
 "tenant": {"name": "Demo MMC", "currency": "AZN", "timezone": "Asia/Baku"},
 "apps": {"driver": true, "warehouse": false},
 "driver": {"id": 3, "code": "D1", "name": "Elçin", "can_collect_cash": true, "enforce_sequence": false, "allow_remote_delivery": false},
 "config": {"gps_interval_s": 30, "geofence_m": 300, "geofence_enforced": true, "require_signature": false, "require_photo": false}}
```
`GET /me` → same body without `token`. `POST /auth/logout` → `{"ok": true}`.

## Driver

`GET /driver/trips?date=YYYY-MM-DD` (default today; also returns unfinished in-progress trips from earlier days)
```json
{"data": [{"id": 12, "number": "R-261023-001", "status": "ready|in_progress|completed",
  "planned_date": "2026-10-23", "vehicle": {"plate": "10-AB-123", "name": null}, "warehouse": "Mərkəzi anbar",
  "stops_count": 14, "stops_done": 0, "distance_km": 48.2, "planned_start_at": "...", "planned_end_at": "...",
  "cod_amount": 1250.5, "total_weight_kg": 820.0}]}
```

`GET /driver/trips/{id}` → summary + `depot {lat,lng,name}`, `route` (list of `[lat,lng]` or null), `stops[]`:
```json
{"id": 77, "sequence": 1, "status": "pending|arrived|completed|partial|failed|skipped",
 "lat": 40.40, "lng": 49.86, "eta": "2026-10-23T09:12:00+04:00", "window": "09:00-13:00",
 "arrived_at": null, "completed_at": null,
 "customer": {"code": "C1", "name": "Market 1", "address": "...", "phone": "+994...", "contact_person": "...", "notes": "..."},
 "orders": [{"id": 501, "number": "ORD-...", "status": "planned|in_transit|delivered|...", "payment_method": "credit|cash|card|transfer|prepaid",
   "total_amount": 20.0, "cod_amount": 20.0, "notes": null,
   "lines": [{"id": 9001, "sku": "A", "name": "Su", "unit": "ədəd", "quantity": 10, "unit_price": 1, "amount": 10, "delivered_qty": null}]}]}
```

`POST /driver/trips/{id}/start` `{"odometer_km": 1200}` → trip detail (idempotent).
`POST /driver/trips/{id}/finish` `{"odometer_km": 1260, "force": false}` → trip detail. Without `force` it returns 409 while
stops are open; with `force: true` open stops are closed as failed.

`POST /driver/stops/{id}/arrive` `{"lat": .., "lng": .., "occurred_at": "ISO-8601"}` → `{"data": <stop>}`.
Geofence: distance to customer must be ≤ `config.geofence_m` unless `driver.allow_remote_delivery` or not enforced.

`POST /driver/stops/{id}/complete` — **multipart/form-data**:
- `payload` (string, JSON):
```json
{"client_uuid": "uuid-v4 generated on the phone",
 "orders": [
   {"order_id": 501, "outcome": "delivered"},
   {"order_id": 502, "outcome": "partial", "reason_code": "CUSTOMER_REDUCED",
    "lines": [{"line_id": 9003, "delivered_qty": 3, "reason_code": "DAMAGED"}]},
   {"order_id": 503, "outcome": "failed", "reason_code": "CLOSED", "note": "..."}],
 "recipient_name": "Kamran", "note": null,
 "lat": 40.4001, "lng": 49.8601, "accuracy": 8.5, "occurred_at": "ISO-8601",
 "payment": {"amount": 20.0, "method": "cash|card|transfer", "reference": null}}
```
- `signature` (png/jpg ≤ 1 MB, optional), `photos[]` (≤ 5 images, ≤ 6 MB each).

Rules: every order of the stop must be listed. `failed` needs a `delivery_failed` reason; `partial` with all quantities 0
becomes failed (needs a reason). Lines omitted in a `partial` order count as fully delivered. A reason with
`requires_photo` needs at least one photo. **The call is idempotent on `client_uuid`** — re-sending after a timeout returns
the same result. → `{"data": {"pod_id": 10, "stop": <stop>}}`

`POST /driver/stops/{id}/skip` `{"note": "..."}` → `{"data": <stop>}` (stop stays open, can be done later).

`POST /driver/gps` — buffered points, up to 500 per call:
```json
{"points": [{"lat": 40.39, "lng": 49.85, "accuracy": 6, "speed": 8.3, "heading": 120, "battery": 80, "is_mock": false,
  "recorded_at": "ISO-8601"}]}
```
(`speed` in m/s as reported by the OS) → `{"stored": 2}`.

`GET /driver/reasons` → `{"data": [{"kind": "delivery_failed|partial_delivery|return", "code": "CLOSED", "name": "...", "requires_photo": false, "requires_note": false}]}`

## Fleet (driver)

Available only when the tenant has the **fleet** module; otherwise HTTP 403 `module_disabled`.

`GET /driver/inspection-checklist?vehicle_id=&trip_id=` → the checklist for the vehicle (explicit, else the trip's,
else the active trip's, else the driver's default vehicle):
```json
{"data": {"vehicle": {"id": 4, "plate": "10-AB-123", "odometer_km": 120400},
  "items": [{"key": "tires", "label": "Təkərlər və təzyiq"}, {"key": "brakes", "label": "Əyləc sistemi"}]}}
```

`POST /driver/inspections` — **multipart/form-data**: `payload` (JSON string) + optional `photos[]` (≤ 5 images, ≤ 6 MB):
```json
{"client_uuid": "uuid-v4", "vehicle_id": null, "trip_id": 12, "type": "pre_trip|post_trip", "odometer_km": 120450,
 "checklist": [{"key": "tires", "ok": true}, {"key": "lights", "ok": false, "note": "sol stop işləmir"}]}
```
→ `{"data": {"id": 31, "status": "ok|defect", "has_defects": true, "work_order_id": 77}}`. Any item with `ok: false`
opens a repair work order. Idempotent on `client_uuid`.

`POST /driver/fuel` (JSON):
```json
{"client_uuid": "uuid-v4", "vehicle_id": null, "liters": 45.5, "amount": 45.5, "odometer_km": 120480,
 "full_tank": true, "station": "SOCAR Binəqədi", "payment_method": "cash|card|fuel_card", "filled_at": "ISO-8601"}
```
→ `{"data": {"id": 9, "price_per_liter": 1.0}}`. Idempotent on `client_uuid`. Fuel consumption is computed with the
full-tank method, so report `full_tank` and `odometer_km` accurately.

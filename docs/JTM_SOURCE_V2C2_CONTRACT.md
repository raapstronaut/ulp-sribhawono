# JTM Source Contract V2C.2

## Source

- Source: JTM_RAW, Salinan MASTER_DATA.
- Google Sheets access: read-only.
- Snapshot baseline: 2026-11-29.
- Imported locally: 2026-11-30.
- Total records: 17744.
- Feeders: 16.
- Columns: 18.

## Database

- Table: jtm_source_rows.
- Model: App\Models\JtmSourceRow.
- Migration: 2026_11_30_000003_create_jtm_source_rows_table.php.
- All source columns are retained as nullable text.
- Source row number identifies a row within a snapshot.
- Staging row IDs are not permanent segment identities.
- ID JTM identifies a network, not a unique segment.

## Import

Initial import:

    php artisan sources:import --only=JTM_RAW --jtm-expected-rows=17744

Replacement requires explicit --replace and an independently
verified expected row count.

JTM_RAW is excluded from default source imports.
Invalid headers, extra populated columns and incomplete snapshots
must not replace the previous staging data.

## Baseline validation

- Total records: 17744.
- Basic valid coordinates: 17744.
- Invalid coordinates: 0.
- Identical endpoint coordinates: 0.
- Empty endpoint IDs: 0.
- Identical endpoint IDs: 0.
- Additional duplicate candidates: 9.
- Both endpoint IDs found in ASSET_RAW: 17725.
- One endpoint ID found: 18.
- Neither endpoint ID found: 1.
- Positive numeric source distance: 17744.

Duplicate candidates are retained pending source verification.

## Network types

- SUTM: 17618.
- SKUTM: 108.
- SKTM: 18.

## Conductor types

- AAAC: 12785.
- AAACS: 4833.
- MVTIC: 108.
- ALUMUNIUM: 18.

## Admin map

- Segment geometry uses source start and end coordinates.
- Both endpoints must satisfy OperationalArea validation.
- JTM layer follows the selected feeder and search filter.
- No lines are shown before feeder selection.
- SVG rendering supports interactive segment popups.
- SUTM: blue solid line.
- SKUTM: orange dashed line.
- SKTM: purple dotted line.
- Endpoint detail links require a unique source ID match,
  matching canonical feeder and matching numeric coordinates.
- Unresolved endpoints remain visible as raw source information.
- Map filter and viewport state are retained in session storage.

## Dashboard

- JTM total and type counts come from jtm_source_rows.
- Keypoint count uses the operational keypoints table.
- Counts describe source records, not verified physical assets.

## Limitations

- Electrical connectivity is not independently verified.
- Duplicate candidates must not be automatically deleted.
- Source distance and conductor value units remain unverified.
- No total network length is asserted.
- No permanent asset or segment identity is assigned here.
- No changes to work orders, PASILA or operational ownership.
- No writes to Google Sheets or Neon.
- Production deployment is not approved by this checkpoint.

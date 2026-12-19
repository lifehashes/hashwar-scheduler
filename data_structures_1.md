■ BACKEND TABLES (MySQL / MariaDB)
├── [NEW / REFACTORED CORE]
│   ├── `hshwr_schedule`
│   │   ├── PK: `id` (schedule_id)
│   │   ├── UK: `(season_year, entry_kind, series_code, weight_class)`
│   │   ├── Cols: `season_year`, `entry_kind` ('SERIES'|'PLAYOFF'), `series_code` ('01', 'PLAYOFFS'),
│   │   │         `season_block` (e.g. '2026-600', '527'), `weight_class`, `start_date`, `end_date`,
│   │   │         `glow_color`, `notes`, `created_at`, `updated_at`
│   │   └── Invariant: 1 season / 1 PLAYOFF per `(season_year, weight_class)`
│   │
│   └── `hshwr_series`
│       ├── PK: `id` (series_id)
│       ├── FK: `schedule_id` → `hshwr_schedule.id` (ON DELETE RESTRICT)
│       ├── Cols: `status` (e.g. 'COMPLETED', active), `designation`
│       └── Role: Instantiated tournament anchor (triggers HTTP 409 delete guard)
│
├── [LEGACY / BRIDGE TABLES]
│   ├── `weekly_entries`       [DEPRECATED — retained only for `api_calendar.php`]
│   ├── `series`               [LEGACY — bridged via `id` ↔ `designation` in `weekly-series.php`]
│   ├── `series_participants`  [LEGACY — `series_id`, `tournament_id`, `phase_id` ('1'|'3'), `group_label` ('f'), `glyph_name`]
│   ├── `tournaments`          [`id`, `name`, `mode`, `created_at`, `is_ranked` — holds 4 group + 4 redemption + 1 finale]
│   ├── `matches`              [`id`, `tournament_id`, `match_designation` ('1/1', '1/2', '2/2'), `p1_glyph_name`, `p2_glyph_name`]
│   ├── `match_rounds`         [`match_id`, `p1_final_score`, `p2_final_score`]
│   ├── `GLYPHREG`             [`BATTLE_NAME`, `ITERATIONS`, `PEAK`, `MAX`, `OWNER`, `BIN`, `HASH`]
│   └── `users`                [`username`, `score`]

■ PHP API ENDPOINTS
├── `php/calendar_new.php` [ACTIVE]
│   ├── Config: `../../../priv/db_conf_laniakea.php` (`$pdo`)
│   ├── Auth: Public `GET`; `POST`/`DELETE` require `$_SESSION['username'] === 'hash0'` + `X-CSRF-Token`
│   ├── `GET` (`?year=YYYY`)
│   │   └── `SELECT hs.* ... LEFT JOIN hshwr_series s ON s.schedule_id = hs.id ORDER BY hs.start_date ASC`
│   ├── `POST` (Upsert)
│   │   └── Writes `hshwr_schedule`; normalizes numeric `seriesCode` (`1` → `01`); derives `seasonYear` from `startDate`
│   └── `DELETE` (`?id=`)
│       └── Checks `hshwr_series WHERE schedule_id = ?` → HTTP `409` (`SCHEDULE_SLOT_INSTANTIATED`) if bound
│
└── `php/api_calendar.php` [LEGACY FALLBACK]
    └── Reads/writes `weekly_entries` (untouched safety net)

■ FRONTEND PAGES & TIE-IN POINTS
├── `yearly-overview.php` [REFACTORED // PUBLIC READ-ONLY]
│   ├── Fetch: `GET php/calendar_new.php?year={currentYear}`
│   ├── Match Logic: Exact Sunday→Saturday ISO string match (`startDate === start && endDate === end`)
│   ├── Renders: `seriesCode (weightClass)` + `glow_color` + tooltip (`entryKind`, `seriesStatus`, `seasonBlock`)
│   └── Outbound Link: `click` → `weekly-overview.php?schedule_id={dbEntry.id}`
│
├── `yearly-workbench_new.php` [REFACTORED // ADMIN CRUD]
│   ├── Auth: Session guard (`user_id` + `hash0` whitelist) + `<meta name="csrf-token">`
│   ├── Fetch/Write/Delete: `php/calendar_new.php` (`GET`, `POST`, `DELETE`)
│   ├── UI State: `entryKind`, `seriesCode`, `seasonYear`, `weightClass`, `seasonBlock`, `startDate`, `endDate`, `glowColor`, `notes`
│   └── Indicators: `PLAYOFF` pill, `SERIES #{seriesId}` bound pill (protected by HTTP 409)
│
├── `weekly-series.php` [REFACTORED // HUB & STANDINGS]
│   ├── Reads: `hshwr_schedule LEFT JOIN hshwr_series` (`ORDER BY start_date DESC`)
│   ├── Bridge: Maps `hshwr_schedule.id` → legacy `series.id` for `series_participants` / `matches` / `match_rounds`
│   ├── Reads (HOF): `GLYPHREG` + `users` (filtered by `?weight_class=ALL|500|600|700|800`)
│   ├── Renders: `[ series_code ]` badge, `PLAYOFF` / `season_block` / `UPCOMING|ONGOING|ARCHIVE` tags, podiums, HOF, owner rankings
│   └── Outbound Links:
│       ├── `yearly-overview.php` (schedule banner)
│       └── `weekly-overview.php?schedule_id={schedule_id}` (series cards)
│
└── `weekly-overview.php` [NEXT TARGET]
    ├── Expected Inbound: `?schedule_id={hs.id}` (legacy `?series_id=` still floating around)
    └── Pending Work: Map `hshwr_series` → 4 group tourneys + 4 redemption tourneys + 1 finale in `tournaments`
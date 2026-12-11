# Changelog

## 1.0.0 – 2026-12-11

- First public release.
- Events manager with `modo_events`, `modo_event_categories` and
  `modo_event_exceptions` tables.
- Admin tabs: Events, Add/Edit, Categories, Settings, Help.
- Upcoming, past and draft lists with search and pagination.
- Date/time, timezone, location, organizer, URL, image, category and status
  fields.
- Recurrence: daily, weekly (weekdays), monthly and yearly with interval, end
  date and exception dates.
- DST-safe recurrence expansion using `DateTimeImmutable` and the site timezone,
  capped to a two-year horizon.
- `[modo_events]` shortcode with list, grid and calendar views.
- Template functions `modo_events()`, `modo_events_calendar()` and
  `modo_event()`.
- ICS export for all events or a single event.
- `schema.org/Event` JSON-LD with per-request duplicate protection.
- Accessible calendar markup and keyboard navigation.
- Settings for date/time format, first day of week, accent colour and ICS.
- Cache purge after every save/delete.
- Polish and English interface.

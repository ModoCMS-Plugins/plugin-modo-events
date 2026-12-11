# Modo Events

[Polska wersja](README.md)

**Events calendar** for Modo CMS 3.x: list, grid and monthly calendar views,
recurring events with exceptions, categories, ICS export, JSON-LD structured
data and an admin panel that follows the Modo CMS visual language. All assets
ship locally — no CDN and no Composer dependencies.

Repository: [ModoCMS-Plugins/plugin-modo-events](https://github.com/ModoCMS-Plugins/plugin-modo-events)

☕ Support: [ko-fi.com/multicolorplugins](https://ko-fi.com/multicolorplugins)

---

## 1. Installation

1. Download the repository (**Code → Download ZIP**) or clone it.
2. Copy the **contents** of the archive into `plugins/modo-events/` inside your Modo CMS installation:

   ```text
   plugins/
   └── modo-events/
       ├── modo-events.php
       ├── plugin.json
       ├── assets/
       │   ├── events.css
       │   ├── events.js
       │   ├── admin.css
       │   └── lang/
       │       ├── pl.php
       │       └── en.php
       ├── README.md
       ├── README.en.md
       ├── CHANGELOG.md
       └── LICENSE
   ```

3. In the admin open **Plugins → Plugins** and activate **Modo Events**.
4. Open **Plugins → Events** to add events, categories and settings.
5. Place `[modo_events]` in page or post content (or use a template function).
6. Purge the page cache (Dashboard → Cache) if caching is enabled.

Requirements: PHP 8.0+, Modo CMS 3.0+, `pdo_sqlite` and ideally `mbstring`.

---

## 2. Features

- three frontend views: list, grid and monthly calendar,
- one-off and recurring events (daily, weekly, monthly, yearly),
- interval, weekday selection and recurrence end date,
- exceptions that skip specific dates,
- timezone-aware recurrence that keeps the event wall-clock time across DST,
- categories with colours and slug filtering,
- ICS export for one event or the whole calendar,
- `schema.org/Event` JSON-LD without duplicates,
- accessible calendar markup (table, `caption`, `scope`, keyboard navigation),
- `published` / `draft` statuses, search and pagination in the admin,
- configurable date/time formats, first day of week, accent colour and ICS,
- Polish and English interface,
- no external dependencies.

---

## 3. Shortcode

```text
[modo_events view="list" limit="10" category="concerts" upcoming="1"]
```

| Argument | Default | Meaning |
| --- | --- | --- |
| `view` | `list` | `list`, `grid` or `calendar`. |
| `limit` | `10` | Maximum number of items (0 = no limit, max 100). |
| `category` | — | Category slug, e.g. `concerts`. |
| `upcoming` | `1` | `1` = upcoming only, `0` = include past events (two-year horizon). |
| `month` | current | Calendar month `YYYY-MM` (optional). |

Examples:

```text
[modo_events view="grid" limit="6"]

[modo_events view="calendar" category="concerts"]

[modo_events view="list" upcoming="0" limit="20"]
```

In calendar view the ‹ › buttons switch months; the selected month is stored in
the `mev_month` query parameter, so navigation works without JavaScript.

---

## 4. Template functions

Inside theme files:

```php
<?php echo modo_events(['view' => 'grid', 'limit' => 6]); ?>

<?php echo modo_events_calendar(['category' => 'concerts']); ?>

<?php
$event = modo_event(12); // array|null
if ($event) {
    echo htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8');
}
?>
```

`modo_event()` returns the event row with `category_name`, `category_color`,
`recurrence_data` and `exceptions`.

CSS/JS assets are included automatically when the shortcode or a template
function is used on the page.

---

## 5. Admin panel

Tabs:

- **Events** — upcoming, past and draft lists, search, pagination, edit/delete,
- **Add / Edit** — title, slug, HTML description, start/end, all-day, timezone,
  location, coordinates, organizer, URL, image, category, status, recurrence and
  exceptions,
- **Categories** — name, slug, colour and event count,
- **Settings** — date/time formats, first day of week, accent colour and ICS,
- **Help** — shortcode, template functions and ICS URLs.

Capabilities:

- events and categories: `manage_pages`,
- settings: `manage_settings`.

Every save and delete is protected by a CSRF token. Saves redirect with a notice
(PRG). Page cache is purged after data changes.

---

## 6. Recurrence and exceptions

In the event form choose:

- frequency: none / daily / weekly / monthly / yearly,
- interval (every N units),
- weekdays (for weekly recurrence),
- recurrence end date (inclusive),
- exceptions, one `YYYY-MM-DD` date per line.

Rules:

- calculations happen in the event timezone, display uses the site timezone
  (`Core\Config::getString('timezone')`),
- the local time is preserved across DST changes (09:00 stays 09:00),
- months without the anchor day are clamped (31 January → 28/29 February),
- leap days are handled (29 February → 28 February in non-leap years),
- queries use a **two-year horizon** in both directions; endless recurrences are
  still bounded by it,
- exception dates are skipped in views and in ICS (`EXDATE`).

---

## 7. ICS export

When enabled in settings the following URLs are available:

```text
/?modo_events_ics=all
/?modo_events_ics=event&id=12
```

The response uses `Content-Type: text/calendar; charset=utf-8` and
`Content-Disposition: attachment`. Text is escaped per RFC 5545 and long lines
are folded. Recurring events get `RRULE`, exceptions get `EXDATE`. The combined
calendar contains up to 2000 published events.

Export is handled on the `plugins_loaded` hook before the router emits output.

---

## 8. JSON-LD

List, grid and calendar views emit `schema.org/Event` JSON-LD. Each event is
emitted at most once per request, even when recurrence or multiple shortcodes
would otherwise display it several times.

---

## 9. Data and uninstall

The plugin creates:

- `modo_events` — events,
- `modo_event_categories` — categories,
- `modo_event_exceptions` — recurrence exceptions.

The schema version is stored in `settings` as `mev_schema_version`. Plugin
settings use the `mev_` prefix in the `settings` table.

Deactivating the plugin **does not delete data**. To remove it completely, drop
the tables above and delete the `mev_*` rows from `settings`.

---

## 10. Limitations

- there is no separate public event page — events render through shortcodes and
  template functions; the “Event website” link points to the URL entered in the
  form,
- frontend queries load at most 2000 candidates and use a two-year horizon; on
  very large datasets filter by category,
- ICS export does not include `VTIMEZONE` blocks — times are converted to UTC,
- in ICS, monthly/yearly rules are exported as standard `RRULE`; a calendar
  client may skip e.g. the 31st in a shorter month, while the plugin view clamps
  the date to the last day of that month,
- no external calendar integration (Google/Outlook) beyond the standard ICS file,
- no per-language event translations on multilingual sites,
- no ICS import.

---

## Credits

- **Events Calendar** — **risingisland**, [repo](https://github.com/GetSimpleCMS-CE-plugins/plugin-Events_Calendar). Functional inspiration only; the Modo CMS implementation was written independently and does not copy the original code.

## 11. License

MIT — see [LICENSE](LICENSE).

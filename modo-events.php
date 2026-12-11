<?php
/**
 * Plugin Name: Modo Events
 * Description: Kalendarz wydarzeń z listą, siatką i widokiem miesięcznym, cyklicznością, kategoriami, eksportem ICS i danymi JSON-LD.
 * Version: 1.0.0
 * Author: multicolor-rgb
 * Author URI: https://ko-fi.com/multicolorplugins
 * Plugin URI: https://github.com/ModoCMS-Plugins/plugin-modo-events
 * Text Domain: modo-events
 *
 * @package ModoEvents
 */
declare(strict_types=1);

if (!class_exists('ModoEvents')) {
    final class ModoEvents
    {
        public const ID         = 'modo-events';
        public const VERSION    = '1.0.0';
        public const OPT_PREFIX = 'mev_';
        public const SCHEMA     = '1';

        /** @var array<string,string> */
        private static array $defaults = [
            'date_format'   => 'd.m.Y',
            'time_format'   => 'H:i',
            'first_day'     => '1',      // 1 = Monday, 0 = Sunday
            'color'         => '#2563eb',
            'ics_enabled'   => '1',
        ];

        /** @var array<string,string>|null */
        private static ?array $dictionary = null;

        private static string $language = 'pl';

        private static bool $booted  = false;
        private static bool $schemaChecked = false;
        private static bool $rendered = false;
        private static bool $cssDone = false;
        private static bool $jsDone  = false;
        private static bool $icsDone = false;

        /** @var array<int,bool> */
        private static array $jsonLdEmitted = [];

        /** @var array<int,array<int,string>> */
        private static array $exceptionCache = [];

        /** @var array<string,string>|null */
        private static ?array $settingsCache = null;

        private static ?\DateTimeZone $siteTzCache = null;

        public static function init(): void
        {
            if (self::$booted) {
                return;
            }
            self::$booted = true;

            self::loadLanguage();
            self::ensureSchema();

            if (function_exists('register_plugin')) {
                register_plugin(
                    self::ID,
                    self::t('plugin_name'),
                    self::VERSION,
                    'multicolor-rgb',
                    'https://ko-fi.com/multicolorplugins',
                    self::t('plugin_desc'),
                    'settings',
                    'ModoEvents::renderAdmin'
                );
            }

            if (defined('IN_ADMIN') && IN_ADMIN === true) {
                self::handleAdminPost();
                if (function_exists('createSideMenu')
                    && class_exists('\Core\Auth')
                    && \Core\Auth::can('manage_settings')) {
                    createSideMenu(
                        self::ID,
                        self::t('menu'),
                        self::ID,
                        '<svg class="nav-icon" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3M4 11h16M5 5h14a1 1 0 011 1v14a1 1 0 01-1 1H5a1 1 0 01-1-1V6a1 1 0 011-1z"/></svg>'
                    );
                }
                if (class_exists('\Core\Hooks')) {
                    \Core\Hooks::addAction('admin_head', [self::class, 'adminAssets']);
                }
                return;
            }

            if (class_exists('\Core\Hooks')) {
                \Core\Hooks::addFilter('the_content', [self::class, 'filterContent'], 20);
                \Core\Hooks::addAction('theme-header', [self::class, 'headAssets']);
                \Core\Hooks::addAction('theme-footer', [self::class, 'footerAssets']);
                // ICS must be sent before any output. plugins_loaded fires at the
                // end of PluginLoader::loadActivePlugins(), before routing.
                \Core\Hooks::addAction('plugins_loaded', [self::class, 'handleIcsRequest'], 1);
            }
        }

        // ---------------------------------------------------------------------
        // Settings / schema
        // ---------------------------------------------------------------------

        /** @return array<string,string> */
        public static function settings(): array
        {
            if (self::$settingsCache !== null) {
                return self::$settingsCache;
            }

            $settings = self::$defaults;
            $db = self::db();
            if ($db) {
                try {
                    $rows = $db->query("SELECT key, value FROM settings WHERE key GLOB 'mev_*'")->fetchAll() ?: [];
                    foreach ($rows as $row) {
                        $key = (string) ($row['key'] ?? '');
                        if (str_starts_with($key, self::OPT_PREFIX)) {
                            $name = substr($key, strlen(self::OPT_PREFIX));
                            if ($name !== '') {
                                $settings[$name] = (string) ($row['value'] ?? '');
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    // Defaults are good enough when the settings table is unavailable.
                }
            }

            self::$settingsCache = $settings;
            return $settings;
        }

        public static function opt(string $key, ?string $default = null): string
        {
            $settings = self::settings();
            if (array_key_exists($key, $settings)) {
                return (string) $settings[$key];
            }
            return (string) ($default ?? self::$defaults[$key] ?? '');
        }

        private static function setOpt(string $key, string $value): void
        {
            $db = self::db();
            if (!$db) {
                return;
            }
            try {
                $stmt = $db->prepare('INSERT INTO settings (key, value) VALUES (:k, :v)
                    ON CONFLICT(key) DO UPDATE SET value = :v2');
                $stmt->execute([':k' => self::OPT_PREFIX . $key, ':v' => $value, ':v2' => $value]);
                if (self::$settingsCache !== null) {
                    self::$settingsCache[$key] = $value;
                }
            } catch (\Throwable $e) {
                // Saving a single option must not break the admin request.
            }
        }

        private static function db(): ?\PDO
        {
            try {
                if (!class_exists('\Core\Database')) {
                    return null;
                }
                return \Core\Database::getConnection();
            } catch (\Throwable $e) {
                return null;
            }
        }

        private static function ensureSchema(): void
        {
            if (self::$schemaChecked) {
                return;
            }
            self::$schemaChecked = true;

            $db = self::db();
            if (!$db) {
                return;
            }

            try {
                $db->exec("
                    CREATE TABLE IF NOT EXISTS modo_event_categories (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        slug TEXT NOT NULL UNIQUE,
                        name TEXT NOT NULL,
                        color TEXT
                    );

                    CREATE TABLE IF NOT EXISTS modo_events (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        slug TEXT NOT NULL UNIQUE,
                        title TEXT NOT NULL,
                        description TEXT,
                        start_at TEXT NOT NULL,
                        end_at TEXT,
                        all_day INTEGER NOT NULL DEFAULT 0,
                        timezone TEXT NOT NULL DEFAULT 'UTC',
                        location_name TEXT,
                        location_address TEXT,
                        lat REAL,
                        lng REAL,
                        organizer TEXT,
                        url TEXT,
                        image TEXT,
                        category_id INTEGER REFERENCES modo_event_categories(id) ON DELETE SET NULL,
                        status TEXT NOT NULL DEFAULT 'published',
                        recurrence TEXT,
                        recurrence_until TEXT,
                        created_by INTEGER,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    );
                    CREATE INDEX IF NOT EXISTS idx_mev_events_start ON modo_events(start_at);
                    CREATE INDEX IF NOT EXISTS idx_mev_events_status ON modo_events(status);
                    CREATE INDEX IF NOT EXISTS idx_mev_events_category ON modo_events(category_id);

                    CREATE TABLE IF NOT EXISTS modo_event_exceptions (
                        event_id INTEGER NOT NULL REFERENCES modo_events(id) ON DELETE CASCADE,
                        date TEXT NOT NULL,
                        PRIMARY KEY (event_id, date)
                    );
                    CREATE INDEX IF NOT EXISTS idx_mev_exceptions_event ON modo_event_exceptions(event_id);
                ");
            } catch (\Throwable $e) {
                return;
            }

            if (self::opt('schema_version') !== self::SCHEMA) {
                self::setOpt('schema_version', self::SCHEMA);
            }
        }

        // ---------------------------------------------------------------------
        // Frontend entry points
        // ---------------------------------------------------------------------

        public static function filterContent(string $content): string
        {
            if ($content === '' || !str_contains($content, '[modo_events')
                || (defined('IN_ADMIN') && IN_ADMIN === true)) {
                return $content;
            }

            return (string) preg_replace_callback(
                '/\[modo_events\b([^\]]*)\]/i',
                static function (array $m): string {
                    return self::renderShortcode(self::parseShortcodeAttrs((string) $m[1]));
                },
                $content
            );
        }

        /** @param array<string,string> $args */
        public static function parseShortcodeAttrs(string $raw): array
        {
            $attrs = [];
            if (preg_match_all(
                '/([a-zA-Z0-9_\-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s\]]+))/',
                $raw,
                $matches,
                PREG_SET_ORDER
            )) {
                foreach ($matches as $m) {
                    $key = strtolower((string) $m[1]);
                    $value = (string) ($m[2] ?? '');
                    if ($value === '' && isset($m[3]) && (string) $m[3] !== '') {
                        $value = (string) $m[3];
                    }
                    if ($value === '' && isset($m[4]) && (string) $m[4] !== '') {
                        $value = (string) $m[4];
                    }
                    $attrs[$key] = html_entity_decode(trim($value), ENT_QUOTES, 'UTF-8');
                }
            }
            return $attrs;
        }

        /**
         * @param array<string,mixed> $args view, limit, category, upcoming, month
         */
        public static function renderShortcode(array $args = []): string
        {
            $viewArg = $args['view'] ?? 'list';
            $view = is_scalar($viewArg) ? strtolower(trim((string) $viewArg)) : 'list';
            if (!in_array($view, ['list', 'grid', 'calendar'], true)) {
                $view = 'list';
            }

            $categoryArg = $args['category'] ?? '';
            $category = self::normaliseSlug(is_scalar($categoryArg) ? (string) $categoryArg : '');
            $limitArg = $args['limit'] ?? 10;
            $limit = is_numeric($limitArg) ? max(0, min(100, (int) $limitArg)) : 10;
            $upcoming = self::toBool($args['upcoming'] ?? '1');
            $monthArg = $args['month'] ?? '';
            $month = is_scalar($monthArg) ? (string) $monthArg : '';

            if ($view === 'calendar') {
                return self::renderCalendar([
                    'category' => $category,
                    'month'    => $month,
                ]);
            }

            $now = self::nowSite();
            $from = $upcoming ? $now : $now->modify('-2 years');
            $to = $now->modify('+2 years');

            $occurrences = self::collectOccurrences([
                'category' => $category,
                'from'     => $from,
                'to'       => $to,
            ]);

            if ($limit > 0) {
                $occurrences = array_slice($occurrences, 0, $limit);
            }

            self::$rendered = true;

            if ($occurrences === []) {
                return '<div class="mev-events mev-events--empty" data-mev style="--mev-accent:' . self::safeColor(self::opt('color')) . '">'
                    . '<p class="mev-empty">' . self::e(self::t('no_upcoming')) . '</p></div>';
            }

            return self::renderEventList($occurrences, $view);
        }

        public static function renderCalendarShortcode(array $args = []): string
        {
            $args['view'] = 'calendar';
            return self::renderShortcode($args);
        }

        // ---------------------------------------------------------------------
        // Query + recurrence expansion
        // ---------------------------------------------------------------------

        private static function nowSite(): \DateTimeImmutable
        {
            return new \DateTimeImmutable('now', self::siteTimezone());
        }

        private static function siteTimezoneName(): string
        {
            $name = '';
            if (class_exists('\Core\Config')) {
                try {
                    $name = \Core\Config::getString('timezone', '');
                } catch (\Throwable $e) {
                    $name = '';
                }
            }
            if ($name !== '' && in_array($name, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
                return $name;
            }
            $fallback = date_default_timezone_get();
            return $fallback !== '' ? $fallback : 'UTC';
        }

        private static function siteTimezone(): \DateTimeZone
        {
            if (self::$siteTzCache === null) {
                try {
                    self::$siteTzCache = new \DateTimeZone(self::siteTimezoneName());
                } catch (\Throwable $e) {
                    self::$siteTzCache = new \DateTimeZone('UTC');
                }
            }
            return self::$siteTzCache;
        }

        private static function eventTimezone(array $event): \DateTimeZone
        {
            $name = trim((string) ($event['timezone'] ?? ''));
            if ($name !== '') {
                try {
                    return new \DateTimeZone($name);
                } catch (\Throwable $e) {
                    // Fall through to the site timezone.
                }
            }
            return self::siteTimezone();
        }

        private static function parseLocal(string $value, \DateTimeZone $tz): ?\DateTimeImmutable
        {
            $value = trim($value);
            if ($value === '') {
                return null;
            }

            foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i', 'Y-m-d'] as $format) {
                $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, $tz);
                if ($date instanceof \DateTimeImmutable) {
                    $errors = \DateTimeImmutable::getLastErrors();
                    if ($errors === false || ((int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0)) {
                        return $date;
                    }
                }
            }

            try {
                return new \DateTimeImmutable($value, $tz);
            } catch (\Throwable $e) {
                return null;
            }
        }

        private static function normaliseDateTime(string $value): string
        {
            $value = trim($value);
            if ($value === '') {
                return '';
            }
            foreach (['Y-m-d\TH:i:s', 'Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $format) {
                $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
                if ($date instanceof \DateTimeImmutable) {
                    $errors = \DateTimeImmutable::getLastErrors();
                    if ($errors === false || ((int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0)) {
                        return $date->format('Y-m-d H:i:s');
                    }
                }
            }
            try {
                return (new \DateTimeImmutable($value))->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {
                return '';
            }
        }

        private static function normaliseDate(string $value): string
        {
            $value = trim($value);
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
                return '';
            }
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : '';
        }

        /** @return array{freq:string,interval:int,weekdays:array<int,int>} */
        private static function decodeRecurrence(?string $raw): array
        {
            $default = ['freq' => 'none', 'interval' => 1, 'weekdays' => []];
            if ($raw === null || trim($raw) === '') {
                return $default;
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                return $default;
            }
            $freq = strtolower((string) ($data['freq'] ?? 'none'));
            if (!in_array($freq, ['none', 'daily', 'weekly', 'monthly', 'yearly'], true)) {
                $freq = 'none';
            }
            $interval = max(1, min(365, (int) ($data['interval'] ?? 1)));
            $weekdays = [];
            foreach ((array) ($data['weekdays'] ?? []) as $day) {
                $day = (int) $day;
                if ($day >= 1 && $day <= 7) {
                    $weekdays[$day] = $day;
                }
            }
            ksort($weekdays);
            return [
                'freq'     => $freq,
                'interval' => $interval,
                'weekdays' => array_values($weekdays),
            ];
        }

        /** @return array<int,string> */
        private static function getExceptions(int $eventId): array
        {
            if ($eventId <= 0) {
                return [];
            }
            if (array_key_exists($eventId, self::$exceptionCache)) {
                return self::$exceptionCache[$eventId];
            }
            $db = self::db();
            if (!$db) {
                return [];
            }
            try {
                $stmt = $db->prepare('SELECT date FROM modo_event_exceptions WHERE event_id = :id ORDER BY date ASC');
                $stmt->execute([':id' => $eventId]);
                self::$exceptionCache[$eventId] = array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []);
                return self::$exceptionCache[$eventId];
            } catch (\Throwable $e) {
                return [];
            }
        }

        /**
         * Expands one event into occurrences overlapping the given absolute window.
         *
         * @return array<int,array<string,mixed>>
         */
        private static function expandEvent(array $event, \DateTimeImmutable $windowStart, \DateTimeImmutable $windowEnd): array
        {
            $tz = self::eventTimezone($event);
            $start = self::parseLocal((string) ($event['start_at'] ?? ''), $tz);
            if (!$start) {
                return [];
            }

            $endRaw = self::parseLocal((string) ($event['end_at'] ?? ''), $tz);
            $duration = 0;
            if ($endRaw instanceof \DateTimeImmutable) {
                $duration = max(0, $endRaw->getTimestamp() - $start->getTimestamp());
            }

            $allDay = ((int) ($event['all_day'] ?? 0)) === 1;
            $recurrence = self::decodeRecurrence(isset($event['recurrence']) ? (string) $event['recurrence'] : null);

            $until = null;
            $untilDate = self::normaliseDate((string) ($event['recurrence_until'] ?? ''));
            if ($untilDate !== '') {
                try {
                    $until = new \DateTimeImmutable($untilDate . ' 23:59:59', $tz);
                } catch (\Throwable $e) {
                    $until = null;
                }
            }

            $exceptions = [];
            if ($recurrence['freq'] !== 'none') {
                foreach (self::getExceptions((int) ($event['id'] ?? 0)) as $date) {
                    $exceptions[$date] = true;
                }
            }

            $from = $windowStart->setTimezone($tz);
            $to = $windowEnd->setTimezone($tz);
            $genFrom = $from->modify('-' . $duration . ' seconds');

            $starts = self::generateStarts($start, $recurrence, $until, $genFrom, $to);

            $out = [];
            foreach ($starts as $occurrenceStart) {
                if (isset($exceptions[$occurrenceStart->format('Y-m-d')])) {
                    continue;
                }
                $occurrenceEnd = $duration > 0
                    ? $occurrenceStart->modify('+' . $duration . ' seconds')
                    : $occurrenceStart;

                if ($occurrenceStart->getTimestamp() > $windowEnd->getTimestamp()) {
                    continue;
                }
                if ($occurrenceEnd->getTimestamp() < $windowStart->getTimestamp()) {
                    continue;
                }

                $out[] = [
                    'event'    => $event,
                    'start'    => $occurrenceStart,
                    'end'      => $occurrenceEnd,
                    'all_day'  => $allDay,
                    'timezone' => $tz,
                ];
            }

            return $out;
        }

        /**
         * Generates recurrence start instants (in the event timezone) between
         * $from and $to. The caller applies overlap and exception filtering.
         *
         * @param array{freq:string,interval:int,weekdays:array<int,int>} $recurrence
         * @return array<int,\DateTimeImmutable>
         */
        private static function generateStarts(
            \DateTimeImmutable $start,
            array $recurrence,
            ?\DateTimeImmutable $until,
            \DateTimeImmutable $from,
            \DateTimeImmutable $to
        ): array {
            $freq = $recurrence['freq'];
            $interval = max(1, (int) $recurrence['interval']);

            if ($freq === 'none') {
                return $start->getTimestamp() <= $to->getTimestamp() ? [$start] : [];
            }

            $cap = 4000;
            $out = [];
            $push = static function (\DateTimeImmutable $candidate) use (&$out, $start, $to, $until, $cap): void {
                if (count($out) >= $cap) {
                    return;
                }
                if ($candidate->getTimestamp() < $start->getTimestamp()) {
                    return;
                }
                if ($candidate->getTimestamp() > $to->getTimestamp()) {
                    return;
                }
                if ($until instanceof \DateTimeImmutable && $candidate->getTimestamp() > $until->getTimestamp()) {
                    return;
                }
                $out[] = $candidate;
            };

            if ($freq === 'daily') {
                $index = 0;
                if ($from->getTimestamp() > $start->getTimestamp()) {
                    $days = (int) $start->diff($from)->days;
                    $index = max(0, intdiv($days, $interval));
                }
                $cursor = $start->modify('+' . ($index * $interval) . ' days');
                $guard = 0;
                while ($cursor->getTimestamp() <= $to->getTimestamp() && $guard++ < $cap) {
                    $push($cursor);
                    $cursor = $cursor->modify('+' . $interval . ' days');
                }
                return $out;
            }

            if ($freq === 'weekly') {
                $weekdays = $recurrence['weekdays'] !== []
                    ? $recurrence['weekdays']
                    : [(int) $start->format('N')];

                $base = $start->modify('monday this week');
                $base = $base->setTime(
                    (int) $start->format('H'),
                    (int) $start->format('i'),
                    (int) $start->format('s')
                );

                $index = 0;
                if ($from->getTimestamp() > $base->getTimestamp()) {
                    $weeks = (int) floor(($from->getTimestamp() - $base->getTimestamp()) / 604800);
                    $index = max(0, intdiv($weeks, $interval));
                }

                $weekBase = $base->modify('+' . ($index * $interval) . ' weeks');
                $guard = 0;
                while ($weekBase->getTimestamp() <= $to->getTimestamp() + 604800 && $guard++ < $cap) {
                    foreach ($weekdays as $weekday) {
                        $candidate = $weekBase->modify('+' . ($weekday - 1) . ' days');
                        $push($candidate);
                    }
                    $weekBase = $weekBase->modify('+' . $interval . ' weeks');
                }
                return $out;
            }

            if ($freq === 'monthly') {
                $index = 0;
                if ($from->getTimestamp() > $start->getTimestamp()) {
                    $months = ((int) $from->format('Y') - (int) $start->format('Y')) * 12
                        + ((int) $from->format('n') - (int) $start->format('n'));
                    if ((int) $from->format('j') < (int) $start->format('j')) {
                        $months--;
                    }
                    $index = max(0, intdiv(max(0, $months), $interval));
                    $index = max(0, $index - 1);
                }

                $guard = 0;
                $n = $index;
                while ($guard++ < $cap) {
                    $candidate = self::addMonthsClamped($start, $n * $interval);
                    if ($candidate->getTimestamp() > $to->getTimestamp()) {
                        break;
                    }
                    if ($until instanceof \DateTimeImmutable && $candidate->getTimestamp() > $until->getTimestamp()) {
                        break;
                    }
                    $push($candidate);
                    $n++;
                }
                return $out;
            }

            // Yearly: implemented as 12-month steps so leap days are clamped.
            $index = 0;
            if ($from->getTimestamp() > $start->getTimestamp()) {
                $years = (int) $from->format('Y') - (int) $start->format('Y');
                if ((int) $from->format('n') < (int) $start->format('n')
                    || ((int) $from->format('n') === (int) $start->format('n')
                        && (int) $from->format('j') < (int) $start->format('j'))) {
                    $years--;
                }
                $index = max(0, intdiv(max(0, $years), $interval));
                $index = max(0, $index - 1);
            }

            $guard = 0;
            $n = $index;
            while ($guard++ < $cap) {
                $candidate = self::addMonthsClamped($start, $n * $interval * 12);
                if ($candidate->getTimestamp() > $to->getTimestamp()) {
                    break;
                }
                if ($until instanceof \DateTimeImmutable && $candidate->getTimestamp() > $until->getTimestamp()) {
                    break;
                }
                $push($candidate);
                $n++;
            }
            return $out;
        }

        private static function addMonthsClamped(\DateTimeImmutable $base, int $months): \DateTimeImmutable
        {
            $year = (int) $base->format('Y');
            $month = (int) $base->format('n') - 1 + $months;
            $year += intdiv($month, 12);
            $month %= 12;
            if ($month < 0) {
                $month += 12;
                $year--;
            }
            $month++;

            $day = (int) $base->format('j');
            $lastDay = (int) (new \DateTimeImmutable(
                sprintf('%04d-%02d-01', $year, $month),
                $base->getTimezone()
            ))->format('t');

            return $base->setDate($year, $month, min($day, $lastDay));
        }

        /**
         * Fetches published events and returns their occurrences overlapping the window.
         *
         * @param array{category?:string,from:\DateTimeImmutable,to:\DateTimeImmutable} $args
         * @return array<int,array<string,mixed>>
         */
        private static function collectOccurrences(array $args): array
        {
            $db = self::db();
            if (!$db) {
                return [];
            }

            $from = $args['from'];
            $to = $args['to'];
            $category = self::normaliseSlug((string) ($args['category'] ?? ''));

            // Event datetimes are stored in their own timezone, so add a two-day
            // buffer to the SQL prefilter and let expandEvent() do the exact work.
            $sql = "SELECT e.*, c.name AS category_name, c.color AS category_color, c.slug AS category_slug
                    FROM modo_events e
                    LEFT JOIN modo_event_categories c ON c.id = e.category_id
                    WHERE e.status = 'published' AND e.start_at <= :to";
            $params = [':to' => $to->modify('+2 days')->format('Y-m-d H:i:s')];

            if ($category !== '') {
                $sql .= ' AND c.slug = :cat';
                $params[':cat'] = $category;
            }

            $sql .= ' ORDER BY e.start_at ASC, e.id ASC LIMIT 2000';

            try {
                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                $rows = $stmt->fetchAll() ?: [];
            } catch (\Throwable $e) {
                return [];
            }

            $occurrences = [];
            foreach ($rows as $row) {
                foreach (self::expandEvent($row, $from, $to) as $occurrence) {
                    $occurrences[] = $occurrence;
                }
            }

            usort($occurrences, static function (array $a, array $b): int {
                $cmp = $a['start']->getTimestamp() <=> $b['start']->getTimestamp();
                return $cmp !== 0 ? $cmp : ((int) $a['event']['id'] <=> (int) $b['event']['id']);
            });

            return $occurrences;
        }

        // ---------------------------------------------------------------------
        // Frontend rendering
        // ---------------------------------------------------------------------

        /** @param array<int,array<string,mixed>> $occurrences */
        private static function renderEventList(array $occurrences, string $view): string
        {
            $color = self::safeColor(self::opt('color'));
            $html = '<div class="mev-events mev-events--' . self::e($view) . '" data-mev style="--mev-accent:' . $color . '">';

            if ($view === 'grid') {
                $html .= '<div class="mev-grid" role="list">';
                foreach ($occurrences as $occurrence) {
                    $html .= self::renderEventItem($occurrence, 'grid');
                }
                $html .= '</div>';
            } else {
                $html .= '<ul class="mev-list">';
                foreach ($occurrences as $occurrence) {
                    $html .= self::renderEventItem($occurrence, 'list');
                }
                $html .= '</ul>';
            }

            $html .= self::jsonLdForOccurrences($occurrences);
            $html .= '</div>';

            return $html;
        }

        private static function renderEventItem(array $occurrence, string $view): string
        {
            $event = $occurrence['event'];

            $title = (string) ($event['title'] ?? '');
            $url = self::safeHttpUrl((string) ($event['url'] ?? ''));
            $image = self::safeHttpUrl((string) ($event['image'] ?? ''));
            $location = trim((string) ($event['location_name'] ?? ''));
            $address = trim((string) ($event['location_address'] ?? ''));
            $organizer = trim((string) ($event['organizer'] ?? ''));
            $categoryName = trim((string) ($event['category_name'] ?? ''));
            $categoryColor = self::safeColor((string) ($event['category_color'] ?? ''), '');
            $description = self::sanitizeRichHtml((string) ($event['description'] ?? ''));
            $plainDescription = self::plainText((string) ($event['description'] ?? ''), 0);
            $longDescription = self::textLength($plainDescription) > 180;

            $dateLabel = self::formatOccurrence($occurrence);

            $html = $view === 'grid' ? '<article class="mev-card" role="listitem">' : '<li class="mev-li"><article class="mev-event">';

            if ($image !== '') {
                $html .= '<div class="mev-event__media"><img src="' . self::e($image) . '" alt="" loading="lazy" decoding="async"></div>';
            }

            $html .= '<div class="mev-event__body">';

            $html .= '<header class="mev-event__header">';
            $html .= '<p class="mev-event__date"><time datetime="' . self::e(self::formatIso($occurrence, true)) . '">' . self::e($dateLabel) . '</time></p>';
            $html .= '<h3 class="mev-event__title">' . self::e($title) . '</h3>';
            $html .= '</header>';

            if ($categoryName !== '' || $location !== '' || $organizer !== '') {
                $html .= '<p class="mev-event__meta">';
                if ($categoryName !== '') {
                    $style = $categoryColor !== '' ? ' style="--mev-cat:' . $categoryColor . '"' : '';
                    $html .= '<span class="mev-badge"' . $style . '>' . self::e($categoryName) . '</span>';
                }
                if ($location !== '') {
                    $html .= '<span class="mev-meta-item"><span aria-hidden="true">&#128205;</span> ' . self::e($location) . '</span>';
                }
                if ($organizer !== '') {
                    $html .= '<span class="mev-meta-item"><span aria-hidden="true">&#128100;</span> ' . self::e($organizer) . '</span>';
                }
                $html .= '</p>';
            }

            if ($address !== '') {
                $html .= '<p class="mev-event__address">' . self::e($address) . '</p>';
            }

            if ($description !== '') {
                $html .= '<div class="mev-event__desc" data-mev-desc>' . $description . '</div>';
                if ($longDescription) {
                    $html .= '<button type="button" class="mev-more" data-mev-toggle aria-expanded="true"'
                        . ' data-mev-more="' . self::e(self::t('show_more')) . '"'
                        . ' data-mev-less="' . self::e(self::t('show_less')) . '">'
                        . self::e(self::t('show_less')) . '</button>';
                }
            }

            $actions = '';
            if ($url !== '') {
                $actions .= '<a class="mev-btn" href="' . self::e($url) . '" target="_blank" rel="noopener noreferrer">'
                    . self::e(self::t('event_website')) . '</a>';
            }
            if (self::opt('ics_enabled', '1') === '1') {
                $actions .= '<a class="mev-btn mev-btn--ghost" href="' . self::e(self::icsUrl((int) ($event['id'] ?? 0))) . '">'
                    . self::e(self::t('add_to_calendar')) . '</a>';
            }
            if ($actions !== '') {
                $html .= '<div class="mev-event__actions">' . $actions . '</div>';
            }

            $html .= '</div>';
            $html .= $view === 'grid' ? '</article>' : '</article></li>';

            return $html;
        }

        /**
         * @param array{category?:string,month?:string} $args
         */
        private static function renderCalendar(array $args): string
        {
            $tz = self::siteTimezone();
            $now = self::nowSite();
            $monthParam = is_scalar($args['month'] ?? '') ? trim((string) $args['month']) : '';
            if ($monthParam === '') {
                $monthParam = trim(self::queryString('mev_month'));
            }
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthParam)) {
                $monthParam = $now->format('Y-m');
            }

            $monthStart = new \DateTimeImmutable($monthParam . '-01 00:00:00', $tz);
            $monthEnd = $monthStart->modify('last day of this month')->setTime(23, 59, 59);

            $hardMin = $now->modify('-2 years');
            $hardMax = $now->modify('+2 years');
            $from = $monthStart > $hardMin ? $monthStart : $hardMin;
            $to = $monthEnd < $hardMax ? $monthEnd : $hardMax;

            $occurrences = [];
            if ($from->getTimestamp() <= $to->getTimestamp()) {
                $occurrences = self::collectOccurrences([
                    'category' => (string) ($args['category'] ?? ''),
                    'from'     => $from,
                    'to'       => $to,
                ]);
            }

            $byDay = [];
            foreach ($occurrences as $occurrence) {
                // All-day events are calendar dates in their own timezone; timed
                // events are displayed in the site timezone.
                $start = $occurrence['all_day']
                    ? $occurrence['start']
                    : $occurrence['start']->setTimezone($tz);
                $end = $occurrence['all_day']
                    ? $occurrence['end']
                    : $occurrence['end']->setTimezone($tz);
                $cursor = $start->setTime(0, 0, 0);
                $last = $end->setTime(0, 0, 0);
                $guard = 0;
                while ($cursor->getTimestamp() <= $last->getTimestamp() && $guard++ < 62) {
                    $key = $cursor->format('Y-m-d');
                    if ($key >= $monthStart->format('Y-m-d') && $key <= $monthEnd->format('Y-m-d')) {
                        $byDay[$key][] = $occurrence;
                    }
                    $cursor = $cursor->modify('+1 day');
                }
            }

            self::$rendered = true;

            $firstDay = self::opt('first_day', '1') === '1' ? 1 : 0; // 1 = Monday
            $daysInMonth = (int) $monthStart->format('t');
            $startWeekday = (int) $monthStart->format('N'); // 1 (Mon) .. 7 (Sun)
            $offset = $firstDay === 1 ? $startWeekday - 1 : $startWeekday % 7;

            $weekdays = self::weekdayLabels($firstDay);
            $months = self::monthLabels();
            $monthLabel = $months[(int) $monthStart->format('n') - 1] . ' ' . $monthStart->format('Y');
            $todayKey = $now->format('Y-m-d');
            $todayInMonth = $todayKey >= $monthStart->format('Y-m-d') && $todayKey <= $monthEnd->format('Y-m-d');
            $color = self::safeColor(self::opt('color'));

            $prev = $monthStart->modify('-1 month');
            $next = $monthStart->modify('+1 month');

            $html = '<div class="mev-events mev-calendar" data-mev data-mev-calendar style="--mev-accent:' . $color . '">';

            $html .= '<div class="mev-calendar__toolbar">';
            $html .= '<a class="mev-calendar__nav" href="' . self::e(self::calendarUrl($prev->format('Y-m'))) . '" rel="prev" aria-label="' . self::e(self::t('prev_month')) . '">&#8249;</a>';
            $html .= '<h3 class="mev-calendar__title" aria-live="polite">' . self::e($monthLabel) . '</h3>';
            $html .= '<a class="mev-calendar__nav" href="' . self::e(self::calendarUrl($next->format('Y-m'))) . '" rel="next" aria-label="' . self::e(self::t('next_month')) . '">&#8250;</a>';
            $html .= '</div>';

            $html .= '<div class="mev-calendar__scroll">';
            $html .= '<table class="mev-calendar__table">';
            $html .= '<caption class="mev-sr-only">' . self::e(self::t('calendar_label') . ' ' . $monthLabel) . '</caption>';
            $html .= '<thead><tr>';
            foreach ($weekdays as $index => $label) {
                $full = self::weekdayFullLabels($firstDay)[$index] ?? $label;
                $html .= '<th scope="col" abbr="' . self::e($full) . '">' . self::e($label) . '</th>';
            }
            $html .= '</tr></thead><tbody><tr>';

            $cell = 0;
            for ($i = 0; $i < $offset; $i++) {
                $html .= '<td class="mev-calendar__day is-empty" aria-hidden="true"></td>';
                $cell++;
            }

            for ($day = 1; $day <= $daysInMonth; $day++) {
                if ($cell > 0 && $cell % 7 === 0) {
                    $html .= '</tr><tr>';
                }

                $date = $monthStart->setDate((int) $monthStart->format('Y'), (int) $monthStart->format('n'), $day);
                $key = $date->format('Y-m-d');
                $isToday = $key === $todayKey;
                $isTabbable = $isToday || (!$todayInMonth && $day === 1);
                $classes = 'mev-calendar__day' . ($isToday ? ' is-today' : '');

                $html .= '<td class="' . $classes . '" data-mev-day="' . self::e($key) . '" tabindex="' . ($isTabbable ? '0' : '-1') . '">';
                $html .= '<div class="mev-calendar__daynum"><time datetime="' . self::e($key) . '">' . $day . '</time></div>';

                if (!empty($byDay[$key])) {
                    $seen = [];
                    $html .= '<ul class="mev-calendar__events">';
                    foreach ($byDay[$key] as $occurrence) {
                        $event = $occurrence['event'];
                        $eventId = (int) ($event['id'] ?? 0);
                        if (isset($seen[$eventId])) {
                            continue;
                        }
                        $seen[$eventId] = true;

                        $eventTitle = (string) ($event['title'] ?? '');
                        $eventUrl = self::safeHttpUrl((string) ($event['url'] ?? ''));
                        $catColor = self::safeColor((string) ($event['category_color'] ?? ''), '');
                        $style = $catColor !== '' ? ' style="--mev-cat:' . $catColor . '"' : '';
                        $timeLabel = $occurrence['all_day']
                            ? self::t('all_day')
                            : $occurrence['start']->setTimezone($tz)->format(self::opt('time_format', 'H:i'));

                        $html .= '<li class="mev-calendar__event"' . $style . '>';
                        $html .= '<span class="mev-calendar__time">' . self::e($timeLabel) . '</span>';
                        if ($eventUrl !== '') {
                            $html .= '<a class="mev-calendar__link" href="' . self::e($eventUrl) . '" target="_blank" rel="noopener noreferrer">' . self::e($eventTitle) . '</a>';
                        } else {
                            $html .= '<span class="mev-calendar__eventtitle">' . self::e($eventTitle) . '</span>';
                        }
                        $html .= '</li>';
                    }
                    $html .= '</ul>';
                }

                $html .= '</td>';
                $cell++;
            }

            while ($cell % 7 !== 0) {
                $html .= '<td class="mev-calendar__day is-empty" aria-hidden="true"></td>';
                $cell++;
            }

            $html .= '</tr></tbody></table>';
            $html .= '</div>';

            $html .= '<p class="mev-calendar__footer"><a href="' . self::e(self::calendarUrl('')) . '">' . self::e(self::t('today')) . '</a>';
            if (self::opt('ics_enabled', '1') === '1') {
                $html .= ' <span aria-hidden="true">&middot;</span> <a href="' . self::e(self::icsUrl(0, true)) . '">' . self::e(self::t('ics_all')) . '</a>';
            }
            $html .= '</p>';

            $html .= self::jsonLdForOccurrences($occurrences);
            $html .= '</div>';

            return $html;
        }

        private static function formatOccurrence(array $occurrence): string
        {
            $dateFormat = self::opt('date_format', 'd.m.Y');
            $timeFormat = self::opt('time_format', 'H:i');

            if ($occurrence['all_day']) {
                $start = $occurrence['start'];
                $end = $occurrence['end'];
                if ($end->getTimestamp() > $start->getTimestamp() && $end->format('Y-m-d') !== $start->format('Y-m-d')) {
                    return $start->format($dateFormat) . ' – ' . $end->format($dateFormat);
                }
                return $start->format($dateFormat);
            }

            $tz = self::siteTimezone();
            $start = $occurrence['start']->setTimezone($tz);
            $end = $occurrence['end']->setTimezone($tz);
            $hasEnd = $end->getTimestamp() > $start->getTimestamp();

            if ($hasEnd && $end->format('Y-m-d') === $start->format('Y-m-d')) {
                return $start->format($dateFormat) . ', ' . $start->format($timeFormat) . '–' . $end->format($timeFormat);
            }

            if ($hasEnd) {
                return $start->format($dateFormat) . ' ' . $start->format($timeFormat)
                    . ' – ' . $end->format($dateFormat) . ' ' . $end->format($timeFormat);
            }

            return $start->format($dateFormat) . ', ' . $start->format($timeFormat);
        }

        private static function formatIso(array $occurrence, bool $dateOnlyForAllDay = false): string
        {
            if ($dateOnlyForAllDay && $occurrence['all_day']) {
                return $occurrence['start']->format('Y-m-d');
            }
            return $occurrence['start']->setTimezone(self::siteTimezone())->format('c');
        }

        /** @param array<int,array<string,mixed>> $occurrences */
        private static function jsonLdForOccurrences(array $occurrences): string
        {
            if ($occurrences === []) {
                return '';
            }
            $out = '';
            foreach ($occurrences as $occurrence) {
                $eventId = (int) ($occurrence['event']['id'] ?? 0);
                if ($eventId <= 0 || isset(self::$jsonLdEmitted[$eventId])) {
                    continue;
                }
                self::$jsonLdEmitted[$eventId] = true;
                $out .= self::jsonLdForEvent($occurrence);
            }
            return $out;
        }

        private static function jsonLdForEvent(array $occurrence): string
        {
            $event = $occurrence['event'];
            $allDay = (bool) $occurrence['all_day'];
            if ($allDay) {
                $start = $occurrence['start'];
                $end = $occurrence['end'];
            } else {
                $tz = self::siteTimezone();
                $start = $occurrence['start']->setTimezone($tz);
                $end = $occurrence['end']->setTimezone($tz);
            }

            $data = [
                '@context'            => 'https://schema.org',
                '@type'               => 'Event',
                'name'                => (string) ($event['title'] ?? ''),
                'startDate'           => $allDay ? $start->format('Y-m-d') : $start->format('c'),
                'endDate'             => $allDay ? $end->format('Y-m-d') : $end->format('c'),
                'eventStatus'         => 'https://schema.org/EventScheduled',
                'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            ];

            $description = self::plainText((string) ($event['description'] ?? ''), 300);
            if ($description !== '') {
                $data['description'] = $description;
            }

            $url = self::safeHttpUrl((string) ($event['url'] ?? ''));
            if ($url !== '') {
                $data['url'] = $url;
            }

            $image = self::safeHttpUrl((string) ($event['image'] ?? ''));
            if ($image !== '') {
                $data['image'] = [$image];
            }

            $locationName = trim((string) ($event['location_name'] ?? ''));
            $address = trim((string) ($event['location_address'] ?? ''));
            $lat = $event['lat'] ?? null;
            $lng = $event['lng'] ?? null;
            $hasGeo = is_numeric($lat) && is_numeric($lng);
            if ($locationName !== '' || $address !== '' || $hasGeo) {
                $place = ['@type' => 'Place'];
                if ($locationName !== '') {
                    $place['name'] = $locationName;
                }
                if ($address !== '') {
                    $place['address'] = $address;
                }
                if ($hasGeo) {
                    $place['geo'] = [
                        '@type'     => 'GeoCoordinates',
                        'latitude'  => (float) $lat,
                        'longitude' => (float) $lng,
                    ];
                }
                $data['location'] = $place;
            }

            $organizer = trim((string) ($event['organizer'] ?? ''));
            if ($organizer !== '') {
                $data['organizer'] = ['@type' => 'Organization', 'name' => $organizer];
            }

            $recurrence = self::decodeRecurrence(isset($event['recurrence']) ? (string) $event['recurrence'] : null);
            if ($recurrence['freq'] !== 'none') {
                $freqMap = [
                    'daily'   => 'P1D',
                    'weekly'  => 'P1W',
                    'monthly' => 'P1M',
                    'yearly'  => 'P1Y',
                ];
                $unit = $freqMap[$recurrence['freq']] ?? 'P1D';
                if ($recurrence['interval'] > 1) {
                    $unit = 'P' . $recurrence['interval'] . substr($unit, 1);
                }
                $schedule = [
                    '@type'         => 'Schedule',
                    'repeatFrequency' => $unit,
                ];
                if ($recurrence['freq'] === 'weekly' && $recurrence['weekdays'] !== []) {
                    $names = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
                    $schedule['byDay'] = array_map(static fn(int $d): string => $names[$d] ?? '', $recurrence['weekdays']);
                }
                $until = self::normaliseDate((string) ($event['recurrence_until'] ?? ''));
                if ($until !== '') {
                    $schedule['endDate'] = $until;
                }
                $data['eventSchedule'] = $schedule;
            }

            $json = json_encode(
                $data,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
                    | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
            );

            return $json !== false
                ? '<script type="application/ld+json">' . $json . '</script>' . PHP_EOL
                : '';
        }

        // ---------------------------------------------------------------------
        // Assets
        // ---------------------------------------------------------------------

        private static function assetUrl(string $file): string
        {
            $base = class_exists('\Core\Router') ? rtrim(\Core\Router::getBaseSubdirectory(), '/') : '';
            return ($base !== '' ? $base : '') . '/plugins/' . self::ID . '/assets/' . $file;
        }

        public static function headAssets(): void
        {
            $content = '';
            if (class_exists('\ThemeState')) {
                $content = (string) ((\ThemeState::$currentPage['content'] ?? '') ?: '');
            }
            if (self::$rendered || str_contains($content, '[modo_events')) {
                self::printCss();
            }
        }

        public static function footerAssets(): void
        {
            if (!self::$rendered && !self::$cssDone) {
                return;
            }
            self::printCss();
            if (self::$rendered) {
                self::printJs();
            }
        }

        private static function printCss(): void
        {
            if (self::$cssDone) {
                return;
            }
            self::$cssDone = true;
            echo '<link rel="stylesheet" href="' . self::e(self::assetUrl('events.css')) . '?v=' . self::VERSION . '">' . PHP_EOL;
        }

        private static function printJs(): void
        {
            if (self::$jsDone) {
                return;
            }
            self::$jsDone = true;
            echo '<script src="' . self::e(self::assetUrl('events.js')) . '?v=' . self::VERSION . '" defer></script>' . PHP_EOL;
        }

        public static function adminAssets(): void
        {
            if (self::queryString('id') !== self::ID) {
                return;
            }
            echo '<link rel="stylesheet" href="' . self::e(self::assetUrl('admin.css')) . '?v=' . self::VERSION . '">' . PHP_EOL;
        }

        // ---------------------------------------------------------------------
        // ICS export
        // ---------------------------------------------------------------------

        public static function handleIcsRequest(): void
        {
            if (self::$icsDone || !isset($_GET['modo_events_ics']) || !is_string($_GET['modo_events_ics'])) {
                return;
            }
            self::$icsDone = true;

            if (self::opt('ics_enabled', '1') !== '1') {
                self::icsFail(404);
            }
            if (headers_sent()) {
                return;
            }

            $mode = strtolower(trim((string) $_GET['modo_events_ics']));
            $db = self::db();
            if (!$db) {
                self::icsFail(500);
            }

            $events = [];
            $filename = 'modo-events.ics';

            if ($mode === 'event') {
                $id = self::queryInt('id');
                if ($id <= 0) {
                    self::icsFail(404);
                }
                $event = self::getEventById($id);
                if (!$event || ($event['status'] ?? '') !== 'published') {
                    self::icsFail(404);
                }
                $events = [$event];
                $slug = self::normaliseSlug((string) ($event['slug'] ?? 'event'));
                $filename = 'event-' . ($slug !== '' ? $slug : (string) $id) . '.ics';
            } elseif ($mode === 'all') {
                try {
                    $stmt = $db->prepare("SELECT e.*, c.name AS category_name, c.color AS category_color, c.slug AS category_slug
                        FROM modo_events e
                        LEFT JOIN modo_event_categories c ON c.id = e.category_id
                        WHERE e.status = 'published'
                        ORDER BY e.start_at ASC
                        LIMIT 2000");
                    $stmt->execute();
                    $events = $stmt->fetchAll() ?: [];
                } catch (\Throwable $e) {
                    self::icsFail(500);
                }
            } else {
                self::icsFail(404);
            }

            $calendar = self::buildIcs($events);

            header('Content-Type: text/calendar; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('X-Content-Type-Options: nosniff');
            echo $calendar;
            exit;
        }

        private static function icsFail(int $status): void
        {
            if (!headers_sent()) {
                http_response_code($status);
                header('Content-Type: text/plain; charset=utf-8');
            }
            echo $status === 404 ? 'Not found' : 'Calendar unavailable';
            exit;
        }

        /** @param array<int,array<string,mixed>> $events */
        private static function buildIcs(array $events): string
        {
            $siteName = function_exists('site_title') ? (string) site_title(false) : 'Modo CMS';
            $nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

            $lines = [
                'BEGIN:VCALENDAR',
                'VERSION:2.0',
                'PRODID:-//Modo CMS//Modo Events 1.0//EN',
                'CALSCALE:GREGORIAN',
                'METHOD:PUBLISH',
                'X-WR-CALNAME:' . self::icsEscape($siteName),
            ];

            foreach ($events as $event) {
                foreach (self::icsEventLines($event, $nowUtc) as $line) {
                    $lines[] = $line;
                }
            }

            $lines[] = 'END:VCALENDAR';

            $output = '';
            foreach ($lines as $line) {
                $output .= self::icsFold($line) . "\r\n";
            }

            return $output;
        }

        /** @return array<int,string> */
        private static function icsEventLines(array $event, \DateTimeImmutable $nowUtc): array
        {
            $tz = self::eventTimezone($event);
            $start = self::parseLocal((string) ($event['start_at'] ?? ''), $tz);
            if (!$start) {
                return [];
            }
            $endRaw = self::parseLocal((string) ($event['end_at'] ?? ''), $tz);
            $allDay = ((int) ($event['all_day'] ?? 0)) === 1;
            $utc = new \DateTimeZone('UTC');

            $lines = ['BEGIN:VEVENT'];
            $host = self::icsHost();
            $lines[] = 'UID:mev-' . (int) ($event['id'] ?? 0) . '@' . $host;
            $lines[] = 'DTSTAMP:' . $nowUtc->format('Ymd\THis\Z');

            if ($allDay) {
                $startDate = $start->setTime(0, 0, 0);
                $endDate = $endRaw ? $endRaw->setTime(0, 0, 0) : $startDate;
                if ($endDate->getTimestamp() < $startDate->getTimestamp()) {
                    $endDate = $startDate;
                }
                $endExclusive = $endDate->modify('+1 day');
                $lines[] = 'DTSTART;VALUE=DATE:' . $startDate->format('Ymd');
                $lines[] = 'DTEND;VALUE=DATE:' . $endExclusive->format('Ymd');
            } else {
                $end = $endRaw instanceof \DateTimeImmutable ? $endRaw : $start->modify('+1 hour');
                if ($end->getTimestamp() <= $start->getTimestamp()) {
                    $end = $start->modify('+1 hour');
                }
                $lines[] = 'DTSTART:' . $start->setTimezone($utc)->format('Ymd\THis\Z');
                $lines[] = 'DTEND:' . $end->setTimezone($utc)->format('Ymd\THis\Z');
            }

            $lines[] = 'SUMMARY:' . self::icsEscape((string) ($event['title'] ?? ''));
            $description = self::plainText((string) ($event['description'] ?? ''), 0);
            if ($description !== '') {
                $lines[] = 'DESCRIPTION:' . self::icsEscape($description);
            }

            $location = trim((string) ($event['location_name'] ?? ''));
            $address = trim((string) ($event['location_address'] ?? ''));
            if ($location !== '' || $address !== '') {
                $lines[] = 'LOCATION:' . self::icsEscape(trim($location . ($address !== '' ? ($location !== '' ? ', ' : '') . $address : '')));
            }

            $url = self::safeHttpUrl((string) ($event['url'] ?? ''));
            if ($url !== '') {
                $lines[] = 'URL:' . $url;
            }

            $category = trim((string) ($event['category_name'] ?? ''));
            if ($category !== '') {
                $lines[] = 'CATEGORIES:' . self::icsEscape($category);
            }

            $lines[] = 'STATUS:CONFIRMED';
            $lines[] = 'CLASS:PUBLIC';

            $recurrence = self::decodeRecurrence(isset($event['recurrence']) ? (string) $event['recurrence'] : null);
            if ($recurrence['freq'] !== 'none') {
                $rrule = self::icsRrule($event, $recurrence, $start, $allDay, $nowUtc);
                if ($rrule !== '') {
                    $lines[] = $rrule;
                }

                $exceptions = self::getExceptions((int) ($event['id'] ?? 0));
                if ($exceptions !== []) {
                    $exdateValues = [];
                    foreach ($exceptions as $date) {
                        $dateValue = self::normaliseDate($date);
                        if ($dateValue === '') {
                            continue;
                        }
                        try {
                            $exDate = new \DateTimeImmutable($dateValue . ' ' . $start->format('H:i:s'), $tz);
                        } catch (\Throwable $e) {
                            continue;
                        }
                        $exdateValues[] = $allDay
                            ? $exDate->format('Ymd')
                            : $exDate->setTimezone($utc)->format('Ymd\THis\Z');
                    }
                    if ($exdateValues !== []) {
                        $lines[] = ($allDay ? 'EXDATE;VALUE=DATE:' : 'EXDATE:') . implode(',', $exdateValues);
                    }
                }
            }

            $lines[] = 'END:VEVENT';

            return $lines;
        }

        private static function icsRrule(
            array $event,
            array $recurrence,
            \DateTimeImmutable $start,
            bool $allDay,
            \DateTimeImmutable $nowUtc
        ): string {
            $parts = ['FREQ=' . strtoupper($recurrence['freq'])];
            if ($recurrence['interval'] > 1) {
                $parts[] = 'INTERVAL=' . $recurrence['interval'];
            }

            if ($recurrence['freq'] === 'weekly') {
                $map = [1 => 'MO', 2 => 'TU', 3 => 'WE', 4 => 'TH', 5 => 'FR', 6 => 'SA', 7 => 'SU'];
                $weekdays = $recurrence['weekdays'] !== []
                    ? $recurrence['weekdays']
                    : [(int) $start->format('N')];
                $byDay = [];
                foreach ($weekdays as $day) {
                    if (isset($map[$day])) {
                        $byDay[] = $map[$day];
                    }
                }
                if ($byDay !== []) {
                    $parts[] = 'BYDAY=' . implode(',', $byDay);
                }
            }

            $untilDate = self::normaliseDate((string) ($event['recurrence_until'] ?? ''));
            if ($untilDate !== '') {
                try {
                    $until = new \DateTimeImmutable($untilDate . ' 23:59:59', self::eventTimezone($event));
                    $parts[] = 'UNTIL=' . $until->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
                } catch (\Throwable $e) {
                    // No UNTIL - the event repeats forever.
                }
            } else {
                // Keep exported calendars bounded to the same two-year horizon
                // used by the frontend queries.
                $until = $nowUtc->modify('+2 years');
                $parts[] = 'UNTIL=' . $until->format('Ymd\THis\Z');
            }

            return 'RRULE:' . implode(';', $parts);
        }

        private static function icsHost(): string
        {
            $host = '';
            $siteUrl = class_exists('\Core\Router')
                ? (string) \Core\Router::getSiteUrl()
                : (function_exists('get_site_url') ? (string) get_site_url() : '');
            if ($siteUrl !== '') {
                $host = (string) parse_url($siteUrl, PHP_URL_HOST);
            }
            if ($host === '' && isset($_SERVER['SERVER_NAME'])) {
                $host = (string) $_SERVER['SERVER_NAME'];
            }
            $host = preg_replace('/[^A-Za-z0-9.\-]/', '', $host) ?: 'localhost';
            return $host;
        }

        private static function icsEscape(string $value): string
        {
            $value = str_replace('\\', '\\\\', $value);
            $value = str_replace(["\r\n", "\r", "\n"], '\\n', $value);
            return str_replace([';', ','], ['\\;', '\\,'], $value);
        }

        private static function icsFold(string $line): string
        {
            if (strlen($line) <= 75) {
                return $line;
            }
            $out = '';
            $first = true;
            while ($line !== '') {
                $limit = $first ? 75 : 74;
                if (function_exists('mb_strcut')) {
                    $chunk = mb_strcut($line, 0, $limit, 'UTF-8');
                } else {
                    $chunk = substr($line, 0, $limit);
                }
                if ($chunk === '') {
                    $chunk = substr($line, 0, $limit);
                }
                $line = (string) substr($line, strlen($chunk));
                $out .= ($first ? '' : "\r\n ") . $chunk;
                $first = false;
            }
            return $out;
        }

        // ---------------------------------------------------------------------
        // Admin: request handling
        // ---------------------------------------------------------------------

        private static function handleAdminPost(): void
        {
            if (self::queryString('id') !== self::ID || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                return;
            }

            $action = (string) ($_POST['mev_action'] ?? '');
            if (isset($_POST['mev_delete_event'])) {
                $action = 'delete_event';
            }
            if ($action === '') {
                return;
            }

            if (!class_exists('\Core\Security') || !class_exists('\Core\Auth')) {
                return;
            }
            if (!\Core\Auth::check()) {
                return;
            }

            $tab = '';
            switch ($action) {
                case 'save_event':
                case 'delete_event':
                    $tab = 'events';
                    break;
                case 'save_category':
                case 'delete_category':
                    $tab = 'categories';
                    break;
                case 'save_settings':
                    $tab = 'settings';
                    break;
                default:
                    return;
            }

            if (!\Core\Security::verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
                self::redirect(['mev_tab' => $tab, 'mev_error' => 'csrf']);
            }

            $requiredCapability = $action === 'save_settings' ? 'manage_settings' : 'manage_pages';
            if (!\Core\Auth::can($requiredCapability)) {
                self::redirect(['mev_tab' => $tab, 'mev_error' => 'no_access']);
            }

            if ($action === 'save_event') {
                self::saveEvent();
            } elseif ($action === 'delete_event') {
                self::deleteEvent((int) ($_POST['mev_id'] ?? 0));
            } elseif ($action === 'save_category') {
                self::saveCategory();
            } elseif ($action === 'delete_category') {
                self::deleteCategory((int) ($_POST['mev_id'] ?? 0));
            } elseif ($action === 'save_settings') {
                self::saveSettings();
            }
        }

        private static function saveEvent(): void
        {
            $db = self::db();
            if (!$db) {
                self::redirect(['mev_tab' => 'events', 'mev_error' => 'generic']);
            }

            $id = (int) ($_POST['mev_id'] ?? 0);
            $title = trim((string) ($_POST['title'] ?? ''));
            if ($title === '') {
                self::redirect([
                    'mev_tab' => 'edit',
                    'mev_id'  => $id,
                    'mev_error' => 'required',
                ]);
            }

            $slugInput = trim((string) ($_POST['slug'] ?? ''));
            if ($slugInput === '') {
                $slugInput = $title;
            }
            $slug = self::uniqueSlug('modo_events', self::slugify($slugInput), $id);
            $startAt = self::normaliseDateTime((string) ($_POST['start_at'] ?? ''));
            if ($startAt === '') {
                $startAt = self::nowSite()->format('Y-m-d H:i:s');
            }
            $endAt = self::normaliseDateTime((string) ($_POST['end_at'] ?? ''));
            if ($endAt !== '' && $endAt < $startAt) {
                $endAt = $startAt;
            }

            $allDay = isset($_POST['all_day']) ? 1 : 0;
            $timezone = (string) ($_POST['timezone'] ?? '');
            if (!in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
                $timezone = self::siteTimezoneName();
            }

            $categoryId = (int) ($_POST['category_id'] ?? 0);
            if ($categoryId > 0) {
                try {
                    $check = $db->prepare('SELECT id FROM modo_event_categories WHERE id = :id LIMIT 1');
                    $check->execute([':id' => $categoryId]);
                    if ($check->fetchColumn() === false) {
                        $categoryId = 0;
                    }
                } catch (\Throwable $e) {
                    $categoryId = 0;
                }
            }

            $lat = is_numeric($_POST['lat'] ?? null) ? max(-90.0, min(90.0, (float) $_POST['lat'])) : null;
            $lng = is_numeric($_POST['lng'] ?? null) ? max(-180.0, min(180.0, (float) $_POST['lng'])) : null;

            $status = ($_POST['status'] ?? 'published') === 'draft' ? 'draft' : 'published';

            $freq = strtolower((string) ($_POST['recurrence_freq'] ?? 'none'));
            if (!in_array($freq, ['none', 'daily', 'weekly', 'monthly', 'yearly'], true)) {
                $freq = 'none';
            }
            $interval = max(1, min(365, (int) ($_POST['recurrence_interval'] ?? 1)));
            $weekdays = [];
            foreach ((array) ($_POST['weekdays'] ?? []) as $day) {
                $day = (int) $day;
                if ($day >= 1 && $day <= 7) {
                    $weekdays[$day] = $day;
                }
            }
            ksort($weekdays);
            $until = self::normaliseDate((string) ($_POST['recurrence_until'] ?? ''));
            if ($freq === 'none') {
                $weekdays = [];
                $until = '';
            }

            $recurrence = json_encode([
                'freq'     => $freq,
                'interval' => $interval,
                'weekdays' => array_values($weekdays),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_string($recurrence)) {
                $recurrence = '{"freq":"none","interval":1,"weekdays":[]}';
            }

            $values = [
                ':slug'        => $slug,
                ':title'       => $title,
                ':description' => self::sanitizeRichHtml((string) ($_POST['description'] ?? '')),
                ':start_at'    => $startAt,
                ':end_at'      => $endAt !== '' ? $endAt : null,
                ':all_day'     => $allDay,
                ':timezone'    => $timezone,
                ':location_name' => trim((string) ($_POST['location_name'] ?? '')),
                ':location_address' => trim((string) ($_POST['location_address'] ?? '')),
                ':lat'         => $lat,
                ':lng'         => $lng,
                ':organizer'   => trim((string) ($_POST['organizer'] ?? '')),
                ':url'         => self::safeHttpUrl((string) ($_POST['url'] ?? '')),
                ':image'       => self::safeHttpUrl((string) ($_POST['image'] ?? '')),
                ':category_id' => $categoryId > 0 ? $categoryId : null,
                ':status'      => $status,
                ':recurrence'  => $recurrence,
                ':recurrence_until' => $until !== '' ? $until : null,
            ];

            try {
                if ($id > 0) {
                    $values[':id'] = $id;
                    $stmt = $db->prepare('UPDATE modo_events SET
                        slug = :slug, title = :title, description = :description,
                        start_at = :start_at, end_at = :end_at, all_day = :all_day,
                        timezone = :timezone, location_name = :location_name,
                        location_address = :location_address, lat = :lat, lng = :lng,
                        organizer = :organizer, url = :url, image = :image,
                        category_id = :category_id, status = :status,
                        recurrence = :recurrence, recurrence_until = :recurrence_until,
                        updated_at = CURRENT_TIMESTAMP
                        WHERE id = :id');
                    $stmt->execute($values);
                } else {
                    $values[':created_by'] = class_exists('\Core\Auth') ? \Core\Auth::id() : null;
                    $stmt = $db->prepare('INSERT INTO modo_events
                        (slug, title, description, start_at, end_at, all_day, timezone,
                         location_name, location_address, lat, lng, organizer, url, image,
                         category_id, status, recurrence, recurrence_until, created_by)
                        VALUES
                        (:slug, :title, :description, :start_at, :end_at, :all_day, :timezone,
                         :location_name, :location_address, :lat, :lng, :organizer, :url, :image,
                         :category_id, :status, :recurrence, :recurrence_until, :created_by)');
                    $stmt->execute($values);
                    $id = (int) $db->lastInsertId();
                }
            } catch (\Throwable $e) {
                self::redirect(['mev_tab' => 'edit', 'mev_id' => $id, 'mev_error' => 'generic']);
            }

            self::replaceExceptions($id, (string) ($_POST['exceptions'] ?? ''));

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_events.save', 'event:' . $id, ['status' => $status, 'recurrence' => $freq]);
            }
            self::purgeCache();

            self::redirect(['mev_tab' => 'edit', 'mev_id' => $id, 'mev_saved' => '1']);
        }

        private static function replaceExceptions(int $eventId, string $raw): void
        {
            $db = self::db();
            if (!$db || $eventId <= 0) {
                return;
            }

            $dates = [];
            foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $token) {
                $date = self::normaliseDate($token);
                if ($date !== '') {
                    $dates[$date] = $date;
                }
            }
            ksort($dates);

            try {
                $db->prepare('DELETE FROM modo_event_exceptions WHERE event_id = :id')
                    ->execute([':id' => $eventId]);
                $insert = $db->prepare('INSERT OR IGNORE INTO modo_event_exceptions (event_id, date) VALUES (:id, :date)');
                foreach ($dates as $date) {
                    $insert->execute([':id' => $eventId, ':date' => $date]);
                }
                self::$exceptionCache[$eventId] = array_values($dates);
            } catch (\Throwable $e) {
                // Exceptions are an enhancement; the event itself is already saved.
            }
        }

        private static function deleteEvent(int $id): void
        {
            $db = self::db();
            if (!$db || $id <= 0) {
                self::redirect(['mev_tab' => 'events', 'mev_error' => 'generic']);
            }
            try {
                $db->prepare('DELETE FROM modo_event_exceptions WHERE event_id = :id')->execute([':id' => $id]);
                $db->prepare('DELETE FROM modo_events WHERE id = :id')->execute([':id' => $id]);
            } catch (\Throwable $e) {
                self::redirect(['mev_tab' => 'events', 'mev_error' => 'generic']);
            }

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_events.delete', 'event:' . $id);
            }
            self::purgeCache();
            self::redirect(['mev_tab' => 'events', 'mev_deleted' => '1']);
        }

        private static function saveCategory(): void
        {
            $db = self::db();
            if (!$db) {
                self::redirect(['mev_tab' => 'categories', 'mev_error' => 'generic']);
            }

            $id = (int) ($_POST['mev_id'] ?? 0);
            $name = trim((string) ($_POST['category_name'] ?? ''));
            if ($name === '') {
                self::redirect(['mev_tab' => 'categories', 'mev_error' => 'required']);
            }
            $slugInput = trim((string) ($_POST['category_slug'] ?? ''));
            if ($slugInput === '') {
                $slugInput = $name;
            }
            $slug = self::uniqueSlug('modo_event_categories', self::slugify($slugInput), $id);
            $color = self::safeColor((string) ($_POST['category_color'] ?? ''), '');

            try {
                if ($id > 0) {
                    $stmt = $db->prepare('UPDATE modo_event_categories SET slug = :s, name = :n, color = :c WHERE id = :id');
                    $stmt->execute([':s' => $slug, ':n' => $name, ':c' => $color, ':id' => $id]);
                } else {
                    $stmt = $db->prepare('INSERT INTO modo_event_categories (slug, name, color) VALUES (:s, :n, :c)');
                    $stmt->execute([':s' => $slug, ':n' => $name, ':c' => $color]);
                }
            } catch (\Throwable $e) {
                self::redirect(['mev_tab' => 'categories', 'mev_error' => 'generic']);
            }

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_events.category.save', 'category:' . ($id > 0 ? $id : $slug));
            }
            self::purgeCache();
            self::redirect(['mev_tab' => 'categories', 'mev_saved' => '1']);
        }

        private static function deleteCategory(int $id): void
        {
            $db = self::db();
            if (!$db || $id <= 0) {
                self::redirect(['mev_tab' => 'categories', 'mev_error' => 'generic']);
            }
            try {
                $db->prepare('UPDATE modo_events SET category_id = NULL WHERE category_id = :id')->execute([':id' => $id]);
                $db->prepare('DELETE FROM modo_event_categories WHERE id = :id')->execute([':id' => $id]);
            } catch (\Throwable $e) {
                self::redirect(['mev_tab' => 'categories', 'mev_error' => 'generic']);
            }

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_events.category.delete', 'category:' . $id);
            }
            self::purgeCache();
            self::redirect(['mev_tab' => 'categories', 'mev_deleted' => '1']);
        }

        private static function saveSettings(): void
        {
            $dateFormat = trim(strip_tags((string) ($_POST['date_format'] ?? 'd.m.Y')));
            $timeFormat = trim(strip_tags((string) ($_POST['time_format'] ?? 'H:i')));
            $map = [
                'date_format' => $dateFormat !== '' ? self::limitText($dateFormat, 40) : 'd.m.Y',
                'time_format' => $timeFormat !== '' ? self::limitText($timeFormat, 40) : 'H:i',
                'first_day'   => ($_POST['first_day'] ?? '1') === '0' ? '0' : '1',
                'color'       => self::safeColor((string) ($_POST['color'] ?? ''), '#2563eb'),
                'ics_enabled' => isset($_POST['ics_enabled']) ? '1' : '0',
            ];
            foreach ($map as $key => $value) {
                self::setOpt($key, $value);
            }

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_events.settings', self::ID);
            }
            self::purgeCache();
            self::redirect(['mev_tab' => 'settings', 'mev_saved' => '1']);
        }

        private static function purgeCache(): void
        {
            if (class_exists('\Core\PageCache')) {
                try {
                    \Core\PageCache::purge();
                } catch (\Throwable $e) {
                    // Cache purge is best effort.
                }
            }
        }

        // ---------------------------------------------------------------------
        // Admin: data helpers
        // ---------------------------------------------------------------------

        public static function getEventById(int $id): ?array
        {
            $db = self::db();
            if (!$db || $id <= 0) {
                return null;
            }
            try {
                $stmt = $db->prepare("SELECT e.*, c.name AS category_name, c.color AS category_color, c.slug AS category_slug
                    FROM modo_events e
                    LEFT JOIN modo_event_categories c ON c.id = e.category_id
                    WHERE e.id = :id LIMIT 1");
                $stmt->execute([':id' => $id]);
                $row = $stmt->fetch();
            } catch (\Throwable $e) {
                return null;
            }
            if (!$row) {
                return null;
            }
            $row['recurrence_data'] = self::decodeRecurrence(isset($row['recurrence']) ? (string) $row['recurrence'] : null);
            $row['exceptions'] = self::getExceptions($id);
            return $row;
        }

        /** @return array<int,array<string,mixed>> */
        private static function getCategories(): array
        {
            $db = self::db();
            if (!$db) {
                return [];
            }
            try {
                return $db->query('SELECT * FROM modo_event_categories ORDER BY name ASC, id ASC')->fetchAll() ?: [];
            } catch (\Throwable $e) {
                return [];
            }
        }

        /**
         * @return array{rows:array<int,array<string,mixed>>,total:int}
         */
        private static function fetchAdminEvents(string $view, string $q, int $page, int $perPage): array
        {
            $db = self::db();
            if (!$db) {
                return ['rows' => [], 'total' => 0];
            }

            $where = $view === 'draft' ? "e.status = 'draft'" : "e.status = 'published'";
            $params = [];
            if ($q !== '') {
                $where .= ' AND (e.title LIKE :q OR e.slug LIKE :q OR e.location_name LIKE :q OR e.description LIKE :q)';
                $params[':q'] = '%' . $q . '%';
            }

            try {
                $stmt = $db->prepare("SELECT e.*, c.name AS category_name, c.color AS category_color, c.slug AS category_slug
                    FROM modo_events e
                    LEFT JOIN modo_event_categories c ON c.id = e.category_id
                    WHERE {$where}
                    ORDER BY e.start_at ASC, e.id ASC
                    LIMIT 2000");
                $stmt->execute($params);
                $rows = $stmt->fetchAll() ?: [];
            } catch (\Throwable $e) {
                return ['rows' => [], 'total' => 0];
            }

            $now = self::nowSite();
            $hardMax = $now->modify('+2 years');
            $hardMin = $now->modify('-2 years');
            $prepared = [];

            foreach ($rows as $row) {
                $next = self::expandEvent($row, $now, $hardMax);
                $last = self::expandEvent($row, $hardMin, $now);

                if ($view === 'draft') {
                    $prepared[] = [
                        'event'      => $row,
                        'occurrence' => $next[0] ?? $last[count($last) - 1] ?? null,
                        'sort_ts'    => (int) strtotime((string) ($row['updated_at'] ?? $row['start_at'] ?? 'now')),
                    ];
                    continue;
                }

                if ($view === 'upcoming') {
                    $occurrence = $next[0] ?? null;
                    if ($occurrence === null) {
                        $rawStart = self::parseLocal((string) ($row['start_at'] ?? ''), self::eventTimezone($row));
                        if ($rawStart && $rawStart->getTimestamp() > $now->getTimestamp()) {
                            $occurrence = [
                                'event'    => $row,
                                'start'    => $rawStart,
                                'end'      => self::parseLocal((string) ($row['end_at'] ?? ''), self::eventTimezone($row)) ?: $rawStart,
                                'all_day'  => ((int) ($row['all_day'] ?? 0)) === 1,
                                'timezone' => self::eventTimezone($row),
                            ];
                        }
                    }
                    if ($occurrence !== null) {
                        $prepared[] = [
                            'event'      => $row,
                            'occurrence' => $occurrence,
                            'sort_ts'    => $occurrence['start']->getTimestamp(),
                        ];
                    }
                    continue;
                }

                // Past
                $occurrence = $last !== [] ? $last[count($last) - 1] : null;
                if ($occurrence === null) {
                    // Older records outside the two-year query horizon still
                    // belong in the admin archive.
                    $tz = self::eventTimezone($row);
                    $rawStart = self::parseLocal((string) ($row['start_at'] ?? ''), $tz);
                    $rawEnd = self::parseLocal((string) ($row['end_at'] ?? ''), $tz) ?: $rawStart;
                    if ($rawStart && $rawEnd && $rawEnd->getTimestamp() < $now->getTimestamp()) {
                        $occurrence = [
                            'event'    => $row,
                            'start'    => $rawStart,
                            'end'      => $rawEnd,
                            'all_day'  => ((int) ($row['all_day'] ?? 0)) === 1,
                            'timezone' => $tz,
                        ];
                    }
                }
                if ($occurrence !== null) {
                    $prepared[] = [
                        'event'      => $row,
                        'occurrence' => $occurrence,
                        'sort_ts'    => $occurrence['start']->getTimestamp(),
                    ];
                }
            }

            usort($prepared, static function (array $a, array $b) use ($view): int {
                return in_array($view, ['past', 'draft'], true)
                    ? ($b['sort_ts'] <=> $a['sort_ts'])
                    : ($a['sort_ts'] <=> $b['sort_ts']);
            });

            $total = count($prepared);
            $offset = max(0, ($page - 1) * $perPage);
            $paged = array_slice($prepared, $offset, $perPage);

            return ['rows' => $paged, 'total' => $total];
        }

        private static function uniqueSlug(string $table, string $slug, int $excludeId = 0): string
        {
            $table = $table === 'modo_event_categories' ? 'modo_event_categories' : 'modo_events';
            $db = self::db();
            if (!$db) {
                return $slug;
            }

            $base = $slug !== '' ? $slug : 'event';
            $candidate = $base;
            $i = 2;
            while ($i < 1000) {
                try {
                    $stmt = $db->prepare("SELECT id FROM {$table} WHERE slug = :s LIMIT 1");
                    $stmt->execute([':s' => $candidate]);
                    $found = $stmt->fetchColumn();
                } catch (\Throwable $e) {
                    return $candidate;
                }
                if ($found === false || (int) $found === $excludeId) {
                    return $candidate;
                }
                $candidate = $base . '-' . $i;
                $i++;
            }
            return $base . '-' . bin2hex(random_bytes(2));
        }

        private static function normaliseSlug(string $value): string
        {
            $value = strtolower(trim($value));
            $value = (string) preg_replace('/[^a-z0-9_-]+/', '-', $value);
            return trim($value, '-');
        }

        private static function slugify(string $text): string
        {
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
            $map = [
                'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n',
                'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
                'Ą' => 'a', 'Ć' => 'c', 'Ę' => 'e', 'Ł' => 'l', 'Ń' => 'n',
                'Ó' => 'o', 'Ś' => 's', 'Ź' => 'z', 'Ż' => 'z',
                'ß' => 'ss', 'æ' => 'ae', 'ø' => 'o', 'å' => 'a',
            ];
            $text = strtr($text, $map);
            $text = function_exists('iconv') ? (string) @iconv('UTF-8', 'ASCII//TRANSLIT', $text) : $text;
            $text = strtolower($text);
            $text = (string) preg_replace('/[^a-z0-9]+/', '-', $text);
            $text = trim($text, '-');
            return $text !== '' ? $text : 'event';
        }

        private static function toBool(mixed $value): bool
        {
            if (is_bool($value)) {
                return $value;
            }
            if (!is_scalar($value)) {
                return false;
            }
            return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
        }

        private static function safeColor(string $value, string $fallback = '#2563eb'): string
        {
            $value = trim($value);
            return preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1 ? strtolower($value) : $fallback;
        }

        private static function safeHttpUrl(string $value): string
        {
            $value = trim($value);
            if ($value === '') {
                return '';
            }
            if (preg_match('#^https?://#i', $value) === 1) {
                return $value;
            }
            if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
                return $value;
            }
            return '';
        }

        private static function sanitizeRichHtml(string $html): string
        {
            if (trim($html) === '') {
                return '';
            }

            // Drop executable elements together with their contents before
            // applying the tag allow-list.
            $html = (string) preg_replace('#<(script|style|iframe|object|embed|template)\b[^>]*>.*?</\1>#is', '', $html);

            $allowed = '<p><br><strong><em><b><i><u><ul><ol><li><a><h2><h3><h4><blockquote><code><pre><img><span><hr>';
            $html = strip_tags($html, $allowed);
            $html = (string) preg_replace('/\s(on[a-z]+|srcdoc|formaction)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);

            // Re-check URL attributes after entity decoding: an attacker could
            // otherwise hide "javascript:" behind a numeric entity.
            $html = (string) preg_replace_callback(
                '/\b(href|src)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i',
                static function (array $m): string {
                    $attribute = strtolower((string) $m[1]);
                    $raw = (string) ($m[3] ?? '');
                    if ($raw === '' && isset($m[4]) && (string) $m[4] !== '') {
                        $raw = (string) $m[4];
                    }
                    if ($raw === '' && isset($m[5]) && (string) $m[5] !== '') {
                        $raw = (string) $m[5];
                    }
                    $decoded = html_entity_decode($raw, ENT_QUOTES, 'UTF-8');
                    if (preg_match('#^\s*(?:javascript|vbscript|data)\s*:#i', $decoded) === 1) {
                        return $attribute . '="#"';
                    }
                    return $m[0];
                },
                $html
            );

            return $html;
        }

        private static function plainText(string $html, int $limit = 0): string
        {
            $html = (string) preg_replace('#<(script|style|iframe|object|embed|template)\b[^>]*>.*?</\1>#is', '', $html);
            $text = strip_tags($html);
            $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));
            if ($limit > 0 && self::textLength($text) > $limit) {
                $text = self::textCut($text, $limit) . '…';
            }
            return $text;
        }

        private static function textLength(string $text): int
        {
            return function_exists('mb_strlen') ? (int) mb_strlen($text, 'UTF-8') : strlen($text);
        }

        private static function textCut(string $text, int $limit): string
        {
            return function_exists('mb_substr') ? (string) mb_substr($text, 0, $limit, 'UTF-8') : substr($text, 0, $limit);
        }

        private static function limitText(string $text, int $limit): string
        {
            return self::textLength($text) > $limit ? self::textCut($text, $limit) : $text;
        }

        private static function e(string $value): string
        {
            return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        }

        private static function queryString(string $key, string $default = ''): string
        {
            $value = $_GET[$key] ?? null;
            return is_scalar($value) ? (string) $value : $default;
        }

        private static function queryInt(string $key, int $default = 0): int
        {
            $value = $_GET[$key] ?? null;
            return is_numeric($value) ? (int) $value : $default;
        }

        private static function adminUrl(array $params = []): string
        {
            $params = array_merge(['id' => self::ID], $params);
            return 'plugins.php?' . http_build_query($params);
        }

        private static function redirect(array $params): void
        {
            if (!headers_sent()) {
                header('Location: ' . self::adminUrl($params));
                exit;
            }
        }

        private static function icsUrl(int $eventId, bool $all = false): string
        {
            $base = class_exists('\Core\Router')
                ? (string) \Core\Router::getSiteUrl()
                : (function_exists('get_site_url') ? (string) get_site_url() : '/');
            $base = rtrim($base, '/');
            $query = $all || $eventId <= 0
                ? 'modo_events_ics=all'
                : 'modo_events_ics=event&id=' . $eventId;
            return ($base !== '' ? $base : '') . '/?' . $query;
        }

        private static function calendarUrl(string $month): string
        {
            $query = $_GET;
            unset($query['mev_month']);
            if ($month !== '') {
                $query['mev_month'] = $month;
            }
            $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
            $path = '/' . ltrim($path, '/');
            $qs = http_build_query($query);
            return $path . ($qs !== '' ? '?' . $qs : '');
        }

        /** @return array<int,string> */
        private static function weekdayLabels(int $firstDay): array
        {
            if (self::$language === 'pl') {
                $labels = ['pon.', 'wt.', 'śr.', 'czw.', 'pt.', 'sob.', 'niedz.'];
            } else {
                $labels = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
            }
            return $firstDay === 1 ? $labels : array_merge([$labels[6]], array_slice($labels, 0, 6));
        }

        /** @return array<int,string> */
        private static function weekdayFullLabels(int $firstDay): array
        {
            if (self::$language === 'pl') {
                $labels = ['poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota', 'niedziela'];
            } else {
                $labels = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
            }
            return $firstDay === 1 ? $labels : array_merge([$labels[6]], array_slice($labels, 0, 6));
        }

        /** @return array<int,string> */
        private static function monthLabels(): array
        {
            if (self::$language === 'pl') {
                return ['styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];
            }
            return ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        }

        private static function recurrenceLabel(array $recurrence): string
        {
            $key = 'rec_' . ($recurrence['freq'] ?? 'none');
            $label = self::t($key);
            if (($recurrence['interval'] ?? 1) > 1) {
                $label .= ' ×' . (int) $recurrence['interval'];
            }
            return $label;
        }

        // ---------------------------------------------------------------------
        // Admin: rendering
        // ---------------------------------------------------------------------

        public static function renderAdmin(): void
        {
            if (!class_exists('\Core\Auth')) {
                return;
            }

            $canEvents = \Core\Auth::can('manage_pages');
            $canSettings = \Core\Auth::can('manage_settings');
            if (!$canEvents && !$canSettings) {
                echo '<div class="card"><p>' . self::e(self::t('no_access')) . '</p></div>';
                return;
            }

            $tab = self::queryString('mev_tab', 'events');
            $eventTabs = ['events', 'edit', 'categories', 'help'];
            if (!in_array($tab, array_merge($eventTabs, ['settings']), true)) {
                $tab = 'events';
            }
            if (in_array($tab, $eventTabs, true) && !$canEvents) {
                $tab = 'settings';
            }
            if ($tab === 'settings' && !$canSettings) {
                $tab = 'events';
            }

            $csrf = class_exists('\Core\Security') ? \Core\Security::generateCsrfToken() : '';

            $notice = '';
            $noticeType = 'success';
            if (isset($_GET['mev_saved'])) {
                $notice = self::t('saved');
            } elseif (isset($_GET['mev_deleted'])) {
                $notice = self::t('deleted');
            } elseif (isset($_GET['mev_error'])) {
                $code = self::queryString('mev_error');
                $allowed = ['csrf', 'no_access', 'required', 'generic'];
                $notice = in_array($code, $allowed, true) ? self::t('err_' . $code) : self::t('error_generic');
                $noticeType = 'error';
            }

            echo '<div class="page-header mev-admin-header">';
            echo '<div><h1 class="page-title">' . self::e(self::t('plugin_name')) . '</h1>';
            echo '<p class="mev-admin-subtitle">' . self::e(self::t('plugin_desc')) . '</p></div>';
            echo '<span class="mev-admin-version">v' . self::VERSION . '</span>';
            echo '</div>';

            echo '<nav class="mev-admin-tabs" aria-label="' . self::e(self::t('plugin_name')) . '">';
            $tabs = [];
            if ($canEvents) {
                $tabs['events'] = self::t('tab_events');
                $tabs['edit'] = (self::queryInt('mev_id') > 0 && $tab === 'edit')
                    ? self::t('tab_edit')
                    : self::t('tab_add');
                $tabs['categories'] = self::t('tab_categories');
            }
            if ($canSettings) {
                $tabs['settings'] = self::t('tab_settings');
            }
            if ($canEvents) {
                $tabs['help'] = self::t('tab_help');
            }
            foreach ($tabs as $key => $label) {
                $active = $tab === $key || ($key === 'edit' && $tab === 'edit');
                echo '<a class="mev-tab' . ($active ? ' is-active' : '') . '" href="'
                    . self::e(self::adminUrl(['mev_tab' => $key])) . '"'
                    . ($active ? ' aria-current="page"' : '') . '>' . self::e($label) . '</a>';
            }
            echo '</nav>';

            if ($notice !== '') {
                echo '<div class="mev-notice mev-notice--' . self::e($noticeType) . '" role="'
                    . ($noticeType === 'error' ? 'alert' : 'status') . '">' . self::e($notice) . '</div>';
            }

            switch ($tab) {
                case 'edit':
                    self::renderEventForm($csrf);
                    break;
                case 'categories':
                    self::renderCategories($csrf);
                    break;
                case 'settings':
                    self::renderSettings($csrf);
                    break;
                case 'help':
                    self::renderHelp();
                    break;
                default:
                    self::renderEvents($csrf);
                    break;
            }

            self::renderAdminScript();
        }

        private static function renderEvents(string $csrf): void
        {
            $view = self::queryString('mev_view', 'upcoming');
            if (!in_array($view, ['upcoming', 'past', 'draft'], true)) {
                $view = 'upcoming';
            }
            $q = trim(self::queryString('mev_q'));
            $page = max(1, self::queryInt('mev_p', 1));
            $perPage = 20;

            $data = self::fetchAdminEvents($view, $q, $page, $perPage);
            $rows = $data['rows'];
            $total = $data['total'];
            $pages = max(1, (int) ceil($total / $perPage));

            $baseParams = ['mev_tab' => 'events', 'mev_view' => $view, 'mev_q' => $q];

            echo '<div class="mev-toolbar">';
            echo '<div class="mev-subtabs">';
            foreach (['upcoming' => 'filter_upcoming', 'past' => 'filter_past', 'draft' => 'filter_draft'] as $key => $label) {
                echo '<a class="mev-subtab' . ($view === $key ? ' is-active' : '') . '" href="'
                    . self::e(self::adminUrl(['mev_tab' => 'events', 'mev_view' => $key, 'mev_q' => $q])) . '">'
                    . self::e(self::t($label)) . '</a>';
            }
            echo '</div>';
            echo '<a class="btn btn-primary" href="' . self::e(self::adminUrl(['mev_tab' => 'edit'])) . '">+ ' . self::e(self::t('new_event')) . '</a>';
            echo '</div>';

            echo '<form method="get" action="plugins.php" class="mev-search">';
            echo '<input type="hidden" name="id" value="' . self::ID . '">';
            echo '<input type="hidden" name="mev_tab" value="events">';
            echo '<input type="hidden" name="mev_view" value="' . self::e($view) . '">';
            echo '<label class="mev-sr-only" for="mev-q">' . self::e(self::t('search')) . '</label>';
            echo '<input class="form-control" type="search" id="mev-q" name="mev_q" value="' . self::e($q) . '" placeholder="' . self::e(self::t('search_placeholder')) . '">';
            echo '<button class="btn btn-secondary" type="submit">' . self::e(self::t('search')) . '</button>';
            if ($q !== '') {
                echo '<a class="btn btn-secondary" href="' . self::e(self::adminUrl(['mev_tab' => 'events', 'mev_view' => $view])) . '">' . self::e(self::t('reset')) . '</a>';
            }
            echo '</form>';

            if ($rows === []) {
                echo '<div class="card mev-empty-admin"><p>' . self::e(self::t('no_events_admin')) . '</p>';
                echo '<a class="btn btn-primary" href="' . self::e(self::adminUrl(['mev_tab' => 'edit'])) . '">+ ' . self::e(self::t('new_event')) . '</a></div>';
                return;
            }

            echo '<div class="table-container"><table class="pro-table mev-table"><thead><tr>';
            echo '<th>' . self::e(self::t('col_title')) . '</th>';
            echo '<th>' . self::e(self::t('col_date')) . '</th>';
            echo '<th>' . self::e(self::t('col_category')) . '</th>';
            echo '<th>' . self::e(self::t('col_status')) . '</th>';
            echo '<th class="mev-actions-col">' . self::e(self::t('col_actions')) . '</th>';
            echo '</tr></thead><tbody>';

            foreach ($rows as $row) {
                $event = $row['event'];
                $occurrence = $row['occurrence'];
                $eventId = (int) ($event['id'] ?? 0);
                $recurrence = self::decodeRecurrence(isset($event['recurrence']) ? (string) $event['recurrence'] : null);
                $categoryName = trim((string) ($event['category_name'] ?? ''));
                $categoryColor = self::safeColor((string) ($event['category_color'] ?? ''), '');

                echo '<tr>';
                echo '<td><strong><a href="' . self::e(self::adminUrl(['mev_tab' => 'edit', 'mev_id' => $eventId])) . '">'
                    . self::e((string) ($event['title'] ?? '')) . '</a></strong>';
                echo '<div class="mev-slug">' . self::e((string) ($event['slug'] ?? '')) . '</div>';
                if ($recurrence['freq'] !== 'none') {
                    echo '<div class="mev-recur-badge">&#8635; ' . self::e(self::recurrenceLabel($recurrence)) . '</div>';
                }
                echo '</td>';

                echo '<td>';
                if ($occurrence !== null) {
                    echo '<span class="mev-date-label">' . self::e(self::formatOccurrence($occurrence)) . '</span>';
                } else {
                    echo '<span class="mev-muted">—</span>';
                }
                echo '</td>';

                echo '<td>';
                if ($categoryName !== '') {
                    $style = $categoryColor !== '' ? ' style="--mev-cat:' . $categoryColor . '"' : '';
                    echo '<span class="mev-badge"' . $style . '>' . self::e($categoryName) . '</span>';
                } else {
                    echo '<span class="mev-muted">—</span>';
                }
                echo '</td>';

                $status = (string) ($event['status'] ?? 'published');
                echo '<td><span class="mev-status mev-status--' . self::e($status) . '">'
                    . self::e(self::t('status_' . $status)) . '</span></td>';

                echo '<td class="mev-actions-col"><div class="mev-actions">';
                echo '<a class="btn btn-secondary" href="' . self::e(self::adminUrl(['mev_tab' => 'edit', 'mev_id' => $eventId])) . '">'
                    . self::e(self::t('edit')) . '</a>';
                echo '<form method="post" action="' . self::e(self::adminUrl(['mev_tab' => 'events'])) . '" class="mev-inline-form">';
                echo '<input type="hidden" name="csrf_token" value="' . self::e($csrf) . '">';
                echo '<input type="hidden" name="mev_action" value="delete_event">';
                echo '<input type="hidden" name="mev_id" value="' . $eventId . '">';
                echo '<button type="submit" class="btn btn-danger-ghost" data-mev-confirm="' . self::e(self::t('confirm_delete_event')) . '">'
                    . self::e(self::t('delete')) . '</button>';
                echo '</form>';
                echo '</div></td>';
                echo '</tr>';
            }

            echo '</tbody></table></div>';

            if ($pages > 1) {
                echo '<nav class="mev-pagination" aria-label="' . self::e(self::t('pagination')) . '">';
                if ($page > 1) {
                    echo '<a class="btn btn-secondary" href="' . self::e(self::adminUrl(array_merge($baseParams, ['mev_p' => $page - 1]))) . '">&larr; ' . self::e(self::t('prev')) . '</a>';
                }
                echo '<span>' . self::e(sprintf(self::t('page_of'), $page, $pages)) . '</span>';
                if ($page < $pages) {
                    echo '<a class="btn btn-secondary" href="' . self::e(self::adminUrl(array_merge($baseParams, ['mev_p' => $page + 1]))) . '">' . self::e(self::t('next')) . ' &rarr;</a>';
                }
                echo '</nav>';
            }
        }

        private static function renderEventForm(string $csrf): void
        {
            $id = self::queryInt('mev_id');
            $event = $id > 0 ? self::getEventById($id) : null;
            if ($id > 0 && $event === null) {
                echo '<div class="card"><p>' . self::e(self::t('event_not_found')) . '</p></div>';
                return;
            }

            $event = $event ?? [];
            $recurrence = $event['recurrence_data'] ?? self::decodeRecurrence(null);
            $exceptions = $event['exceptions'] ?? [];

            $startDefault = self::nowSite()->modify('+1 day')->setTime(10, 0);
            $startValue = !empty($event['start_at'])
                ? (self::normaliseDateTime((string) $event['start_at']) ?: $startDefault->format('Y-m-d H:i:s'))
                : $startDefault->format('Y-m-d H:i:s');
            $endValue = !empty($event['end_at'])
                ? (self::normaliseDateTime((string) $event['end_at']) ?: '')
                : $startDefault->modify('+1 hour')->format('Y-m-d H:i:s');

            $value = static function (string $key, string $default = '') use ($event): string {
                return (string) ($event[$key] ?? $default);
            };
            $inputDate = static function (string $value): string {
                return str_replace(' ', 'T', substr($value, 0, 16));
            };

            $currentTimezone = $value('timezone', self::siteTimezoneName());
            if (!in_array($currentTimezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
                $currentTimezone = self::siteTimezoneName();
            }

            echo '<form method="post" action="' . self::e(self::adminUrl(['mev_tab' => 'edit', 'mev_id' => $id])) . '" class="mev-form">';
            echo '<input type="hidden" name="csrf_token" value="' . self::e($csrf) . '">';
            echo '<input type="hidden" name="mev_action" value="save_event">';
            echo '<input type="hidden" name="mev_id" value="' . $id . '">';

            echo '<div class="card mev-form-card">';
            echo '<h2 class="mev-section-title">' . self::e($id > 0 ? self::t('tab_edit') : self::t('tab_add')) . '</h2>';

            echo '<div class="mev-form-grid">';
            echo '<div class="form-group mev-span-2"><label class="form-label" for="mev-title">' . self::e(self::t('title')) . ' *</label>';
            echo '<input class="form-control" type="text" id="mev-title" name="title" required value="' . self::e($value('title')) . '"></div>';

            echo '<div class="form-group"><label class="form-label" for="mev-slug">' . self::e(self::t('slug')) . '</label>';
            echo '<input class="form-control" type="text" id="mev-slug" name="slug" value="' . self::e($value('slug')) . '" placeholder="' . self::e(self::t('slug_hint')) . '"></div>';

            echo '<div class="form-group"><label class="form-label" for="mev-status">' . self::e(self::t('status')) . '</label>';
            echo '<select class="form-control" id="mev-status" name="status">';
            foreach (['published', 'draft'] as $status) {
                echo '<option value="' . $status . '"' . ($value('status', 'published') === $status ? ' selected' : '') . '>'
                    . self::e(self::t('status_' . $status)) . '</option>';
            }
            echo '</select></div>';

            echo '<div class="form-group mev-span-2"><label class="form-label" for="mev-description">' . self::e(self::t('description')) . '</label>';
            echo '<textarea class="form-control" id="mev-description" name="description" rows="8">' . self::e($value('description')) . '</textarea>';
            echo '<small class="mev-help">' . self::e(self::t('description_hint')) . '</small></div>';

            echo '<div class="form-group"><label class="form-label" for="mev-start">' . self::e(self::t('start')) . ' *</label>';
            echo '<input class="form-control" type="datetime-local" id="mev-start" name="start_at" value="' . self::e($inputDate($startValue)) . '" required></div>';

            echo '<div class="form-group"><label class="form-label" for="mev-end">' . self::e(self::t('end')) . '</label>';
            echo '<input class="form-control" type="datetime-local" id="mev-end" name="end_at" value="' . self::e($endValue !== '' ? $inputDate($endValue) : '') . '"></div>';

            echo '<div class="form-group"><label class="form-check"><input type="checkbox" name="all_day" value="1"'
                . (!empty($event['all_day']) ? ' checked' : '') . '> <span>' . self::e(self::t('all_day')) . '</span></label></div>';

            echo '<div class="form-group"><label class="form-label" for="mev-timezone">' . self::e(self::t('timezone')) . '</label>';
            echo '<select class="form-control" id="mev-timezone" name="timezone">';
            foreach (\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC) as $tz) {
                echo '<option value="' . self::e($tz) . '"' . ($tz === $currentTimezone ? ' selected' : '') . '>' . self::e($tz) . '</option>';
            }
            echo '</select></div>';
            echo '</div>'; // grid

            echo '<h3 class="mev-section-subtitle">' . self::e(self::t('location_heading')) . '</h3>';
            echo '<div class="mev-form-grid">';
            echo '<div class="form-group"><label class="form-label" for="mev-location-name">' . self::e(self::t('location_name')) . '</label>';
            echo '<input class="form-control" type="text" id="mev-location-name" name="location_name" value="' . self::e($value('location_name')) . '"></div>';
            echo '<div class="form-group"><label class="form-label" for="mev-location-address">' . self::e(self::t('location_address')) . '</label>';
            echo '<input class="form-control" type="text" id="mev-location-address" name="location_address" value="' . self::e($value('location_address')) . '"></div>';
            echo '<div class="form-group"><label class="form-label" for="mev-lat">' . self::e(self::t('latitude')) . '</label>';
            echo '<input class="form-control" type="number" step="any" min="-90" max="90" id="mev-lat" name="lat" value="' . self::e($value('lat')) . '"></div>';
            echo '<div class="form-group"><label class="form-label" for="mev-lng">' . self::e(self::t('longitude')) . '</label>';
            echo '<input class="form-control" type="number" step="any" min="-180" max="180" id="mev-lng" name="lng" value="' . self::e($value('lng')) . '"></div>';
            echo '<div class="form-group"><label class="form-label" for="mev-organizer">' . self::e(self::t('organizer')) . '</label>';
            echo '<input class="form-control" type="text" id="mev-organizer" name="organizer" value="' . self::e($value('organizer')) . '"></div>';
            echo '<div class="form-group"><label class="form-label" for="mev-url">' . self::e(self::t('url')) . '</label>';
            echo '<input class="form-control" type="url" id="mev-url" name="url" value="' . self::e($value('url')) . '" placeholder="https://"></div>';
            echo '<div class="form-group"><label class="form-label" for="mev-image">' . self::e(self::t('image')) . '</label>';
            echo '<input class="form-control" type="text" id="mev-image" name="image" value="' . self::e($value('image')) . '" placeholder="/uploads/..."></div>';
            echo '<div class="form-group"><label class="form-label" for="mev-category">' . self::e(self::t('category')) . '</label>';
            echo '<select class="form-control" id="mev-category" name="category_id"><option value="0">' . self::e(self::t('none')) . '</option>';
            $selectedCategory = (int) $value('category_id', '0');
            foreach (self::getCategories() as $category) {
                $categoryId = (int) ($category['id'] ?? 0);
                echo '<option value="' . $categoryId . '"' . ($categoryId === $selectedCategory ? ' selected' : '') . '>'
                    . self::e((string) ($category['name'] ?? '')) . '</option>';
            }
            echo '</select></div>';
            echo '</div>'; // grid

            echo '<h3 class="mev-section-subtitle">' . self::e(self::t('recurrence')) . '</h3>';
            echo '<div class="mev-form-grid">';
            echo '<div class="form-group"><label class="form-label" for="mev-recurrence-freq">' . self::e(self::t('recurrence')) . '</label>';
            echo '<select class="form-control" id="mev-recurrence-freq" name="recurrence_freq" data-mev-recurrence-freq>';
            foreach (['none', 'daily', 'weekly', 'monthly', 'yearly'] as $freq) {
                echo '<option value="' . $freq . '"' . ($recurrence['freq'] === $freq ? ' selected' : '') . '>'
                    . self::e(self::t('rec_' . $freq)) . '</option>';
            }
            echo '</select></div>';

            echo '<div class="form-group"><label class="form-label" for="mev-recurrence-interval">' . self::e(self::t('interval')) . '</label>';
            echo '<input class="form-control" type="number" min="1" max="365" id="mev-recurrence-interval" name="recurrence_interval" value="'
                . (int) $recurrence['interval'] . '">';
            echo '<small class="mev-help">' . self::e(self::t('interval_hint')) . '</small></div>';

            echo '<fieldset class="form-group mev-span-2 mev-weekdays" data-mev-weekdays>';
            echo '<legend class="form-label">' . self::e(self::t('weekdays')) . '</legend>';
            echo '<div class="mev-weekday-grid">';
            $weekdayKeys = [1 => 'weekday_mon', 2 => 'weekday_tue', 3 => 'weekday_wed', 4 => 'weekday_thu', 5 => 'weekday_fri', 6 => 'weekday_sat', 7 => 'weekday_sun'];
            foreach ($weekdayKeys as $day => $labelKey) {
                echo '<label class="form-check"><input type="checkbox" name="weekdays[]" value="' . $day . '"'
                    . (in_array($day, $recurrence['weekdays'], true) ? ' checked' : '') . '> <span>'
                    . self::e(self::t($labelKey)) . '</span></label>';
            }
            echo '</div><small class="mev-help">' . self::e(self::t('weekdays_hint')) . '</small></fieldset>';

            echo '<div class="form-group" data-mev-until><label class="form-label" for="mev-recurrence-until">' . self::e(self::t('until')) . '</label>';
            echo '<input class="form-control" type="date" id="mev-recurrence-until" name="recurrence_until" value="'
                . self::e((string) ($event['recurrence_until'] ?? '')) . '">';
            echo '<small class="mev-help">' . self::e(self::t('until_hint')) . '</small></div>';
            echo '</div>'; // grid

            echo '<h3 class="mev-section-subtitle">' . self::e(self::t('exceptions')) . '</h3>';
            echo '<div class="form-group"><label class="form-label" for="mev-exceptions">' . self::e(self::t('exceptions')) . '</label>';
            echo '<textarea class="form-control" id="mev-exceptions" name="exceptions" rows="4" placeholder="2026-12-24">'
                . self::e(implode("\n", array_map('strval', $exceptions))) . '</textarea>';
            echo '<small class="mev-help">' . self::e(self::t('exceptions_hint')) . '</small></div>';

            echo '<div class="mev-form-actions">';
            echo '<button type="submit" class="btn btn-primary">' . self::e(self::t('save')) . '</button>';
            echo '<a class="btn btn-secondary" href="' . self::e(self::adminUrl(['mev_tab' => 'events'])) . '">' . self::e(self::t('cancel')) . '</a>';
            if ($id > 0) {
                if (self::opt('ics_enabled', '1') === '1') {
                    echo '<a class="btn btn-secondary" href="' . self::e(self::icsUrl($id)) . '">' . self::e(self::t('ics_export')) . '</a>';
                }
                echo '<button type="submit" class="btn btn-danger-ghost mev-delete-event" name="mev_delete_event" value="1" data-mev-confirm="'
                    . self::e(self::t('confirm_delete_event')) . '">' . self::e(self::t('delete_event')) . '</button>';
            }
            echo '</div>';

            if ($id > 0) {
                echo '<p class="mev-help mev-meta-line">'
                    . self::e(self::t('created')) . ': ' . self::e((string) ($event['created_at'] ?? '—'))
                    . ' &middot; ' . self::e(self::t('updated')) . ': ' . self::e((string) ($event['updated_at'] ?? '—'))
                    . '</p>';
            }

            echo '</div></form>';
        }

        private static function renderCategories(string $csrf): void
        {
            $editId = self::queryInt('mev_cat');
            $editing = null;
            if ($editId > 0) {
                foreach (self::getCategories() as $category) {
                    if ((int) ($category['id'] ?? 0) === $editId) {
                        $editing = $category;
                        break;
                    }
                }
            }

            $categories = self::getCategories();
            $counts = [];
            $db = self::db();
            if ($db) {
                try {
                    $stmt = $db->query('SELECT category_id, COUNT(*) AS total FROM modo_events WHERE category_id IS NOT NULL GROUP BY category_id');
                    foreach ($stmt->fetchAll() ?: [] as $countRow) {
                        $counts[(int) ($countRow['category_id'] ?? 0)] = (int) ($countRow['total'] ?? 0);
                    }
                } catch (\Throwable $e) {
                    // Counts are optional.
                }
            }

            echo '<div class="mev-categories-layout">';
            echo '<div class="card mev-form-card">';
            echo '<h2 class="mev-section-title">' . self::e($editing ? self::t('edit_category') : self::t('new_category')) . '</h2>';
            echo '<form method="post" action="' . self::e(self::adminUrl(['mev_tab' => 'categories'])) . '">';
            echo '<input type="hidden" name="csrf_token" value="' . self::e($csrf) . '">';
            echo '<input type="hidden" name="mev_action" value="save_category">';
            echo '<input type="hidden" name="mev_id" value="' . (int) ($editing['id'] ?? 0) . '">';

            echo '<div class="form-group"><label class="form-label" for="mev-cat-name">' . self::e(self::t('category_name')) . ' *</label>';
            echo '<input class="form-control" type="text" id="mev-cat-name" name="category_name" required value="'
                . self::e((string) ($editing['name'] ?? '')) . '"></div>';

            echo '<div class="form-group"><label class="form-label" for="mev-cat-slug">' . self::e(self::t('category_slug')) . '</label>';
            echo '<input class="form-control" type="text" id="mev-cat-slug" name="category_slug" value="'
                . self::e((string) ($editing['slug'] ?? '')) . '" placeholder="' . self::e(self::t('slug_hint')) . '"></div>';

            echo '<div class="form-group"><label class="form-label" for="mev-cat-color">' . self::e(self::t('category_color')) . '</label>';
            echo '<input class="form-control mev-color-input" type="color" id="mev-cat-color" name="category_color" value="'
                . self::e(self::safeColor((string) ($editing['color'] ?? ''), '#2563eb')) . '"></div>';

            echo '<div class="mev-form-actions">';
            echo '<button type="submit" class="btn btn-primary">' . self::e(self::t('save_category')) . '</button>';
            if ($editing) {
                echo '<a class="btn btn-secondary" href="' . self::e(self::adminUrl(['mev_tab' => 'categories'])) . '">' . self::e(self::t('cancel')) . '</a>';
            }
            echo '</div></form></div>';

            echo '<div class="card mev-list-card">';
            if ($categories === []) {
                echo '<p class="mev-empty-admin">' . self::e(self::t('no_categories')) . '</p>';
            } else {
                echo '<div class="table-container"><table class="pro-table mev-table"><thead><tr>';
                echo '<th>' . self::e(self::t('category_name')) . '</th>';
                echo '<th>' . self::e(self::t('category_slug')) . '</th>';
                echo '<th>' . self::e(self::t('category_events')) . '</th>';
                echo '<th class="mev-actions-col">' . self::e(self::t('col_actions')) . '</th>';
                echo '</tr></thead><tbody>';
                foreach ($categories as $category) {
                    $categoryId = (int) ($category['id'] ?? 0);
                    $color = self::safeColor((string) ($category['color'] ?? ''), '#2563eb');
                    echo '<tr>';
                    echo '<td><span class="mev-color-dot" style="background:' . $color . '"></span> '
                        . self::e((string) ($category['name'] ?? '')) . '</td>';
                    echo '<td><code>' . self::e((string) ($category['slug'] ?? '')) . '</code></td>';
                    echo '<td>' . (int) ($counts[$categoryId] ?? 0) . '</td>';
                    echo '<td class="mev-actions-col"><div class="mev-actions">';
                    echo '<a class="btn btn-secondary" href="' . self::e(self::adminUrl(['mev_tab' => 'categories', 'mev_cat' => $categoryId])) . '">'
                        . self::e(self::t('edit')) . '</a>';
                    echo '<form method="post" action="' . self::e(self::adminUrl(['mev_tab' => 'categories'])) . '" class="mev-inline-form">';
                    echo '<input type="hidden" name="csrf_token" value="' . self::e($csrf) . '">';
                    echo '<input type="hidden" name="mev_action" value="delete_category">';
                    echo '<input type="hidden" name="mev_id" value="' . $categoryId . '">';
                    echo '<button type="submit" class="btn btn-danger-ghost" data-mev-confirm="' . self::e(self::t('confirm_delete_category')) . '">'
                        . self::e(self::t('delete')) . '</button>';
                    echo '</form></div></td>';
                    echo '</tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '</div></div>';
        }

        private static function renderSettings(string $csrf): void
        {
            $dateFormat = self::opt('date_format', 'd.m.Y');
            $timeFormat = self::opt('time_format', 'H:i');
            $firstDay = self::opt('first_day', '1');
            $color = self::safeColor(self::opt('color'));
            $ics = self::opt('ics_enabled', '1');

            $now = self::nowSite();
            $dateExample = $now->format($dateFormat);
            $timeExample = $now->format($timeFormat);

            echo '<form method="post" action="' . self::e(self::adminUrl(['mev_tab' => 'settings'])) . '" class="card mev-form-card mev-settings-card">';
            echo '<input type="hidden" name="csrf_token" value="' . self::e($csrf) . '">';
            echo '<input type="hidden" name="mev_action" value="save_settings">';
            echo '<h2 class="mev-section-title">' . self::e(self::t('settings_title')) . '</h2>';

            echo '<div class="mev-form-grid">';
            echo '<div class="form-group"><label class="form-label" for="mev-date-format">' . self::e(self::t('date_format')) . '</label>';
            echo '<input class="form-control" type="text" id="mev-date-format" name="date_format" value="' . self::e($dateFormat) . '">';
            echo '<small class="mev-help">' . self::e(self::t('date_format_hint')) . ' (' . self::e($dateExample) . ')</small></div>';

            echo '<div class="form-group"><label class="form-label" for="mev-time-format">' . self::e(self::t('time_format')) . '</label>';
            echo '<input class="form-control" type="text" id="mev-time-format" name="time_format" value="' . self::e($timeFormat) . '">';
            echo '<small class="mev-help">' . self::e(self::t('time_format_hint')) . ' (' . self::e($timeExample) . ')</small></div>';

            echo '<div class="form-group"><label class="form-label" for="mev-first-day">' . self::e(self::t('first_day')) . '</label>';
            echo '<select class="form-control" id="mev-first-day" name="first_day">';
            echo '<option value="1"' . ($firstDay === '1' ? ' selected' : '') . '>' . self::e(self::t('first_day_monday')) . '</option>';
            echo '<option value="0"' . ($firstDay === '0' ? ' selected' : '') . '>' . self::e(self::t('first_day_sunday')) . '</option>';
            echo '</select></div>';

            echo '<div class="form-group"><label class="form-label" for="mev-color">' . self::e(self::t('accent_color')) . '</label>';
            echo '<input class="form-control mev-color-input" type="color" id="mev-color" name="color" value="' . self::e($color) . '">';
            echo '<small class="mev-help">' . self::e(self::t('accent_color_hint')) . '</small></div>';
            echo '</div>';

            echo '<div class="form-group"><label class="form-check"><input type="checkbox" name="ics_enabled" value="1"'
                . ($ics === '1' ? ' checked' : '') . '> <span>' . self::e(self::t('ics_enabled')) . '</span></label>';
            echo '<small class="mev-help">' . self::e(self::t('ics_enabled_hint')) . '</small></div>';

            echo '<p class="mev-help"><strong>' . self::e(self::t('site_timezone')) . ':</strong> '
                . self::e(self::siteTimezoneName()) . '</p>';

            echo '<div class="mev-form-actions"><button type="submit" class="btn btn-primary">'
                . self::e(self::t('save_settings')) . '</button></div>';
            echo '</form>';
        }

        private static function renderHelp(): void
        {
            echo '<div class="card mev-help-card">';
            echo '<h2 class="mev-section-title">' . self::e(self::t('help_title')) . '</h2>';

            echo '<h3 class="mev-section-subtitle">' . self::e(self::t('help_shortcode')) . '</h3>';
            echo '<p>' . self::e(self::t('help_shortcode_desc')) . '</p>';
            echo '<pre class="mev-code"><code>[modo_events view="list" limit="10" category="koncerty" upcoming="1"]</code></pre>';
            echo '<table class="pro-table mev-help-table"><thead><tr><th>' . self::e(self::t('help_arg')) . '</th><th>'
                . self::e(self::t('help_value')) . '</th></tr></thead><tbody>';
            foreach ([
                ['view', self::t('help_arg_view')],
                ['limit', self::t('help_arg_limit')],
                ['category', self::t('help_arg_category')],
                ['upcoming', self::t('help_arg_upcoming')],
                ['month', self::t('help_arg_month')],
            ] as $arg) {
                echo '<tr><td><code>' . self::e($arg[0]) . '</code></td><td>' . self::e($arg[1]) . '</td></tr>';
            }
            echo '</tbody></table>';

            echo '<h3 class="mev-section-subtitle">' . self::e(self::t('help_functions')) . '</h3>';
            echo '<pre class="mev-code"><code>echo modo_events([\'view\' =&gt; \'grid\', \'limit\' =&gt; 6]);' . "\n"
                . 'echo modo_events_calendar([\'category\' =&gt; \'koncerty\']);' . "\n"
                . '$event = modo_event(12);</code></pre>';

            echo '<h3 class="mev-section-subtitle">' . self::e(self::t('help_ics')) . '</h3>';
            $allUrl = self::icsUrl(0, true);
            echo '<p>' . self::e(self::t('help_ics_desc')) . '</p>';
            echo '<pre class="mev-code"><code>' . self::e($allUrl) . '</code></pre>';
            echo '<pre class="mev-code"><code>' . self::e(self::icsUrl(12)) . '</code></pre>';

            echo '<h3 class="mev-section-subtitle">' . self::e(self::t('help_recurrence')) . '</h3>';
            echo '<p>' . self::e(self::t('help_recurrence_desc')) . '</p>';

            echo '<h3 class="mev-section-subtitle">' . self::e(self::t('help_notes')) . '</h3>';
            echo '<p>' . self::e(self::t('help_notes_desc')) . '</p>';
            echo '</div>';
        }

        private static function renderAdminScript(): void
        {
            ?>
            <script>
            (function () {
                document.querySelectorAll('[data-mev-confirm]').forEach(function (btn) {
                    btn.addEventListener('click', function (event) {
                        if (!window.confirm(btn.getAttribute('data-mev-confirm') || '')) {
                            event.preventDefault();
                        }
                    });
                });

                var freq = document.querySelector('[data-mev-recurrence-freq]');
                if (freq) {
                    var form = freq.form;
                    var weekdays = form.querySelector('[data-mev-weekdays]');
                    var until = form.querySelector('[data-mev-until]');
                    var update = function () {
                        var value = freq.value;
                        if (weekdays) { weekdays.hidden = value !== 'weekly'; }
                        if (until) { until.hidden = value === 'none'; }
                    };
                    freq.addEventListener('change', update);
                    update();
                }
            })();
            </script>
            <?php
        }

        // ---------------------------------------------------------------------
        // i18n
        // ---------------------------------------------------------------------

        private static function loadLanguage(): void
        {
            $locale = 'pl';
            if (class_exists('\Core\I18n')) {
                $locale = defined('IN_ADMIN') && IN_ADMIN === true
                    ? \Core\I18n::getAdminLocale()
                    : \Core\I18n::getLocale();
            }
            $locale = substr(strtolower((string) $locale), 0, 2);
            self::$language = in_array($locale, ['pl', 'en'], true) ? $locale : 'pl';
            $file = __DIR__ . '/assets/lang/' . self::$language . '.php';
            if (is_file($file)) {
                $dict = include $file;
                self::$dictionary = is_array($dict) ? $dict : [];
            } else {
                self::$dictionary = [];
            }
        }

        public static function t(string $key): string
        {
            if (self::$dictionary === null) {
                self::loadLanguage();
            }
            return (string) (self::$dictionary[$key] ?? $key);
        }
    }

    ModoEvents::init();
}

if (!function_exists('modo_events')) {
    /**
     * Renders the events shortcode from a template.
     *
     * @param array<string,mixed> $args
     */
    function modo_events(array $args = []): string
    {
        return ModoEvents::renderShortcode($args);
    }
}

if (!function_exists('modo_events_calendar')) {
    /**
     * Renders a monthly calendar.
     *
     * @param array<string,mixed> $args
     */
    function modo_events_calendar(array $args = []): string
    {
        return ModoEvents::renderCalendarShortcode($args);
    }
}

if (!function_exists('modo_event')) {
    /**
     * Returns one event as an array (with decoded recurrence and exceptions).
     *
     * @return array<string,mixed>|null
     */
    function modo_event(int $id): ?array
    {
        return ModoEvents::getEventById($id);
    }
}

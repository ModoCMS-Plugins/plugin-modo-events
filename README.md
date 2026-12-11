# Modo Events

[English version](README.en.md)

**Kalendarz wydarzeń** dla Modo CMS 3.x: lista, siatka i miesięczny kalendarz,
wydarzenia cykliczne z wyjątkami, kategorie, eksport ICS, dane strukturalne
JSON-LD oraz panel administracyjny w stylu Modo CMS. Wszystkie assety są lokalne
— wtyczka nie korzysta z CDN ani Composera.

Repozytorium: [ModoCMS-Plugins/plugin-modo-events](https://github.com/ModoCMS-Plugins/plugin-modo-events)

☕ Wsparcie: [ko-fi.com/multicolorplugins](https://ko-fi.com/multicolorplugins)

---

## 1. Instalacja

1. Pobierz repozytorium (**Code → Download ZIP**) albo sklonuj je.
2. Skopiuj **zawartość** archiwum do katalogu `plugins/modo-events/` w instalacji Modo CMS:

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

3. W panelu otwórz **Wtyczki → Wtyczki** i włącz **Modo Events**.
4. Otwórz **Wtyczki → Wydarzenia**, aby dodać wydarzenie, kategorie i ustawienia.
5. Wstaw `[modo_events]` w treści strony lub wpisu (albo użyj funkcji szablonu).
6. Wyczyść cache stron (Panel → Cache), jeśli jest włączony.

Wymagania: PHP 8.0+, Modo CMS 3.0+, rozszerzenia `pdo_sqlite` i najlepiej
`mbstring`.

---

## 2. Funkcje

- trzy widoki frontendu: lista, siatka i miesięczny kalendarz,
- wydarzenia jednorazowe i cykliczne (codziennie, co tydzień, co miesiąc, co rok),
- interwał, wybór dni tygodnia i data końcowa cyklu,
- wyjątki od cyklu (konkretne daty pomijane),
- obsługa stref czasowych i zmiany czasu (DST) — godzina lokalna wydarzenia
  pozostaje ta sama,
- kategorie z kolorem i filtrowaniem po slugu,
- eksport ICS pojedynczego wydarzenia lub całego kalendarza,
- dane strukturalne `schema.org/Event` (JSON-LD) bez duplikatów,
- dostępny kalendarz (tabela, `caption`, `scope`, nawigacja klawiaturą),
- statusy `published` / `draft`, wyszukiwanie i paginacja w panelu,
- ustawienia formatu daty/godziny, pierwszego dnia tygodnia, koloru i ICS,
- polski i angielski interfejs,
- zero zależności zewnętrznych.

---

## 3. Shortcode

```text
[modo_events view="list" limit="10" category="koncerty" upcoming="1"]
```

| Argument | Domyślnie | Znaczenie |
| --- | --- | --- |
| `view` | `list` | `list`, `grid` lub `calendar`. |
| `limit` | `10` | Maksymalna liczba pozycji (0 = bez limitu, maks. 100). |
| `category` | — | Slug kategorii, np. `koncerty`. |
| `upcoming` | `1` | `1` = tylko nadchodzące, `0` = również minione (horyzont 2 lat). |
| `month` | bieżący | Miesiąc kalendarza `YYYY-MM` (opcjonalnie). |

Przykłady:

```text
[modo_events view="grid" limit="6"]

[modo_events view="calendar" category="koncerty"]

[modo_events view="list" upcoming="0" limit="20"]
```

W widoku kalendarza strzałki ‹ › przełączają miesiąc; wybrany miesiąc jest
zapisywany w parametrze `mev_month`, więc nawigacja działa bez JavaScriptu.

---

## 4. Funkcje szablonu

W plikach motywu możesz użyć:

```php
<?php echo modo_events(['view' => 'grid', 'limit' => 6]); ?>

<?php echo modo_events_calendar(['category' => 'koncerty']); ?>

<?php
$event = modo_event(12); // array|null
if ($event) {
    echo htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8');
}
?>
```

`modo_event()` zwraca rekord wydarzenia wraz z polami `category_name`,
`category_color`, `recurrence_data` i `exceptions`.

Assety CSS/JS są dołączane automatycznie, gdy shortcode lub funkcja zostanie
użyta na stronie.

---

## 5. Panel administracyjny

Zakładki:

- **Wydarzenia** — lista nadchodzących, minionych i szkiców, wyszukiwanie,
  paginacja, edycja i usuwanie,
- **Dodaj / Edytuj** — tytuł, slug, opis HTML, początek i koniec, całodniowość,
  strefa czasowa, miejsce, współrzędne, organizator, URL, obraz, kategoria,
  status, cykliczność i wyjątki,
- **Kategorie** — nazwa, slug, kolor, liczba wydarzeń,
- **Ustawienia** — format daty i godziny, pierwszy dzień tygodnia, kolor
  akcentu, włączanie eksportu ICS,
- **Pomoc** — shortcode, funkcje szablonu i adresy ICS.

Uprawnienia:

- wydarzenia i kategorie: `manage_pages`,
- ustawienia: `manage_settings`.

Każda operacja zapisu i usuwania jest chroniona tokenem CSRF. Po zapisie panel
przekierowuje z komunikatem (PRG). Po zmianie danych cache stron jest czyszczony.

---

## 6. Cykliczność i wyjątki

W formularzu wydarzenia wybierz:

- częstotliwość: brak / codziennie / co tydzień / co miesiąc / co rok,
- interwał (co ile jednostek),
- dni tygodnia (dla cykliczności tygodniowej),
- datę końcową „Powtarzaj do” (włącznie),
- listę wyjątków — po jednej dacie `YYYY-MM-DD` w wierszu.

Zasady:

- obliczenia odbywają się w strefie czasowej wydarzenia, a prezentacja w strefie
  czasowej strony (`Core\Config::getString('timezone')`),
- godzina lokalna jest zachowywana przy zmianie czasu (np. 09:00 pozostaje 09:00),
- miesiące bez danego dnia są clampowane (31 stycznia → 28/29 lutego),
- rok przestępny jest obsługiwany (29 lutego → 28 lutego w latach nieprzestępnych),
- horyzont zapytań to **2 lata w przód i w tył**; cykle bez daty końcowej są
  nadal ograniczane do tego horyzontu,
- daty z listy wyjątków są pomijane zarówno w widokach, jak i w ICS (`EXDATE`).

---

## 7. Eksport ICS

Po włączeniu w ustawieniach dostępne są adresy:

```text
/?modo_events_ics=all
/?modo_events_ics=event&id=12
```

Odpowiedź ma nagłówki `Content-Type: text/calendar; charset=utf-8` oraz
`Content-Disposition: attachment`. Tekst jest escapowany zgodnie z RFC 5545,
a długie linie są łamane. Wydarzenia cykliczne otrzymują `RRULE`, wyjątki
`EXDATE`. Kalendarz zbiorczy zawiera maksymalnie 2000 opublikowanych wydarzeń.

Eksport obsługiwany jest na hooku `plugins_loaded`, zanim router wyśle
jakikolwiek output.

---

## 8. JSON-LD

Widoki listy, siatki i kalendarza emitują dane `schema.org/Event` w formacie
JSON-LD. Każde wydarzenie jest emitowane najwyżej raz na żądanie, nawet jeśli
występuje wiele razy w wyniku cykliczności lub na kilku shortcode’ach.

---

## 9. Dane i odinstalowanie

Wtyczka tworzy tabele:

- `modo_events` — wydarzenia,
- `modo_event_categories` — kategorie,
- `modo_event_exceptions` — wyjątki cykli.

Wersja schematu jest przechowywana w `settings` pod kluczem
`mev_schema_version`. Ustawienia mają prefiks `mev_` w tabeli `settings`.

Dezaktywacja wtyczki **nie usuwa danych**. Aby usunąć je całkowicie, usuń
powyższe tabele oraz wpisy `mev_*` z tabeli `settings`.

---

## 10. Ograniczenia

- brak osobnej publicznej strony wydarzenia — wydarzenia prezentują się w
  shortcode’ach i funkcjach szablonu; link „Strona wydarzenia” prowadzi do
  adresu URL podanego w formularzu,
- zapytania frontendu pobierają maksymalnie 2000 kandydatów i mają horyzont
  2 lat; przy bardzo dużych zbiorach warto filtrować po kategorii,
- eksport ICS nie zawiera bloków `VTIMEZONE` — godziny są konwertowane do UTC,
- w ICS reguły miesięczne/roczne są zapisane jako standardowe `RRULE`; klient
  kalendarza może pominąć np. 31 dzień w krótszym miesiącu, podczas gdy widok
  wtyczki clampuje datę do ostatniego dnia miesiąca,
- brak integracji z zewnętrznymi kalendarzami (Google/Outlook) poza standardowym
  plikiem ICS,
- brak osobnych tłumaczeń wydarzeń dla stron wielojęzycznych,
- brak importu ICS.

---

## Inspiracja

- **Events Calendar** — **risingisland**, [repo](https://github.com/GetSimpleCMS-CE-plugins/plugin-Events_Calendar). Inspiracja funkcjonalna; implementacja dla Modo CMS została napisana od zera i nie kopiuje kodu oryginału.

## 11. Licencja

MIT — szczegóły w pliku [LICENSE](LICENSE).

# Modo SEO

[English version](README.en.md)

Wtyczka **SEO dla Modo CMS 3.x**: meta robots, słowo kluczowe, Twitter Cards,
schema.org JSON-LD oraz audyt treści zapisanej w bazie. Wszystko działa lokalnie
— bez CDN, bez zewnętrznych API i bez pobierania stron przez HTTP.

Repozytorium: [ModoCMS-Plugins/plugin-modo-seo](https://github.com/ModoCMS-Plugins/plugin-modo-seo)

☕ Wsparcie: [ko-fi.com/multicolorplugins](https://ko-fi.com/multicolorplugins)

---

## 1. Instalacja

1. Pobierz repozytorium (**Code → Download ZIP**) albo sklonuj je.
2. Skopiuj **zawartość** archiwum do katalogu `plugins/modo-seo/` w instalacji Modo CMS:

   ```text
   plugins/
   └── modo-seo/
       ├── modo-seo.php
       ├── plugin.json
       ├── assets/
       │   ├── admin.css
       │   └── lang/
       │       ├── pl.php
       │       └── en.php
       ├── tests/
       │   └── analyzer-test.php
       ├── README.md
       ├── README.en.md
       ├── CHANGELOG.md
       └── LICENSE
   ```

3. W panelu otwórz **Wtyczki → Wtyczki** i włącz **Modo SEO**.
4. Wejdź w **Wtyczki → Modo SEO** (lub ikonę w sekcji *Extensions*), aby
   skonfigurować wtyczkę i uruchomić audyt.
5. Wyczyść cache stron (Panel → Cache), jeśli jest włączony.

Wymagania: PHP 8.0+, Modo CMS 3.0+, SQLite 3.

---

## 2. Funkcje

### Edytor strony i wpisu

Panel **Modo SEO** pojawia się w kolumnie edytora (`admin-edit-form`):

- **słowo kluczowe** (focus keyword),
- **robots**: `index`/`noindex` + `follow`/`nofollow`,
- **typ schema** (`auto`, Article, BlogPosting, WebPage, NewsArticle),
- **tytuł, opis i obraz społecznościowy** (używane w Twitter Card i JSON-LD).

Dane trafiają do własnej tabeli `modo_seo_meta` — **nie zaśmiecają** core'owej
tabeli `page_meta` (pola niestandardowe). Zapis odbywa się na hooku
`admin-save-page`, z weryfikacją uprawnień i tokenu CSRF. Po zapisie wtyczka
czyści pełnostronicowy cache (`Core\PageCache::purge()`).

### Frontend (`theme_head`)

- `<meta name="robots">` — tylko gdy wartość różni się od `index,follow`,
- **Twitter Card** (`twitter:card`, `title`, `description`, `image`, `site`),
- **JSON-LD**: `BlogPosting`/`Article` dla wpisów, `WebPage` dla stron,
- meta weryfikacyjne Google (`google-site-verification`) i Bing (`msvalidate.01`).

JSON-LD jest kodowany z `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`, a
sekwencja `</` jest zamieniana na `<\/`, żeby nie przerwać znacznika
`<script>`.

### Audyt SEO

Zakładka **Audyt** ocenia strony i wpisy w skali **0–100** na podstawie treści
już zapisanej w bazie:

- długość tytułu i opisu meta,
- słowo kluczowe w tytule, opisie, slugu i pierwszym akapicie,
- liczba słów,
- struktura H1/H2/H3,
- linki wewnętrzne i zewnętrzne,
- obrazy bez tekstu alternatywnego,
- długość sluga.

Dla każdego dokumentu pokazywane są listy **zaliczone / ostrzeżenia / problemy**,
ocena, data analizy, średnia oraz filtry i paginacja. Przycisk **Skanuj wszystkie**
przelicza oceny i zapisuje je wraz z `analyzed_at`. Audyt nie wykonuje żadnych
żądań HTTP.

### Widget pulpitu

Na pulpicie (dla użytkowników z `manage_pages`) pojawia się karta ze średnią
oceną i trzema najsłabszymi stronami.

### Ustawienia

- domyślne `robots`,
- profil Twitter/X,
- domyślny typ schema,
- kody weryfikacji Google i Bing,
- typy treści objęte audytem,
- progi oceny (dobry / ostrzeżenie).

Ustawienia są zapisywane w tabeli `settings` z prefiksem `mseo_` i odczytywane
jednym zapytaniem (`SELECT key, value FROM settings WHERE key GLOB 'mseo_*'`),
z cache w pamięci na czas żądania.

---

## 3. Uprawnienia i bezpieczeństwo

| Obszar | Wymagane uprawnienie |
| --- | --- |
| Ustawienia wtyczki | `manage_settings` |
| Panel SEO w edytorze | `manage_pages` |
| Audyt i skanowanie | `manage_pages` |
| Widget pulpitu | `manage_pages` |

Każdy POST (ustawienia, skan, zapis pól SEO) weryfikuje token CSRF przez
`Core\Security::verifyCsrfToken()`. Wszystkie dane wyjściowe są escapowane
(`htmlspecialchars`, `ENT_QUOTES`, `UTF-8`). Operacje administracyjne trafiają do
`Core\Audit`.

Po zapisie ustawień i skanowaniu stosowany jest **redirect-after-post** z
flagą `mseo_notice` (np. `&mseo_notice=saved`).

---

## 4. Hooks i integracja

Wtyczka używa natywnego `Core\Hooks`:

| Hook | Przeznaczenie |
| --- | --- |
| `plugins_loaded` | utworzenie/aktualizacja tabeli `modo_seo_meta` |
| `admin_head` | arkusz `assets/admin.css` |
| `admin-edit-form` | panel SEO w edytorze |
| `admin-save-page` | zapis pól SEO |
| `admin_dashboard_widgets` | widget pulpitu |
| `theme_head` | robots, Twitter Card, JSON-LD, weryfikacja |

Adresy assetów są budowane przez `Core\Router::getBaseSubdirectory()` — wtyczka
działa także w instalacji w podkatalogu.

Modo 3.2 sprawdza w `admin/page-edit.php` istnienie globalnej klasy `Hooks`
przed odpaleniem `admin-edit-form`. Wtyczka tworzy alias `Class_alias('\Core\Hooks', 'Hooks')`,
dzięki czemu panel w edytorze działa bez modyfikowania rdzenia.

---

## 5. Dane i odinstalowanie

Wtyczka tworzy jedną tabelę:

```sql
CREATE TABLE modo_seo_meta (
    page_id INTEGER PRIMARY KEY REFERENCES pages(id) ON DELETE CASCADE,
    focus_keyword TEXT,
    robots TEXT DEFAULT 'index,follow',
    og_title TEXT,
    og_description TEXT,
    og_image TEXT,
    schema_type TEXT,
    score INTEGER,
    analyzed_at DATETIME
);
```

Wersja schematu jest przechowywana w `settings` jako `mseo_schema_version`.
Usunięcie strony kaskadowo usuwa jej wpis SEO (`ON DELETE CASCADE`).

Dezaktywacja wtyczki niczego nie usuwa. Pełne odinstalowanie: usuń katalog
`plugins/modo-seo/`, tabelę `modo_seo_meta` oraz klucze `mseo_*` z tabeli
`settings`.

---

## 6. Znane ograniczenia

- **Canonical i Open Graph** są emitowane przez rdzeń Modo (`Core\frontend.php`
  → `theme_head()`). Wtyczka **nie duplikuje** tych znaczników. Pola
  *social title/description/image* (kolumny `og_*` w tabeli) są wykorzystywane
  w Twitter Card i JSON-LD, ale **nie nadpisują** core'owych `og:*`. Wynika to
  z braku filtra SEO payload w rdzeniu i z zakazu modyfikowania core.
- Audyt to **heurystyka** oparta na zapisanej treści, a nie audyt Lighthouse.
  Nie sprawdza Core Web Vitals, nagłówków HTTP ani faktycznego indeksowania.
- Ocena nie jest liczona automatycznie przy każdym zapisie; uruchom
  **Skanuj wszystkie**, aby odświeżyć wyniki.
- Widget i audyt wymagają wcześniejszego skanowania — do tego czasu średnia i
  oceny są puste.
- Strona `plugins.php` w rdzeniu wymaga `manage_settings`, więc zakładka audytu
  jest praktycznie dostępna dla administratorów; sam hook i widget respektują
  `manage_pages`.

---

## 7. Test

Test analizatora jest czystym PHP (bez PHPUnit i Composera):

```bash
php plugin-modo-seo/tests/analyzer-test.php
```

---

## Inspiracja

- **MetaRobots** — **Mike Henken**, [repo](https://github.com/GetSimpleCMS-CE-plugins/plugin-MetaRobots). Inspiracja funkcjonalna; implementacja dla Modo CMS została napisana od zera i nie kopiuje kodu oryginału.
- **BetterSEO** — **CE Team**, [repo](https://github.com/GetSimpleCMS-CE-plugins/plugin-BetterSEO). Inspiracja funkcjonalna; implementacja dla Modo CMS została napisana od zera i nie kopiuje kodu oryginału.

## 8. Licencja

MIT — szczegóły w pliku [LICENSE](LICENSE).

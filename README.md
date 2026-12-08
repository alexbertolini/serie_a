# Serie A Progression Tracker

A lightweight, self-contained PHP/MySQL web application for viewing Serie A point progression across matchdays with data sourced from Italian Wikipedia (`Classifica in divenire` tables).

## Features

* **Multi-season navigation (`?season=YYYY-YYYY`):** Switch across historical and current seasons (`1929-1930` onward).
* **Era-aware scoring & reference lines:**
  * **2-point win era (`<= 1993-1994`):** Chart Y-axis maximum scales to `matchdays * 2`, and the dashed grey *Media inglese* line plots `1` point per matchday.
  * **3-point win era (`>= 1994-1995`):** Chart Y-axis maximum scales to `matchdays * 3`, and the dashed grey *Media inglese* line plots `2` points per matchday.
* **Side-by-side layout:**
  * **Left:** Alphabetical club table with red-to-green point shading and sticky headers/team column. Hovering a club highlights its line on the chart.
  * **Right:** Mute Chart.js progression chart without legend, single-point hover tooltips, dotted interpolation across gaps (`spanGaps`), and a *Media inglese* reference line.
* **Automatic schema bootstrap & table prefixing:** Creates required tables (`<prefix>clubs`, `<prefix>progression_points`, `<prefix>sync_state`) automatically on first run and isolates tables using a configurable prefix (`sa_` by default).
* **Caching & HTTP 429 cooldown:** Caches Wikipedia wikitext under `./cache` and handles rate limits (`HTTP 429`) with a cooldown timer and automatic page refresh countdown.

## Requirements

* PHP 8.1+ with `pdo_mysql`, `curl`, and `json` (`mbstring` recommended)
* MySQL 5.7+ / MariaDB 10.3+
* Web server write permission on the app directory (or `./cache`) for wikitext caching

## Quick Setup

1. Clone or copy the files into your web root (or a subfolder).
2. Copy `config.example.php` to `config.php` and fill in your database credentials:

   ```bash
   cp config.example.php config.php
   ```

3. Open `index.php` in your browser (optionally passing `?season=2022-2023`). On first visit, the app creates the prefixed tables automatically and imports the season's progression data from Wikipedia.

## URL Parameters

* `?season=YYYY-YYYY` — Selects the championship season (defaults to `2026-2027`).
* `?season=YYYY-YYYY&sync_wiki=1` — Forces a fresh fetch from Italian Wikipedia for that season.

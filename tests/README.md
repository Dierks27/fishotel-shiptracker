# Letter tracking tests

Command-line only. Every script exits immediately when loaded over HTTP.

The six `letters-*-test.php` files are plain PHP and run in the CI gate (`.github/workflows/lint.yml`) together with the label-cost / supplies tests. The MySQL and WordPress scripts are deliberately not named `*-test.php`: they need a scratch database or a throwaway site, so they are run by hand. They use `letters-bootstrap.php`, not the shared `bootstrap.php`.

| Script | Needs | Covers |
|---|---|---|
| `php tests/letters-imb-test.php` | PHP | IMb encoder vs the four USPS-B-3200 Appendix C test vectors; input validation; the SVG redraws the exact bars at 203/300/600 dpi, and pitch, width and height stay within the USPS spec |
| `php tests/letters-logic-test.php` | PHP | MID/STID rules, IV-MTR scan normalization, opcode and mail-phase → status mapping, "likely delivered" timing (and never "delivered"), Addresses API v3 parsing (DPV Y/D/N, bad-address fallback), BCG password encryption |
| `php tests/letters-not-a-box-test.php` | PHP (uses `bootstrap.php`) | A letter is not a box: `get_effective_shipments()` ignores letters (a letter on a fulfillment order does not hide the combined box), `describe_order_shipments()` lists them under `letters[]`, `set_label_cost()` refuses them, `get_order_boxes()` skips them, add-tracking refuses `usps_letter`, only `usps` is promoted to EasyPost, removing a letter's shipment voids the letter |
| `php tests/letters-fixes-test.php` | PHP (runs itself once more with OpenSSL switched off) | Flags only with a verified IV-MTR and a letter it was asked about; opcode before mail phase, 517, PARS; Test IV-MTR connection fails on 404 and on no-data-with-a-message; serial counter seeded with `INSERT IGNORE` by activation and by the 1.4.0 → 1.5.0 upgrade; refresh token encrypted, nothing secret saved without OpenSSL; log without e-mail, escaped name, privacy eraser, no `raw_data` on `/track`; 203 dpi quiet zone; `.gitattributes`; the guards of the two by-hand scripts |
| `php tests/letters-status-test.php` | PHP (uses `bootstrap.php`) | The order status: a letter covers its order's sticker lines (never NULL = "everything"); the first print marks a fully covered Processing order Shipped, else a note; a reprint changes nothing; On hold / refunded left alone; final local scan (a later scan restarts, forward / return stops); counts as delivered 24 h on; auto-complete only when every line is delivered, from Processing / Shipped, with Auto-Complete on; a delivered box with no item list still covers its order; void after Shipped leaves it with a note |
| `php tests/letters-label-test.php` | PHP (uses `bootstrap.php`) | The label: USPS address lines (capitals, no punctuation, CITY ST ZIP+4, unit line), return address from the setting or WooCommerce's store address, 4 × 6 portrait page with the 6 × 4 layout turned on it, return address top-left ≥ 9 pt black, stamp box top-right kept blank, barcode directly above the name line, the block inside the 5 × 7 envelope's OCR read area and clear of the barcode clear zone, smaller type for a very long line, 203 dpi bar sizes in spec |
| `tests/letters-serial-mysql.php` | PHP with pcntl, plus an **empty scratch** MySQL/MariaDB database (it refuses any database with other tables or a WordPress site's options) | 20 processes × 50 allocations at once all get unique serials (1..1000); wrap 999999 → 1; skips serials used in the last 45 days; safe counter reset |
| `wp eval-file .../tests/letters-e2e-wp.php` | A **throwaway** WordPress + WooCommerce site with `define( 'FST_E2E_THROWAWAY', true );` in its wp-config.php (it refuses otherwise: it overwrites ShipTracker settings) | Full lifecycle with USPS HTTP mocked and mail captured: create, the letter covers the sticker line, first print → Shipped (and sticker + medication left Processing), reprint, void & regenerate, mark mailed + email, IV-MTR gating and test connection, scan-driven statuses, "likely delivered" email, completed 24 hours after the final local scan, bad address, no-scan and 14-day flags, resend, auto-mark-mailed on first scan, package tracking untouched, a letter is not a box (no cost, `letters[]` in REST, add-tracking refuses it, removing voids it) |

```bash
FST_TEST_DB_HOST=127.0.0.1 FST_TEST_DB_PORT=3306 FST_TEST_DB_USER=u FST_TEST_DB_PASS=p FST_TEST_DB_NAME=scratch php tests/letters-serial-mysql.php
```

`tests/` is never in an install zip (`.gitattributes`: `/tests export-ignore`). All names, addresses and numbers in the tests are invented.

These tests can't cover the following. Do them by hand (handoff checklist 5 and 6):

- Print a label on the RX106HD at 100% / actual size and scan the barcode with a phone IMb reader app.
- Mail 2–3 real letters and watch IV-MTR scans, statuses, emails and "Likely delivered" in WooCommerce > Status > Logs (source `shiptracker-letters`).

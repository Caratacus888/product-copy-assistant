# AI product copy assistant

A PHP app that writes product descriptions and SEO text for online shops in each client's own brand voice, checks the copy against fixed rules, and lets a person pick, fix and approve it before it goes to the client's WooCommerce shop.

Built as a concept for a digital agency with many ecommerce clients: one tool, a brand profile per client.

**[Try the browser demo](https://claude.ai/artifact/NMW2TDGQZ6Unij3StbNu8y)**: the same logic running in the browser, no install needed.

![The review screen: copy, checks with the problem highlighted, and shop and Google previews](docs/screenshot.png)

## The idea: AI writes, rules and a person decide

1. **Facts in.** One product, or a whole range from the client's filled-in spreadsheet template.
2. **AI writes two versions.** Claude writes a descriptive version and a short, punchy version of the title, short description, full description, SEO title and SEO description, in the client's brand voice, using only the facts it's given. The app then checks the SEO title and description lengths itself and shortens anything over the limit, because the AI doesn't always count characters accurately.
3. **Rules check both.** Fixed checks run on every version:
   - **Fail (can't be approved):** prices or offers in the copy, the client's banned words (health claims for food, medical claims for skincare), a missing allergen mention when the facts list allergens, empty fields.
   - **Warn (a person decides):** numbers that aren't in the product facts (possible invented specs), SEO title over 60 characters, SEO description outside 70 to 160 characters, short description over 40 words, exclamation marks for brands that don't use them.
4. **A person reviews.** They pick a version, see the problem words **highlighted** in the text, and can press **Suggest a fix** (Claude rewrites only the flagged sentences, then everything is checked again) or edit by hand. Copy that fails a check can't be approved. A review queue moves them from one product to the next, and every version is kept.
5. **Out to the shop.** **Send to shop** finds the product in the client's WooCommerce store by SKU and updates it through the REST API, including the Yoast SEO title and description. If it isn't in the shop yet, it's created as a hidden draft for the client to add a price and photos. Or export everything approved as a CSV that WooCommerce's product importer reads.

## Features

| | |
| --- | --- |
| **Client templates** | Each client gets a spreadsheet with a column for every fact their products usually have (Allergens and Ingredients for food, Age and Warning for toys). It opens in Excel or Google Sheets, and each column becomes a fact when it's imported. |
| **Batch import** | Import a filled-in template (or any CSV with sku and name columns), write copy for all the products in one go, then work through the review queue. |
| **Two versions** | Descriptive and short-and-punchy, both checked, so the reviewer picks rather than rewrites. |
| **Highlight and fix** | Flagged words are marked in the text. Suggest a fix rewrites just those sentences. |
| **Clients** | Add a client or change their voice and rules in the app. Waiting copy is re-checked straight away. |
| **Data** | Approval rate, how often people edit AI copy, which checks fail most per client, which version gets picked, and an estimate of time saved (with its assumptions stated). |
| **Send to shop** | Updates the WooCommerce product by SKU, or creates it as a hidden draft if it's new. Without shop keys it builds and logs the exact request but doesn't send it. |

## Example clients (fictional)

| Client | Sector | Rules |
| --- | --- | --- |
| Fellside Outdoor | Outdoor clothing | Hype words ("ultimate", "game-changer") give a warning; no exclamation marks |
| Marlow Pantry | Artisan food | Health claims are blocked; allergens must be mentioned if listed |
| Clearwell Skin | Skincare | Medical claims ("treats", "eczema", "clinically proven") are blocked |
| Little Fern Toys | Wooden toys | Absolute safety promises ("unbreakable", "100% safe") are blocked; safety warnings must be included if listed |

## Run it

Needs PHP 8.1+ with the PDO SQLite or MySQL extension and cURL.

```bash
cp .env.example .env          # optional: add keys (see below)
php -S localhost:8000 -t public
```

Open http://localhost:8000. With no keys it runs in **demo mode**: the eight sample products (four built in, four in the sample import file) use copy written in advance, so the whole flow can be shown without any setup. The skincare sample's descriptive version deliberately includes a medical claim so you can see the checks block it.

Settings in `.env`:

- `ANTHROPIC_API_KEY` – write copy live with Claude for any product, and use Claude for Suggest a fix.
- `DB_DSN`, `DB_USER`, `DB_PASS` – use MySQL instead of SQLite. The tables are created on first run.
- `WC_URL`, `WC_KEY`, `WC_SECRET` – a WooCommerce shop's REST API keys, to send approved copy for real.

## Tests

```bash
php tests/run.php
```

60 tests covering each check, the sample products' expected results, highlighting and fixing, reading the AI's replies (including rejecting incomplete ones), the CSV import, the database and the shop update.

## How it's built

- `src/Checks.php` – the fixed rules. The AI writes; these decide what can be approved. Each check also returns the exact words it found.
- `src/Highlight.php` – marks the flagged words, finds the sentences they're in, and applies fixes.
- `src/Prompt.php` – builds the instructions from the client's brand profile, and reads Claude's JSON replies.
- `src/Copywriter.php` – writes two versions and suggests fixes, with Claude or (in demo mode) the saved samples.
- `src/ClaudeClient.php` – calls the Anthropic Messages API with PHP's cURL. The API key stays in `.env`, never in the code.
- `src/WooClient.php` – finds a product by SKU and updates it through the WooCommerce REST API, or creates it as a draft.
- `src/Importer.php` – makes each client's spreadsheet template, and reads and validates filled-in files.
- `src/Repo.php` – database access with PDO and prepared statements. Works with MySQL or SQLite.
- `public/index.php` – handles the form actions; `templates/` holds the pages. Output is escaped and forms use a CSRF token.
- `demo/` – the browser version, built from the same data and styles (`python3 demo/build.py`).

The Claude and WooCommerce connections are written to their published APIs but haven't been run against a live account or shop here; demo mode and the simulated send cover the whole flow without them.

## What I'd add for a real client

- Pull products straight from the client's WooCommerce shop instead of a CSV.
- Log who approved what, and per-client prompt tuning based on the Data page.
- Run large batches in the background with a queue, rather than in one web request.
- User accounts, so clients can approve their own copy.

Built with Claude Code.

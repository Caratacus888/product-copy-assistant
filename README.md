# AI product copy assistant

A PHP app that writes product descriptions and SEO text for online shops in each client's own brand voice, then checks the copy against fixed rules before a person approves it and exports it to WooCommerce.

Built as a concept for a digital agency with many ecommerce clients: one tool, a brand profile per client.

**[Try the browser demo](https://claude.ai/artifact/NMW2TDGQZ6Unij3StbNu8y)**: the same logic running in the browser, no install needed.

![The review screen: generated copy, checks, and shop and Google previews](docs/screenshot.png)

## The idea: AI writes, rules and a person decide

1. **Facts in.** Someone enters the product's facts, one per line (size, materials, allergens and so on).
2. **AI writes.** Claude writes the title, short description, full description, SEO title and SEO description in the client's brand voice. It's told to use only the facts it's given.
3. **Rules check.** Fixed checks run on every version:
   - **Fail (can't be approved):** prices or offers in the copy, the client's banned words (health claims for food, medical claims for skincare), a missing allergen mention when the facts list allergens, empty fields.
   - **Warn (a person decides):** numbers that aren't in the product facts (possible invented specs), SEO title over 60 characters, SEO description outside 70 to 160 characters, short description over 40 words, exclamation marks for brands that don't use them.
4. **Person approves.** They can edit the copy and re-check it. Copy that fails a check can't be approved. Every version is kept.
5. **Export.** Approved copy downloads as a CSV that WooCommerce's product importer reads, with the description as HTML and Yoast SEO title and description fields.

## Example clients (fictional)

| Client | Sector | Rules |
| --- | --- | --- |
| Fellside Outdoor | Outdoor clothing | Hype words ("ultimate", "game-changer") give a warning; no exclamation marks |
| Marlow Pantry | Artisan food | Health claims are blocked; allergens must be mentioned if listed |
| Clearwell Skin | Skincare | Medical claims ("treats", "eczema", "clinically proven") are blocked |

Adding a client is a new brand profile: a voice description and a set of rules in `data/brands.json` (seeded into the database).

## Run it

Needs PHP 8.1+ with the PDO SQLite or MySQL extension and cURL.

```bash
cp .env.example .env          # optional: add ANTHROPIC_API_KEY to write copy live
php -S localhost:8000 -t public
```

Open http://localhost:8000. Without an API key it runs in **demo mode**: the three sample products use copy written in advance, so the checks and approval flow can be shown without any setup. One sample deliberately includes a medical claim so you can see the checks block it.

To use MySQL instead of SQLite, set `DB_DSN`, `DB_USER` and `DB_PASS` in `.env`. The tables are created on first run.

## Tests

```bash
php tests/run.php
```

17 tests covering each check, the sample products' expected results, reading the AI's reply (including rejecting a reply with no JSON) and the database.

## How it's built

- `src/Checks.php` – the fixed rules. The AI writes; these decide what can be approved.
- `src/Prompt.php` – builds the instructions from the client's brand profile, and reads Claude's JSON reply.
- `src/ClaudeClient.php` – calls the Anthropic Messages API with PHP's cURL. The API key stays in `.env`, never in the code.
- `src/Repo.php` – database access with PDO and prepared statements. Works with MySQL or SQLite.
- `public/index.php` – the pages: product list, review screen, add product, CSV export. Output is escaped and forms use a CSRF token.
- `demo/` – the browser version, built from the same data and styles (`python3 demo/build.py`).

## What I'd add for a real client

- Pull product facts straight from WooCommerce or the client's spreadsheet, and push approved copy back through the WooCommerce REST API instead of a CSV.
- Let account managers edit each client's voice and rules in the app, not a JSON file.
- Log who approved what, and track how often people edit the AI's copy, to see which clients' prompts need work.
- Batch mode for writing copy for a whole new range at once.

Built with Claude Code.

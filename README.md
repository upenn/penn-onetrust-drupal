# Penn OneTrust Implementation & Remediation

A Drupal module for the University of Pennsylvania. Its [companion WordPress plugin of the same name](https://github.com/upenn/penn-onetrust-wordpress) is a separate repository — both share the same embed engine, so a site behaves identically on either platform.

**What problem does it solve?** When OneTrust cookie auto-blocking is switched on for a Penn site, certain third-party embeds already on the page break or silently keep setting cookies: the OneTrust script can only block what loads *after* it, and some embed providers need a privacy-friendly URL to behave. This module (1) puts the OneTrust scripts where they must be — at the very top of the page head — and (2) finds and fixes the embeds that auto-blocking breaks, without touching anything a human should decide.

Written for **site owners and site administrators** — no coding is needed for anything described below. A short section for developers is at the end.

---

## What it does

1. **Injects the OneTrust cookie consent scripts** (banner + auto-blocking) as the first scripts in the page head.
2. **Audits your content** for embeds affected by auto-blocking: Vimeo, YouTube, Google Maps, Wistia, and Box (file/PDF) embeds — including embeds created through Drupal's *Remote video* media type.
3. **Automatically fixes the two safe cases** — and, if you enable it, adds visitor-facing placeholders around blocked iframe embeds.
4. **Reports everything it will not fix**, with plain-language guidance for each item.
5. **Logs every action** (what changed, where, when, and by whom) with one-click rollback.

**Report-only by default.** From the moment you install it until you explicitly switch to auto-fix mode, the module changes nothing on your site. It only reads and reports.

---

## What is fixed automatically vs. what needs a person

Every finding carries two labels: a **status** (whether the module can fix it) and a **severity** (what a visitor would lose if OneTrust blocks it before consent). The severity buckets answer the question owners actually care about: *"Will visitors lose something visible or functional?"*

| Severity bucket | What lands here |
|---|---|
| **Breaks embedded content** | Blocked embeds leave a visible blank area or missing media: video (YouTube, Vimeo, Panopto, Brightcove, Kaltura, Mediasite, TED, IBM/Ustream, Widen), audio/podcast (SoundCloud, Spotify, Simplecast, Acast, Pippa, Libsyn, Buzzsprout, Podbean, Apple Podcasts, Megaphone, Omny Studio, Transistor, Captivate), social (Twitter/X, Facebook, Instagram, AddToAny, Substack, Everwall), documents/data (Google Docs/Sheets/Drive, Box, Airtable, Smartsheet, Notion, Power BI, Infogram, Flipsnack, FlipHTML5, Speaker Deck), maps/tours/calendars (Google Maps, YouVisit, Google Calendar), and interactive widgets (Intercom, Padlet, Skedda, KnowledgeOwl, Wistia) |
| **May break a form or transaction** | The embed backs a workflow: reCAPTCHA (blocked reCAPTCHA usually means forms cannot be submitted), Pardot/Salesforce forms, Gravity Forms, Google Forms, Wufoo, Qualtrics, Constant Contact, Eventbrite registration, Stripe embedded checkout |
| **Needs review — provider unclear** | Frames the URL alone can't explain: about:blank and no-src helper frames, local/relative frames, and external embeds not yet in the catalog |

**Automatic fixes to stored content remain only the two safe URL rewrites**: YouTube embeds → `youtube-nocookie.com` and Vimeo embeds → DNT parameter. *Remote video* (oEmbed) media get the same rewrites at render time, with the stored URL untouched, and are consent-gated as they render (see [oEmbed media](#oembed-media-youtube-vimeo-remote-video)). Everything else is reported with severity-specific guidance for a human decision — gate behind consent, link out, or keep the embed unblocked.

Optionally, the settings page can also enable **blocked-content placeholders**. When enabled and auto-fix mode is active, applying fixes wraps manual iframe findings from the *Breaks embedded content* and *May break a form or transaction* buckets in a OneTrust-gated placeholder block. The original iframe `src` is moved to `data-src`, the iframe receives the configured `optanon-category-C0004`-style class, and visitors see a local message with a button that opens the OneTrust preference center. This follows OneTrust's custom common HTML pattern while keeping the markup generated, logged, and reversible by the module. The same setting also works on every page as it runs: any iframe OneTrust blocks after the page loads gets the placeholder instead of a blank box. That includes videos added by a theme's click-to-play player when the visitor presses play. UserWay accessibility widgets are deliberately skipped; they should be exempt from blocking instead of gated behind consent.

**Analytics and pure tagging are deliberately not reported** (Google Tag Manager noscript, DoubleClick/Floodlight, CrazyEgg, Snapchat pixels, SODAR, Trade Desk, and similar). Nothing visibly breaks when they're blocked, and reporting them would bury the findings owners need to act on. Two exceptions worth knowing: **UserWay** (accessibility widget) is flagged with guidance to *exempt* it from blocking rather than consent-gate it — hiding an accessibility tool behind a cookie wall is itself an accessibility barrier — and OneTrust's own scripts are never flagged.

The provider catalog lives in `src/Embed/ProviderCatalog.php` as plain data; sites and modules can extend it via `hook_penn_onetrust_embed_detector_info_alter()` without touching detection logic.

---

## Installation (Drupal 10 or 11)

1. Install the module with Composer (recommended) or by copying it in:
   - **Composer:** the module isn't on drupal.org or Packagist, so add this repository first, then require a tagged release:
     ```bash
     composer config repositories.penn_onetrust vcs https://github.com/upenn/penn-onetrust-drupal.git
     composer require penn/penn_onetrust:^1.2
     ```
     Composer needs read access to the repository (a GitHub token, or SSH with `git@github.com:upenn/penn-onetrust-drupal.git` as the URL). Later releases install with `composer update penn/penn_onetrust`. See [Versioning and releases](#versioning-and-releases).
   - **Copy:** put the `penn_onetrust` folder in your site's `modules/` directory (e.g. `modules/custom/penn_onetrust`). You'll need to replace the folder by hand to update.
2. Enable **Penn OneTrust Implementation & Remediation** on the Extend page (`/admin/modules`).
3. Go to **Configuration → System → Penn OneTrust** (`/admin/config/system/penn-onetrust`).
4. Check the **OneTrust domain script ID**. It is pre-filled with the university-wide ID, `019efefd-a67f-723b-a8f3-c265c8af6b83`, which every site on the upenn.edu domain shares. You don't need a separate ID for your site: change it only if OneTrust has issued your site its own. To try the banner before launch, see [Testing with the OneTrust test script](#testing-with-the-onetrust-test-script).
5. Click **Verify script order** guidance below — or simply visit a page on your site and check the audit report's "Script order" status.
6. Place the **Manage Cookies (OneTrust)** block in your footer (Block layout → Place block). This satisfies the university requirement for a "Manage Cookies" link on every page. (WordPress users: see the WordPress section.)

Permissions to assign (People → Permissions):
- *Administer Penn OneTrust settings* — configuration (administrators).
- *View Penn OneTrust reports* — the audit report and action log (compliance officers).
- *Run Penn OneTrust remediation* — apply fixes and roll back changes (administrators or trusted editors).

## Your first audit

1. Open **Reports → OneTrust embed audit** (`/admin/reports/penn-onetrust`).
2. Click **Run first scan**. Large sites run through Drupal's batch system with a progress bar.
3. Read the dashboard:
   - **Summary cards** — auto-fixable count plus the three severity buckets: *Breaks embedded content*, *May break a form or transaction*, *Needs review*, then the most common embed types.
   - **Findings table** — every embed with its location, status and severity chips, and an *Edit* link straight to the content.
   - **Status strip** — script ID configured? scripts first in head? mode?
4. Use **Export CSV** to share the list with content owners.
5. Click **Preview fixes** and expand *Planned change* on any finding to see the exact before/after URLs. Nothing is modified.

## Turning on automatic fixes

1. Review the preview, then switch **Mode** to *Auto-fix* on the settings page. If you want visitor-facing placeholders for blocked iframe embeds, enable **Blocked-content placeholders** and confirm the OneTrust category ID, usually `C0004`.
2. On the audit report, click **Apply fixes**. You will be asked to confirm; the batch processes all content.
3. Every content change creates a **new revision** (on revisionable content types) labeled "OneTrust remediation", and an entry in the **action log**.
4. Open the **Action log** tab to see what changed, when, and who ran it. Any single change can be **rolled back** with one click. If a human edited the content after the fix, the rollback politely refuses rather than overwrite their work — you restore from the revision history instead.

## oEmbed media (YouTube, Vimeo, Remote video)

*Remote video* media store only a URL. Drupal core builds the player when the page renders: an `<iframe class="media-oembed-content">` pointing at core's `/media/oembed` page, which in turn loads the provider's player. There is nothing in stored content to rewrite, so **Apply fixes** can't change them, and OneTrust on the page never sees the provider iframe inside core's frame.

In auto-fix mode, the module handles them as they render instead, with two settings under **Embed remediation** (both on by default):

- **Gate oEmbed media behind OneTrust consent.** Core's iframe is rendered with its `src` moved to `data-src` and the `optanon-category-C0004` class (the category set under *Blocked-content placeholders*), inside the same placeholder used for body-field embeds. Nothing loads, from core or the provider, until the visitor accepts that category. Visitors who decline see a button that opens the cookie preferences. This covers media in entity displays, Views, Layout Builder, and `<drupal-media>` embeds in text fields.
- **Rewrite oEmbed media at render time.** Inside core's frame, YouTube players load from `youtube-nocookie.com` and Vimeo players get the DNT parameter. On sites whose core is patched to call `hook_oembed_resource_data_alter()`, the fetched provider markup is rewritten too, which also covers custom players that print that markup themselves. Core caches fetched data, so run `drush cr` after changing this setting.

**Custom video players.** Some themes replace core's oEmbed output with their own player, for example a thumbnail that adds the YouTube iframe when the visitor presses play. The gate can't act on those, because core's iframe never renders. Instead, OneTrust's auto-blocking blocks the injected iframe. Turn on **Blocked-content placeholders** so visitors see the consent message rather than a blank box.

**Keep the regular YouTube URL in Remote video media.** Don't change it to `youtube-nocookie.com`. That domain isn't in core's list of oEmbed providers, so the Remote video field rejects it as not matching a known provider. This is a long-standing core limitation, discussed in [drupal.org issue #3043821](https://www.drupal.org/project/drupal/issues/3043821). You don't need the nocookie URL, and you don't need to convert the media to hand-written iframes:
- The consent gate stops the player loading until the visitor accepts.
- The render-time rewrite above plays the video from `youtube-nocookie.com` while the stored `youtube.com` or `youtu.be` URL stays as it is.

What to expect:

- **Editors still see the videos** on admin pages and in the CKEditor media preview, which are never gated.
- **On suppressed (non-production) hosts** gated media load straight away, as with other placeholders.
- **Gating is skipped when OneTrust can't load**, which happens in module injection mode with no domain script ID set. Otherwise every video would stay hidden.
- **The audit report** lists gated YouTube and Vimeo media as *Already compliant*. Other oEmbed providers stay in the report for a person to check, because only video and rich embeds are iframes; photo and link embeds are not gated.
- **Theme styling still applies after consent.** Once a visitor consents, the iframe is moved out of the placeholder back to where core rendered it, so theme CSS that sizes videos (direct-child selectors such as `.field > iframe`, aspect-ratio containers) works as it did without the module. Until consent, the placeholder message sits where the video would be. This applies to body-field placeholders too.

## Command line (optional, for large sites)

```
drush penn-onetrust:scan --format=csv > audit.csv     # full audit as CSV
drush penn-onetrust:preview                            # dry run: exact planned changes
drush penn-onetrust:apply --dry-run                    # same preview via apply
drush penn-onetrust:apply                              # requires auto-fix mode
drush penn-onetrust:apply --embeds=vimeo               # fix just one embed type
```

All three commands print a table by default and support Drush's standard output options:
- `--format`: `csv`, `tsv`, `json` or `yaml`. CSV includes a header row.
- `--fields`: pick columns, e.g. `--fields=entity_id,url,status`.

When you choose a format other than the table, the closing summary line ("Scanned … items") is logged only with `-v`, so redirected output contains nothing but the data.

**On Pantheon,** put `--` between the site and the Drush command, or Terminus treats `--format` as its own option:

```
terminus drush site.env -- penn-onetrust:scan --format=csv > audit.csv
```

---

## Testing with the OneTrust test script

Add `-test` to the end of the domain script ID on the settings page and save:

| | Domain script ID |
|---|---|
| Production (default) | `019efefd-a67f-723b-a8f3-c265c8af6b83` |
| Test | `019efefd-a67f-723b-a8f3-c265c8af6b83-test` |

With `-test` on the end, OneTrust serves its test script and banner, so nothing is recorded against production consent data. While it is on, the settings page shows a warning and the audit report's status strip shows the ID with *(test mode)*. **Remove `-test` and save before launch.** In manual injection mode, copy the snippet again after changing the ID, because the ID appears in it twice.

The settings page accepts only a well-formed ID, optionally ending in exactly `-test`, so a typo such as `_test`, `-TEST` or `- test` is rejected instead of silently loading nothing.

This is not the same as [hiding the banner on non-production sites](#hiding-the-banner-on-non-production-sites). The test script still shows a banner and blocks cookies, which makes it the right way to check the banner. Banner suppression skips OneTrust entirely. (The `*.test` entry in the hostname list is a local-hostname pattern and has nothing to do with the `-test` ID suffix.)

---

## Hiding the banner on non-production sites

The persistent consent banner gets in the way when clients are testing a site. On the settings page, enable **Hide the banner on non-production hostnames** and list the hostnames where the OneTrust scripts should not be injected at all. On a matching host there is no banner, no auto-blocking, blocked-content placeholders load their embeds unconditionally, and the "Manage Cookies" footer button is hidden — the site behaves as if every visitor consented.

The option is host-based on purpose: Drupal configuration is normally deployed unchanged to every environment, so the same settings can be safe in production and quiet on development and staging hosts. Keep your production hostname **out** of the list.

- One hostname per line; lines starting with `#` are ignored.
- A bare entry (`dev.example.com`) matches only that exact host; a wildcard (`*.example.com`) matches subdomains only — never the bare domain — so `example.com` can never be suppressed by `*.example.com`.
- On Pantheon, enter your non-production platform domains exactly: `dev-my-site.pantheonsite.io`, `test-my-site.pantheonsite.io`, and any Multidev environments (`pr-42-my-site.pantheonsite.io`); older sites use `pantheon.io` instead of `pantheonsite.io`. Do **not** reach for `*.pantheonsite.io` as a shortcut — the live environment also answers on `live-my-site.pantheonsite.io`, and a wildcard would hide the banner there. Production is reached on your real domain (e.g. `mysite.upenn.edu`), which never appears in this list.
- The defaults cover common local stacks: `localhost`, `127.0.0.1`, `*.lndo.site` (Lando), `*.ddev.site` (DDEV), `*.local`, `*.test`.

This applies to module injection only. In manual injection mode the snippet lives in your theme, so remove it from the theme on non-production sites yourself. And a compliance reminder: use this only for environments that are genuinely non-production — a suppressed host sets third-party cookies without asking.

---

## The script-ordering requirement (please read this one)

The OneTrust SDK (`otSDKStub.js`) should be the **first script** in the page `<head>`, so the banner and consent state load before anything else runs. Non-script tags before it (like `<meta charset>` or `<title>`) are fine.

The module does **not** inject `OtAutoBlock.js`. Penn does not use OneTrust's script auto-blocking, so only the SDK stub (and the optional `OptanonWrapper` function) is added.

**What this module guarantees:** on a standard Drupal theme, the OneTrust tags are attached with the lowest weight the system offers, so they render before every script attached through Drupal's pipeline — core, contributed modules, Google Tag Manager, metatag, everything.

**What no module can guarantee:** a theme that hard-codes `<script>` tags directly in `html.html.twig` (or prints scripts in preprocess hooks) above the placeholders. Markup baked into templates always wins over anything a module attaches.

So the module ships with three safeguards:

1. **Runtime verification** (on by default): it inspects the final HTML of real pages. If anything renders before `otSDKStub.js`, you get a warning in the site log **and a red error on the audit report** with fix instructions.
2. **Manual injection mode** (settings page): for heavily customized themes, switch to manual mode and paste the provided snippet — with your ID already filled in — at the very top of your theme's `html.html.twig`. That gives a hard guarantee. Copy the template into your theme first; never edit a base theme directly.
3. **Documentation** — this section, so the limitation is never a surprise.

---

## Versioning and releases

Releases are git tags on this repository (for example `1.2.1`). Composer reads the version from the tag, so `composer.json` has no `version` field. The Drupal module and the [WordPress plugin](https://github.com/upenn/penn-onetrust-wordpress) share version numbers: a change that ships on both platforms goes out under the same number. Changes are listed in [CHANGELOG.md](CHANGELOG.md).

To release:

1. Merge the changes to `main`, with the new version in `penn_onetrust.info.yml` and a `CHANGELOG.md` entry.
2. Tag the merge commit and push the tag: `git tag 1.2.1 && git push origin 1.2.1`.
3. Optionally create a GitHub release from the tag: `gh release create 1.2.1 --notes-from-tag` (or paste the changelog entry).

Sites that required `^1.2` pick up new 1.x releases with `composer update penn/penn_onetrust`. Sites still on `dev-main` should switch to a version constraint: `composer require penn/penn_onetrust:^1.2`.

---

## WordPress companion plugin

The companion plugin lives in its own repository, [upenn/penn-onetrust-wordpress](https://github.com/upenn/penn-onetrust-wordpress), with the same embed engine (the detection/fix code is shared verbatim), the same report-only-first model, the same action log with rollback, and the same university "Manage Cookies" footer requirement (as a toggle or `[penn_onetrust_cookie_settings]` shortcode).

1. Copy that repository's contents into `wp-content/plugins/penn-onetrust/` and activate it.
2. **Settings → Penn OneTrust**: the domain script ID is pre-filled with the same university-wide ID. Save, then click **Verify head order now**.
3. **Tools → OneTrust audit**: run the scan, preview, and (after switching to auto-fix) apply.

WordPress has the same ordering caveat, with the same honesty: the plugin hooks `wp_head` at the earliest priority, which beats every plugin-added script, but it cannot beat scripts hard-coded in `header.php` above `wp_head()`. The **Verify head order** button fetches your home page and checks the real order; manual mode + a snippet pasted at the top of `header.php` gives the hard guarantee.

---

## Limitations (known and deliberate)

- **Only Vimeo and YouTube are ever auto-rewritten.** Google Maps, Wistia and Box embeds require human decisions (consent placement, provider settings) and are reported, never touched.
- **Scanned content:** nodes, custom blocks, and media on Drupal; posts, pages and public custom post types on WordPress. Embeds inside custom templates, views rewritten as raw markup, or non-public REST content are not in scope — a developer can extend the detector plugins (see below).
- **Multilingual sites** are scanned per translation; fixes and rollback work per translation.
- **The module does not load web fonts** in its admin UI (EB Garamond / Roboto fall back to system fonts if your site doesn't already serve them). A privacy tool should not make third-party font requests.
- **The only identifier that ships with the module is the public, university-wide OneTrust domain script ID** (the same one www.upenn.edu serves). It is the install default and can be changed on the settings page.
- If you uninstall the Drupal module, its action-log table is removed with it — roll back or export anything you need first.

## For developers

- `src/Embed/` is a **pure-PHP engine** (no Drupal APIs) shared with the WordPress plugin (vendored at `includes/embed/` in [upenn/penn-onetrust-wordpress](https://github.com/upenn/penn-onetrust-wordpress), as `js/` and `css/` are into its `assets/`; keep the copies in sync).
- New embed types: add a handler in `src/Embed/`, a plugin in `src/Plugin/EmbedDetector/` wrapping it — the scanner, report, batch and Drush pick it up automatically. Other modules can also alter definitions via `hook_penn_onetrust_embed_detector_info_alter()`.
- Run the unit tests (68 tests / 212 assertions, no Drupal installation needed):
  `phpunit -c phpunit.xml.dist` from the module directory.
- Coding standards follow the Drupal coding standards (phpcs / drupal/drupal-extension ruleset).
- oEmbed media are handled at render time, both behind auto-fix mode: `\Drupal\penn_onetrust\OEmbedGate` is a `#pre_render` callback on `html_tag` elements (added in `penn_onetrust_element_info_alter()`) that gates core's oEmbed iframe, and `penn_onetrust_preprocess_media_oembed_iframe()` rewrites the provider markup inside core's `/media/oembed` document. `penn_onetrust_oembed_resource_data_alter(array &$data, $url = NULL)` rewrites fetched resource data on sites that patch core to invoke that hook; stock core does not, and the signature must stay lenient because the patched call passes only `$data` and `$url`. The `penn_onetrust_admin_route` cache context keeps gated and ungated (editor) renders apart.

---

*University of Pennsylvania. Questions: contact your site administrator.*

# Comms.Church — Planning Center Groups

A public small-groups finder powered by Planning Center Groups. Browse, search, and
filter groups, then hand off to Church Center for the actual signup. API credentials
are stored server-side and never exposed to visitors.

## Pay what's fair

This plugin is free so churches can spend less on their websites. If you use it in paid work — building or managing church websites for a fee — we ask that you [pay what you think is fair](https://buy.stripe.com/00w5kD8BF21R6SigP62B201). There are no license keys and no checks; it's the honor system. It keeps the plugins maintained and free for everyone else.

## Status

**0.2.0 — pre-release.** Feature-complete for a first client: API client, caching,
rendering, shortcodes, Bricks elements, Gutenberg blocks, and GitHub auto-updates are
built and tested. The PCO field mapping still needs one verification pass against a live
account (see [Verifying the field mapping](#verifying-the-field-mapping)) — that's the
only thing standing between this and a real deployment.

## Installation (first time on a new site)

This plugin is not on WordPress.org, so the first install is manual:

1. Download the latest `comms-church-groups.zip` from Releases.
2. In WordPress: **Plugins → Add New → Upload Plugin**.
3. Upload the zip, install, activate.
4. Go to **Settings → PCO Groups** and click **Connect to Planning Center**.

## Usage

### Bricks elements

With Bricks active, two native elements appear under the **Planning Center** category:

| Element | Use |
|---|---|
| **PCO Groups Finder** | The full finder — type filter, columns, search, and per-field toggles |
| **PCO Group Card** | One specific group, by ID |

Both inherit the site's design automatically and expose an optional accent-color
override on the Style tab. They delegate to the same code path as the shortcodes, so
there's one implementation to keep correct.

### Gutenberg blocks

Two server-side-rendered blocks under the **Comms.Church** category: **PCO Groups
Finder** and **PCO Group Card**. The card block offers a *group picker* populated from
the live account, so an editor never has to hunt for a numeric ID. Previews in the
editor are the real front-end output, not a separate implementation.

### Shortcodes

Put these anywhere shortcodes run — a page, a Bricks Shortcode element, a block.

| Shortcode | What it does |
|---|---|
| `[cc_groups]` | All groups, with search + type filter |
| `[cc_groups columns="2" filter="no"]` | Two columns, no filter bar |
| `[cc_groups type="Men's"]` | Only one group type |
| `[cc_groups limit="3" filter="no"]` | A teaser row for a home page |
| `[cc_group id="123"]` | One specific group |

Other attributes: `image` and `schedule` (`yes`/`no`, on by default), `location` (`yes`/`no`, **off** by default), and `empty_text`.

## Connecting to Planning Center

In **Settings → PCO Groups**, click **Connect to Planning Center** and sign in as someone who can see the church's Groups in Planning Center. Planning Center hands the approval to `https://comms.church/pco-connect/`, which shows the church's website address and sends it back when they click Connect.

- The connection uses that person's access. If they leave or lose access, a warning shows across wp-admin until someone reconnects. Nothing on the public site breaks; it shows the last good data or nothing.
- Access renews on its own. Tokens are stored encrypted (key from the site's `AUTH_KEY` salt) and never leave the site. There's no app secret: the Comms.Church app is a public OAuth app using PKCE.
- Each plugin connects on its own; connecting one doesn't affect another.
- Sites already using a Personal Access Token keep working, and the token fields stay until they connect. Connecting removes the token. New sites only see the button.
- Disconnect cancels the access at Planning Center too, and so does deleting the plugin, which also removes any stored keys.
- **Copies and moves.** A connection belongs to the web address it was made at (http/https and www don't matter). A staging copy, or a site that moves to a new address, asks to be connected again and never uses, renews or cancels the original's access.
- For testing, `CCGRP_OAUTH_CLIENT_ID` and `CCGRP_OAUTH_REDIRECT_URI` can be set in `wp-config.php`. An empty client ID hides the button.
- Code: `includes/class-ccgrp-oauth.php` is written from the shared template in the suite folder (`shared/pco-oauth/`). Change the template and rerun `make-oauth.py` instead of editing this copy.

## What reaches the public website

- Only groups that are listed in Planning Center's public group directory and not archived. Private and unlisted groups never show (if Planning Center doesn't say, the group is treated as private).
- Meeting places are off unless a page asks for them (`location="yes"`, or Show location in the block or Bricks element). Even then, a meeting place shows only when the group's location is set to **Exact** for non-members ("Non-Member Display" in Groups). Homes set to Approximate or Hidden show nothing: the API gives a signed-in admin the exact address whatever the leader chose, so the plugin can't show a safe approximate one.
- Leaders' email addresses are never shown. Visitors use the group's Church Center page to join or get in touch.
- No member names or rosters are read.

## Planning Center API version

Every request asks for Groups API version **2023-07-10**. Version 2026-11-10 dropped
`listed` from Group, which `flatten()` needs to keep private groups off the site (it fails
closed, so without it no group shows). Tokens and apps created after that date default to
the newer version, so the plugin names its version rather than relying on the default.
Moving to a newer one means finding another way to tell listed groups apart first.

## How it behaves when things go wrong

- **Not configured** — visitors see nothing at all; admins see a link to the settings page.
- **PCO is down or rate-limits** — the cache serves the last good response for up to 24h
  rather than showing an error. A `429` trips a 60-second circuit breaker so we stop
  hammering the API.
- **PCO returns an error** — visitors see nothing; admins see the reason.
- **A group is missing fields** — the card degrades (drops that row) instead of fataling.

## Styling

Markup uses single, low-specificity `.ccgrp-*` classes so a theme or Bricks stylesheet
can restyle anything without `!important`. The card picks up these CSS variables if the
site defines them, so on a comms.church build it inherits the site's design automatically:

`--cc-color-primary`, `--cc-color-surface`, `--cc-radius-card`, `--cc-radius-button`,
`--cc-shadow-card-hover`

Or set an accent directly in **Settings → PCO Groups → Accent color**.

## Verifying the field mapping

Planning Center versions its API by date, and Group attribute names have moved between
versions. Rather than trusting documentation, the plugin ships an inspector:

**Settings → PCO Groups → API Inspector → Inspect a group**

It fetches one real group from the connected account and shows two things side by side:
what the plugin mapped (empty values flagged in red) and the raw attributes PCO actually
returned. If a field comes back empty, the fix is a one-line change in
`CCGRP_API::flatten()` — the renderer never touches raw API shapes.

## Architecture

```
comms-church-groups.php     bootstrap, PHP guard, asset registration
includes/
  class-ccgrp-api.php       PCO Groups v2 client; pagination; flatten() JSON:API -> flat arrays
  class-ccgrp-cache.php     transients + generation invalidation + stale fallback + circuit breaker
  class-ccgrp-renderer.php  all HTML; escaping; graceful degradation
  class-ccgrp-shortcodes.php  [cc_groups], [cc_group]
  class-ccgrp-admin.php     settings, connection test, API Inspector
  class-ccgrp-bricks.php    registers Bricks elements when Bricks is active
  class-ccgrp-blocks.php    two server-side-rendered Gutenberg blocks
  class-ccgrp-updater.php   GitHub Releases -> native WP update UI
  bricks/element-*.php      Groups Finder + Group Card elements
assets/groups.css|js        front-end styles + progressive-enhancement filtering
assets/blocks.js            block editor UI (no build step)
```

The renderer never sees a raw PCO payload — `flatten()` is the only place that knows
JSON:API, which is what keeps an API change to a one-file fix.

## Updates

After the first manual install, the plugin checks GitHub Releases and updates appear in
the normal **Plugins** and **Dashboard → Updates** screens. A "Check for updates" link on
the Plugins row forces an immediate check. No third-party service is involved.

## Roadmap

- Optional map view for groups with coordinates
- Group detail pages (currently the CTA hands off to Church Center)

## License

GPL-2.0+

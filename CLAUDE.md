## Design

For RivianTrackr work (riviantrackr.com, its plugins, posts, emails, admin screens and standalone tools), the RivianTrackr design system is the one reference: https://claude.ai/artifact/BahRkLrHxyUuXTwv1CtoTZ. The versioned copy is `~/Developer/riviantrackr-server/design-system/`: `README.md` holds the rules, `tokens.json` the tokens (light and dark), `components/<Name>/README.md` the spec for each of 28 components. Read the rules and the specs you need before building or restyling anything.

Rules that always apply:

- Light ("paper and ink") is the default and dark ("ink & brass") the option. Every consumer screen works in both, built on tokens, contrast checked in both. The mode is `data-rt-theme="light|dark"` on `<html>`.
- Site tokens are `--rtc-*`. Plugins keep their own prefix but point it at the site token with a dark fallback, for example `--rtr-card: var(--rtc-card, #16191e)`.
- Gold `#fba919` is a fill only, with `#15130e` text on it. Gold as text is brass `#8a5800` in light (`rtc-accent-text`). One gold button per view.
- Sentence case everywhere on site pages, no uppercase tracked labels, no decorative heading icons. 12px is the smallest text. Dates in mono 12px muted. Tap areas at least 40px.
- Segmented controls: gold when they filter a list, neutral raised when they pick a vehicle, section or setting.
- Empty states: a heading, one sentence and a next-step button, no big icon. Toasts bottom center. Dialogs 520px with 16px corners, a bottom sheet at 640px and below.
- Admin screens use the same paper palette with gold actions, not the old blue `#0071e3` palette.
- Article tables copy `~/Developer/R2 Content/table-template.html` (the card from post 20129).
- When work adds a component or changes a token or rule, update the design system folder in the same change and republish the page (`design-system/HOW-TO-UPDATE.md`).

## Release Checklist

Every version that ships follows this loop, in this order. CI enforces the
parts it can see.

1. **Bump the version** in three places: the plugin header and `RTG_VERSION`
   in `rivian-tire-guide.php`, and `package.json`.
2. **`CHANGELOG.md`**: the developer record. Reasons, file names, tests.
3. **`WHATS-NEW.md`**: the owner-facing note, written by the assistant as
   part of the release, never left for later. Plain language, no file or
   class names, no test counts: what a visitor to the guide would notice and
   why it helps them. One `## version - date` heading per day, an optional
   intro line, then bullets that open with a bold lead sentence. When a day
   already has an entry, fold the new note into it and move its heading to
   the new version, never add a second entry for the same date. For a release
   that is only polish or fixes, with nothing an owner would go looking for,
   the note is one bullet: **Bug fixes and improvements.** Only a release
   that truly changes nothing an owner could see skips the note, and then
   the phrase "Nothing visible to owners" goes in that version's changelog
   entry instead. `tests/contract/whats-new.php` fails the build when
   neither is present.
4. **Build and test**: `npm run build` (commit the minified assets),
   `npm test`, `php -l` on touched PHP, and `php tests/contract/*.php`.
5. **Commit, push, PR, merge on green** with a merge commit titled
   `"<PR title> (#NNN)"`.

# Front end

Design reference: https://mfeex.shop/ and https://demo2.mfeex.shop/

| Token | Value |
|---|---|
| primary / accent / success | `#0284c7` / `#ff7043` / `#2e7d32` |
| fonts | Poppins + Hind Siliguri |
| shell | `--shell-max: 1240px`, `--shell-pad: clamp(14px,3.2vw,26px)` |

Layout files: `includes/partials_header.php` (glass header, search, drawer, announcement bar), `includes/partials_footer.php` (bottom nav, footer, popup), `assets/css/`, `assets/js/`.

## Do not break
- `.main-header` keeps `overflow: hidden`; `visible` causes mobile horizontal overflow and breaks the bottom nav.
- Header sweep animation uses `inset:0` + `background-position`, never `left:-50%; width:200%`.
- No `overflow-x:hidden` on `body` (breaks `position:fixed`); `html` uses `overflow-x: clip`.
- CSS grid columns use `minmax(0, 1fr)`. The home info bar uses `repeat(3, 1fr)`.
- No fixed height on image boxes; use `aspect-ratio` matching the image: `.fruit-img` 1:1, `.hero-card-content` 16:9, side cards ≈16:10 (columns `2.3fr 1fr`, cards `flex:1`). If changed, run `verify_hero.js` and re-measure at 3 widths.
- Swiper CSS stays non-blocking and JS deferred (bottom nav must appear quickly).
- `main.wrap` card sections (`payment-service-section`, `info-bar-section`) need their own `padding-left/right:24px`.
- Admin mobile layout keeps `.layout{grid-template-columns:minmax(0,1fr)}`; plain `1fr` lets one wide child widen the whole page. Check widths against the device width, not `innerWidth` (it grows with the page).
- Admin sidebar is a flex column with `.navy{flex:1;min-height:0;overflow-y:auto}`.
- Link local CSS/JS with `asset_url('/assets/...')` (`includes/asset_url.php`): it adds `?v=<file mtime>`.
- When measuring layout, finish reveal animations first (`scale(.96)` skews numbers).

## Digits, fonts, icons
- System-generated numbers (money, quantity, phone, date) use English digits: `number_format` / `en-US`, `dateBD()` → `09 Nov 2026, 4:26 PM`. Never use Bangla digits or the Arabic separator `٬`.
- Admin-typed text is shown unchanged. A digits-only subset of Noto Sans Bengali is loaded so Bangla digits stay readable: `body{font-family:'Poppins','Noto Sans Bengali','Hind Siliguri',…}`.
- No emoji (fallback font mismatch); use Font Awesome.

## Customer account page (`account_dashboard.php`)
- Styles in `assets/css/account.css` (prefix `.ac-`), linked with `asset_url()`; colors follow `--primary-purple` (theme setting), so do not hard-code blue.
- Three tabs: প্রোফাইল (default), আমার অর্ডার, পাসওয়ার্ড (`#acTabs`, panels `#profile`, `#orders`, `#password`). Active tab: the one whose form just returned a flash message, else the URL hash, else profile. Without JS all panels are shown stacked and the tab bar stays hidden.
- Orders: 5 shown first, "আরও দেখুন" adds 10; filter chips `all|ongoing|done`; the first two stat tiles switch to the orders tab with that filter.
- Keep ids `orders`, `profile`, `password` and the three `input[type=password]` inside `#password` (tests rely on them).

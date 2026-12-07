# Brand files

Every file in this directory is generated. The geometry, the colours and the
wordmark outlines all live in [`bin/build-brand.py`](../../bin/build-brand.py);
the PNGs come from these SVGs via [`bin/build-icons.js`](../../bin/build-icons.js).

```
python bin/build-brand.py     # SVG masters  (needs fonttools + uharfbuzz)
node   bin/build-icons.js     # PNGs + favicon.ico + webroot icons (needs Edge/Chrome)
node   bin/build-card.js      # the two visiting cards + their PNGs
python bin/build-brand-kit.py # dist/satapi-brand-kit/ and its zip
```

`python bin/build-brand.py --check` and `node bin/build-icons.js --check` report
what would change without writing.

## The mark

A chamfered tile holding one satellite pass. The chamfer is a draughting mark — a
cut corner says "this edge is deliberate", which is the register the site already
writes in (hairline rules, tabular figures, monospace paths) — and it is where the
pass leaves the frame, so the tile and the pass are one gesture instead of a logo
in a box. That is also what keeps the mark from being another planet-and-ring:
the tile is the API boundary and the pass crosses it.

`assets/endfield/endfield.css` cuts the same 45° corner on its panels. That kit is
not the skin the site serves today (`lib/HomePage.php` loads `metro.css`), but it is
the direction the redesign recorded, so the mark reads correctly under either.

Grid: 64 × 64. Tile from 3 to 61 with a 17-unit chamfer on the top-left and
bottom-right, pass `M12 50C22 34 34 24 50 16` at 7 units, satellite r = 6.8 at
(50, 16). At 16px that is a 1.75px stroke and a 3.4px satellite — the smallest
values that still resolve.

## The colours

| file suffix | tile | pass | satellite |
| --- | --- | --- | --- |
| *(none)* | `#006E7D` | `#F3F6F8` | `#7C3AED` |
| `-dark` | `#5CD2D9` | `#080F18` | `#A78BFA` |
| `-mono` | `currentColor` | knocked out | knocked out |
| `-inverse` | `#F3F6F8` | `#006E7D` | `#7C3AED` |

All four are site tokens: `#006E7D` / `#5CD2D9` are `--primary` in the light and
dark theme, `#F3F6F8` is `--bg`, and the satellite takes `--accent-2`. That last
one is deliberate — the satellite is the **only** second colour anywhere in the
system, so the dot is the one place violet is allowed to appear.

## The files

| file | use |
| --- | --- |
| `satapi-mark.svg` | favicon, web manifest, anything on a light surface |
| `satapi-mark-dark.svg` | the same mark on a dark surface |
| `satapi-mark-inverse.svg` | on a surface that is already the brand colour (maskable app icon) |
| `satapi-mark-mono.svg` | one colour. The tile is `currentColor`, the pass and satellite are knocked out, so it works on any background |
| `satapi-mark-animated.svg` | the loading screen's version: the pass draws itself, the satellite rides its head. Needs `offset-path`; without it the satellite parks at the head, which is the intended still |
| `satapi-lockup.svg` (and `-dark`, `-mono`) | horizontal lockup: mark + full name on one baseline |
| `satapi-short.svg` | mark + `SatAPI`, for documentation covers |
| `satapi-wordmark.svg` | the name alone, no mark |
| `satapi-social-card.svg` | 1200 × 630 link preview |
| `cards/card-{zh,en}.html` | the visiting card, one self-contained file per language, animated, works offline |

`png/` holds the same drawings as PNG for people who need to paste them
somewhere: marks at 256–1024, lockups at 2400 wide, the short lockup at 1200, and
the share card at its native 1200 × 630.

## The wordmark

Set in **Saira Variable** — the site's own Latin face, self-hosted at
`assets/fonts/saira-var.woff2` — at weight 650, width 100, tracking −0.012em,
converted to outlines. Outlines rather than `<text>` because a logo that depends
on a font being installed is not a logo. `SatAPI` is the same face at weight 700.

The header uses the inline copy of the mark so it can follow the theme; the name
next to it is still live text, set in Saira, so translation and accessibility are
unaffected.

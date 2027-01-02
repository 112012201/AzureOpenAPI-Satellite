#!/usr/bin/env python3
"""
Assemble the brand kit: the logo, the icons and the two cards in one folder, zipped.

WHY A KIT
  assets/brand/ is the source tree — masters, PNG renders and the build scripts all
  live there, scattered next to the code. Somebody who needs "the logo" does not want
  the source tree; they want one file they can hand to a person. This writes that.

  The kit is a BUILD ARTIFACT: dist/ is gitignored and every file in it is copied from
  assets/brand/ or the web root. Nothing here is authored, so nothing here can drift.

USAGE
  python bin/build-brand-kit.py            # writes dist/satapi-brand-kit/ + .zip
  python bin/build-brand-kit.py --check    # report what would be written
"""

import argparse
import os
import re
import shutil
import sys
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
BRAND = os.path.join(ROOT, "assets", "brand")
CARDS = os.path.join(BRAND, "cards")
DIST = os.path.join(ROOT, "dist")
KIT = os.path.join(DIST, "satapi-brand-kit")

# The version lives in exactly one place in the source tree; read it rather than
# restating it here, or the kit starts shipping a version nobody is running.
def version():
    with open(os.path.join(ROOT, "lib", "Config.php"), encoding="utf-8") as fh:
        m = re.search(r"'version'\s*=>\s*'([0-9]+\.[0-9]+\.[0-9]+[^']*)'", fh.read())
    return m.group(1) if m else "0.0.0"


README = """# HAM Service Network (Satellite) — brand kit

Version {version}. Everything here is generated from `bin/build-brand.py`; the
geometry, the colours and the wordmark outlines live there and nowhere else.

## What is inside

| folder | contents |
| --- | --- |
| `logo/svg/` | the masters. `satapi-mark.svg` (light), `-dark`, `-mono` (one ink, knocked out), `-inverse` (for a brand-coloured surface), `-animated` (SVG that draws its own pass), three lockups, the short `SatAPI` lockup, the wordmark alone, and the 1200x630 share card |
| `logo/png/` | the same drawings as PNG: marks 256-1024, lockups 2400 wide, share card at native size |
| `icons/` | everything a browser or an operating system asks for: `favicon.ico` (16+32+48), the three favicon PNGs, `apple-touch-icon.png`, 192/512 app icons and the two maskable ones |
| `cards/` | the visiting card, Chinese and English, as a self-contained animated HTML file and as a 2400x1350 PNG |

## The mark

A chamfered 64x64 tile holding one satellite pass. The chamfer is the API boundary
and the corner the pass leaves through. Colours are the site's own tokens:

| role | light | dark |
| --- | --- | --- |
| tile | `#006E7D` | `#5CD2D9` |
| pass (knocked out) | `#F3F6F8` | `#080F18` |
| satellite | `#7C3AED` | `#A78BFA` |

The satellite is the only second colour anywhere in this system.

## Using it

- **Favicon / app icon**: use `icons/`. The ICO already carries all three sizes.
- **On a page**: `logo/svg/satapi-mark.svg` as an `<img>`, or paste the paths inline
  if the mark has to follow the page theme.
- **Dark surface**: `-dark`. **One-colour printing**: `-mono`.
- **A surface that is already the brand colour**: `-inverse`. The normal mark's tile
  is the brand colour and disappears into such a surface — that is what this one is for.
- **Loading screen**: `-animated`. It needs `offset-path` (Chrome 55+, Firefox 72+,
  Safari 16+); without it the satellite parks at the head of the pass, which is the
  intended static state anyway.
- **The card**: open `cards/card-zh.html` or `card-en.html` in any browser, offline.
  Append `?still=1` to freeze it on the finished frame for a screenshot.

## Regenerating

```
python bin/build-brand.py     # SVG masters (needs fonttools + uharfbuzz)
node   bin/build-icons.js     # PNGs, favicon.ico, web-root icons
node   bin/build-card.js      # the two cards + their PNGs
python bin/build-brand-kit.py # this folder and the zip
```
"""


def files():
    """(source path, path inside the kit) for every file worth shipping."""
    out = []
    for name in sorted(os.listdir(BRAND)):
        if name.endswith(".svg"):
            out.append((os.path.join(BRAND, name), "logo/svg/" + name))
    png_dir = os.path.join(BRAND, "png")
    for name in sorted(os.listdir(png_dir)):
        if name.endswith(".png"):
            out.append((os.path.join(png_dir, name), "logo/png/" + name))
    for name in sorted(os.listdir(CARDS)):
        if name.endswith((".html", ".png")):
            out.append((os.path.join(CARDS, name), "cards/" + name))
    for name in ("favicon.ico", "favicon-16x16.png", "favicon-32x32.png", "favicon-48x48.png",
                 "apple-touch-icon.png", "icon-192.png", "icon-512.png",
                 "icon-maskable-192.png", "icon-maskable-512.png"):
        out.append((os.path.join(ROOT, name), "icons/" + name))
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--check", action="store_true")
    args = ap.parse_args()

    missing = [(src, dst) for src, dst in files() if not os.path.exists(src)]
    if missing:
        for src, _ in missing:
            print("missing source: " + os.path.relpath(src, ROOT), file=sys.stderr)
        return 1

    v = version()
    plan = files()
    if args.check:
        for _, dst in plan:
            print("would add " + dst)
        print("would write dist/satapi-brand-kit.zip (" + v + ")")
        return 0

    if os.path.isdir(KIT):
        shutil.rmtree(KIT)
    os.makedirs(DIST, exist_ok=True)

    for src, dst in plan:
        target = os.path.join(KIT, dst)
        os.makedirs(os.path.dirname(target), exist_ok=True)
        shutil.copy2(src, target)
    with open(os.path.join(KIT, "README.md"), "w", encoding="utf-8", newline="\n") as fh:
        fh.write(README.format(version=v))

    zip_path = os.path.join(DIST, "satapi-brand-kit.zip")
    with zipfile.ZipFile(zip_path, "w", zipfile.ZIP_DEFLATED, compresslevel=9) as zf:
        for root, _, names in os.walk(KIT):
            for name in sorted(names):
                full = os.path.join(root, name)
                zf.write(full, os.path.relpath(full, DIST))

    count = len(plan) + 1
    print("wrote dist/satapi-brand-kit/ (" + str(count) + " files) and dist/satapi-brand-kit.zip ("
          + str(os.path.getsize(zip_path)) + " bytes), version " + v)
    return 0


if __name__ == "__main__":
    sys.exit(main())

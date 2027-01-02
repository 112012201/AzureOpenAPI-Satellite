#!/usr/bin/env python3
"""
Build the brand masters — the SVG files everything else is rasterised from.

WHY THIS SCRIPT EXISTS
  The icon and the wordmark have to agree. Before this file, the header drew one
  mark (planet + ring + satellite, inline in partials/page-home.php) and
  bin/build-icons.js drew a different one (gradient tile + violet), so the favicon
  never matched the page it belonged to. Everything now comes from the two
  constants below: the geometry of the mark, and the site's own colour tokens.

WHY PYTHON, IN A PHP PROJECT
  Turning text into outlines needs a font stack; there is no dependency-free way
  to shape and instance a variable font. This is an AUTHORING step, not a build
  step: the generated SVGs are committed, and the site's own pipeline
  (bin/build-icons.js, Node, zero dependencies) only rasterises them. A future
  wordmark edit re-runs this file; nothing at runtime needs Python.

REQUIREMENTS (authoring only)
  pip install fonttools uharfbuzz

USAGE
  python bin/build-brand.py            # writes assets/brand/*.svg
  python bin/build-brand.py --check    # writes nothing, reports what would change
"""

import argparse
import atexit
import json
import os
import sys
import tempfile

from fontTools.ttLib import TTFont
from fontTools.pens.svgPathPen import SVGPathPen
from fontTools.pens.transformPen import TransformPen
from fontTools.pens.boundsPen import BoundsPen
from fontTools.misc.transform import Transform
from fontTools.varLib.instancer import instantiateVariableFont
import uharfbuzz as hb

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
FONT = os.path.join(ROOT, "assets", "fonts", "saira-var.woff2")
OUT = os.path.join(ROOT, "assets", "brand")

# ---------------------------------------------------------------------------
# 1. The mark
#
#    A chamfered tile holding a single satellite pass. The pass is the only thing
#    inside the frame: no globe, no rings, no stars — at 16px anything more turns
#    to mush, and the product is one endpoint, not a solar system.
#
#    Why a chamfer and not a rounded square: a cut corner is a draughting mark. It
#    says "this edge is deliberate", which is the register the site already writes
#    in (hairline rules, tabular figures, monospace paths). It is also where the
#    pass leaves the frame, so the two elements are one gesture rather than a
#    logo in a box. assets/endfield/endfield.css uses the same 45 degree cut on
#    its panels; that kit is not the skin the site serves today (lib/HomePage.php
#    loads metro.css), but it is the direction the redesign recorded, so the mark
#    is consistent with both.
#
#    Grid is 64x64. Numbers here are the drawing; keep them in one place.
# ---------------------------------------------------------------------------
CUT = 17      # chamfer on the top-left and bottom-right corners
INSET = 3     # transparent margin around the tile
STROKE = 7    # pass thickness — 1.75px at 16px, the thinnest that survives
DOT_R = 6.8   # the satellite, sized to still read as a dot at 16px

TILE = (
    f"M{INSET + CUT} {INSET}H{64 - INSET}V{64 - INSET - CUT}"
    f"L{64 - INSET - CUT} {64 - INSET}H{INSET}V{INSET + CUT}Z"
)
PASS = "M12 50C22 34 34 24 50 16"
DOT = (50.0, 16.0)

# ---------------------------------------------------------------------------
# 2. The colours — every one of these is a site token, not a new invention
#
#    #006E7D  --primary, light    (oklch 0.487 0.098 209, tokens.css)
#    #5CD2D9  --primary, dark     (oklch 0.800 0.106 200)
#    #7C3AED  --accent-2, light   — the satellite, and ONLY the satellite
#    #A78BFA  --accent-2, dark
#
#    The dot takes --accent-2 rather than the raw violet ramp so that the icon and
#    the header mark are literally the same colour: the header styles it with
#    var(--accent-2), and a file that ships #8C6DE2 would be a second violet that
#    drifts the moment the role is touched.
#    #F3F6F8  paper               (--bg)
#    #080F18  dark paper          (--bg, dark)
#    #111619  ink                 (--fg)
# ---------------------------------------------------------------------------
C = {
    "tile": "#006E7D",
    "tile_d": "#5CD2D9",
    "arc": "#F3F6F8",
    "arc_d": "#080F18",
    "dot": "#7C3AED",
    "dot_d": "#A78BFA",
    "paper": "#F3F6F8",
    "dark": "#080F18",
    "ink": "#111619",
}

# Wordmark settings. Saria is the site's own Latin face (assets/fonts/saira-var.woff2,
# loaded by assets/endfield/site.css), so the name is set in the product's voice
# rather than in whatever the visitor's OS ships.
NAME = "HAM Service Network (Satellite)"
NAME_WGHT, NAME_WDTH, NAME_TRACK = 650, 100, -0.012
SHORT = "SatAPI"
SHORT_WGHT, SHORT_WDTH, SHORT_TRACK = 700, 100, -0.010


# ---------------------------------------------------------------------------
# 3. Text -> outlines
# ---------------------------------------------------------------------------
_TTF = None


def _ttf_path():
    """uharfbuzz cannot read woff2, so the variable font is unwrapped once per run.

    The file is unlinked at interpreter exit rather than after every call: on
    Windows the font tables stay mapped, and deleting early fails with a sharing
    violation that says nothing useful about the actual work.
    """
    global _TTF
    if _TTF is None:
        f = TTFont(FONT)
        f.flavor = None
        tmp = tempfile.NamedTemporaryFile(suffix=".ttf", delete=False)
        tmp.close()
        f.save(tmp.name)
        _TTF = tmp.name
        atexit.register(lambda: os.path.exists(_TTF) and os.unlink(_TTF))
    return _TTF


def outline(text, wght, wdth, track):
    ttf = _ttf_path()
    blob = hb.Blob.from_file_path(ttf)
    face = hb.Face(blob)
    font = hb.Font(face)
    axes = {"wght": wght, "wdth": wdth}
    font.set_variations(axes)

    buf = hb.Buffer()
    buf.add_str(text)
    buf.guess_segment_properties()
    hb.shape(font, buf)

    inst = instantiateVariableFont(TTFont(ttf), axes, inplace=False)
    glyphs = inst.getGlyphSet()
    upem = inst["head"].unitsPerEm
    track_units = track * upem

    pen = SVGPathPen(glyphs, ntos=lambda v: f"{v:.1f}".rstrip("0").rstrip("."))
    x = 0.0
    for info, pos in zip(buf.glyph_infos, buf.glyph_positions):
        gname = inst.getGlyphName(info.codepoint)
        # Font units are y-up; the pen writes into a y-down SVG document.
        glyphs[gname].draw(
            TransformPen(pen, Transform(1, 0, 0, -1, x + pos.x_offset, -pos.y_offset))
        )
        x += pos.x_advance + track_units

    bp = BoundsPen(glyphs)
    glyphs[inst.getBestCmap()[ord("H")]].draw(bp)
    cap = bp.bounds[3] - bp.bounds[1]

    return {"path": pen.getCommands(), "width": x - track_units, "cap": cap}


# ---------------------------------------------------------------------------
# 4. Composition
# ---------------------------------------------------------------------------
def mark_group(tile, arc, dot, mono=False):
    if mono:
        # True monochrome: ONE ink (currentColor) for the tile, and the pass and
        # the satellite knocked out of it with a mask. Filling them with a paper
        # colour instead would fall apart the moment the file sat on a coloured
        # surface, which is the whole point of a mono version.
        return (
            '<mask id="knockout" maskUnits="userSpaceOnUse" x="0" y="0" width="64" height="64">'
            '<rect width="64" height="64" fill="#000"/>'
            f'<path d="{TILE}" fill="#fff"/>'
            f'<path d="{PASS}" fill="none" stroke="#000" stroke-width="{STROKE}" stroke-linecap="round"/>'
            f'<circle cx="{DOT[0]}" cy="{DOT[1]}" r="{DOT_R}" fill="#000"/>'
            '</mask>'
            '<rect width="64" height="64" fill="currentColor" mask="url(#knockout)"/>'
        )
    return (
        f'<path d="{TILE}" fill="{tile}"/>'
        f'<path d="{PASS}" fill="none" stroke="{arc}" stroke-width="{STROKE}" stroke-linecap="round"/>'
        f'<circle cx="{DOT[0]}" cy="{DOT[1]}" r="{DOT_R}" fill="{dot}"/>'
    )


def header(comment, width=64, height=64, extra=""):
    return (
        f'<?xml version="1.0" encoding="UTF-8"?>\n'
        f'<!-- {comment}\n'
        f'     Generated by bin/build-brand.py — edit the geometry there, not here. -->\n'
        f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {width} {height}" '
        f'width="{width}" height="{height}" role="img" aria-label="HAM Service Network (Satellite)"{extra}>\n'
    )


def svg_mark(name, tile, arc, dot, mono=False):
    body = mark_group(tile, arc, dot, mono)
    return (header(f"SatAPI mark — {name}.", extra=' class="satapi-mark"') + body + "\n</svg>\n")


def svg_mark_animated(tile, arc, dot):
    """The same mark, drawing its own pass.

    The loading screen is the only place this runs, and what it says is what the
    screen is already saying: the pass is drawn from the tail while the satellite
    rides the head of it, so the mark and the percentage are the same increment.

    Static state = finished state. The `stroke-dashoffset: 0` / `offset-distance:
    100%` under the @media block are also the element defaults: a browser that
    honours reduced motion, or one that has no offset-path, gets a complete mark
    rather than an empty frame.
    """
    return f"""<?xml version="1.0" encoding="UTF-8"?>
<!-- SatAPI mark, animated. Generated by bin/build-brand.py — edit the geometry there. -->
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="64" height="64"
     role="img" aria-label="HAM Service Network (Satellite)" class="satapi-mark satapi-mark--animated">
  <style>
    .tile {{ fill: {tile}; }}
    .trace, .ghost {{
      fill: none; stroke: {arc}; stroke-width: 7; stroke-linecap: round;
    }}
    .ghost {{ opacity: .18; }}
    .trace {{ stroke-dasharray: 100; stroke-dashoffset: 0;
              animation: satapi-trace 2.8s cubic-bezier(.35,0,.5,1) infinite; }}
    /* cx/cy stay 0: offset-path is measured from the SVG origin, so a circle that
       also carried its head coordinates would be pushed off the head and clipped. */
    .sat {{ fill: {dot}; offset-path: path("{PASS}"); offset-distance: 100%;
            offset-rotate: 0deg; animation: satapi-ride 2.8s cubic-bezier(.35,0,.5,1) infinite; }}
    @keyframes satapi-trace {{
      0%   {{ stroke-dashoffset: 100; opacity: 0; }}
      6%   {{ stroke-dashoffset: 100; opacity: 1; }}
      64%  {{ stroke-dashoffset: 0;   opacity: 1; }}
      82%  {{ stroke-dashoffset: 0;   opacity: 1; }}
      92%  {{ stroke-dashoffset: 0;   opacity: 0; }}
      100% {{ stroke-dashoffset: 0;   opacity: 0; }}
    }}
    @keyframes satapi-ride {{
      0%   {{ offset-distance: 0%;   opacity: 0; }}
      6%   {{ offset-distance: 0%;   opacity: 1; }}
      64%  {{ offset-distance: 100%; opacity: 1; }}
      82%  {{ offset-distance: 100%; opacity: 1; }}
      92%  {{ offset-distance: 100%; opacity: 0; }}
      100% {{ offset-distance: 100%; opacity: 0; }}
    }}
    @media (prefers-reduced-motion: reduce) {{
      .trace {{ animation: none; stroke-dashoffset: 0; opacity: 1; }}
      .sat   {{ animation: none; offset-distance: 100%; opacity: 1; }}
    }}
  </style>
  <path class="tile" d="{TILE}"/>
  <path class="ghost" d="{PASS}"/>
  <path class="trace" d="{PASS}" pathLength="100"/>
  <circle class="sat" cx="0" cy="0" r="{DOT_R}"/>
</svg>
"""


def svg_lockup(name, tile, arc, dot, ink, cap=26.0, mono=False):
    """Horizontal lockup: mark 40x40, the name set at `cap`, both on one axis.

    The name's cap box is centred on the tile's centre, which is what makes a
    40px mark and a 26px cap height look like one object rather than two.
    """
    wm = outline(NAME, NAME_WGHT, NAME_WDTH, NAME_TRACK)
    s = cap / wm["cap"]
    mark_size = 40.0
    gap = 12.0
    baseline = mark_size / 2 + cap / 2
    width = mark_size + gap + wm["width"] * s
    body = (
        f'<g transform="scale({mark_size / 64:.6f})">{mark_group(tile, arc, dot, mono)}</g>'
        f'<g transform="translate({mark_size + gap:.2f} {baseline:.2f}) scale({s:.6f})">'
        f'<path d="{wm["path"]}" fill="{ink}"/></g>'
    )
    return (
        header(f"SatAPI lockup — {name}.", width=round(width, 2), height=mark_size,
               extra=' class="satapi-lockup"')
        + body + "\n</svg>\n"
    )


def svg_short(name, tile, arc, dot, ink, cap=24.0):
    """Short lockup: the mark plus SatAPI, for docs covers and anywhere the
    full name is too long to sit on one line."""
    wm = outline(SHORT, SHORT_WGHT, SHORT_WDTH, SHORT_TRACK)
    s = cap / wm["cap"]
    mark_size = 40.0
    gap = 11.0
    baseline = mark_size / 2 + cap / 2
    width = mark_size + gap + wm["width"] * s
    body = (
        f'<g transform="scale({mark_size / 64:.6f})">{mark_group(tile, arc, dot)}</g>'
        f'<g transform="translate({mark_size + gap:.2f} {baseline:.2f}) scale({s:.6f})">'
        f'<path d="{wm["path"]}" fill="{ink}"/></g>'
    )
    return (
        header(f"SatAPI short lockup — {name}.", width=round(width, 2), height=mark_size,
               extra=' class="satapi-lockup satapi-lockup--short"')
        + body + "\n</svg>\n"
    )


def svg_wordmark(ink):
    wm = outline(NAME, NAME_WGHT, NAME_WDTH, NAME_TRACK)
    s = 40.0 / wm["cap"]
    width = wm["width"] * s
    body = (
        f'<g transform="translate(0 {40.0:.2f}) scale({s:.6f})">'
        f'<path d="{wm["path"]}" fill="{ink}"/></g>'
    )
    return (
        header("SatAPI wordmark — the name alone, no mark.", width=round(width, 2), height=40,
               extra=' class="satapi-wordmark"')
        + body + "\n</svg>\n"
    )


def svg_social_card():
    """1200x630 share card.

    Copy is one sentence: what the thing is, in the order a reader needs it.
    Nothing decorative — no eyebrow label, no dotted meta string, no arrow.
    The card's job is to be legible as a thumbnail in a timeline, so the name is
    the largest object on it and everything else steps down from there.
    """
    w, h = 1200, 630
    margin = 88.0
    name = outline(NAME, NAME_WGHT, NAME_WDTH, NAME_TRACK)
    tag1 = outline("Unified TLE and satellite metadata from CelesTrak,", 420, 100, 0.0)
    tag2 = outline("AMSAT and SatNOGS — one endpoint, edge-cached.", 420, 100, 0.0)
    url = outline("satellite.api.authskin.xyz", 500, 100, 0.02)

    mark = 96.0
    name_cap = 34.0
    name_scale = name_cap / name["cap"]
    tag_cap = 17.0
    tag_scale = tag_cap / tag1["cap"]
    url_cap = 15.0
    url_scale = url_cap / url["cap"]

    row_top = 96.0
    name_baseline = row_top + mark / 2 + name_cap / 2
    tag_baseline = row_top + mark + 96.0
    tag_step = 36.0
    rule_y = 468.0
    url_baseline = 520.0

    body = (
        f'<rect width="{w}" height="{h}" fill="{C["paper"]}"/>'
        f'<g transform="translate({margin} {row_top}) scale({mark / 64:.6f})">'
        f'{mark_group(C["tile"], C["arc"], C["dot"])}</g>'
        f'<g transform="translate({margin + mark + 28} {name_baseline}) scale({name_scale:.6f})">'
        f'<path d="{name["path"]}" fill="{C["ink"]}"/></g>'
        f'<g transform="translate({margin} {tag_baseline}) scale({tag_scale:.6f})">'
        f'<path d="{tag1["path"]}" fill="#5A646E"/></g>'
        f'<g transform="translate({margin} {tag_baseline + tag_step}) scale({tag_scale:.6f})">'
        f'<path d="{tag2["path"]}" fill="#5A646E"/></g>'
        f'<rect x="{margin}" y="{rule_y}" width="{w - 2 * margin}" height="1.5" fill="#D8E0E6"/>'
        f'<g transform="translate({margin} {url_baseline}) scale({url_scale:.6f})">'
        f'<path d="{url["path"]}" fill="{C["tile"]}"/></g>'
    )
    return (
        header("SatAPI share card, 1200x630.", width=w, height=h,
               extra=' class="satapi-social-card"')
        + body + "\n</svg>\n"
    )


# ---------------------------------------------------------------------------
# 5. Write
# ---------------------------------------------------------------------------
def files():
    return {
        "satapi-mark.svg": svg_mark("light", C["tile"], C["arc"], C["dot"]),
        "satapi-mark-dark.svg": svg_mark("dark", C["tile_d"], C["arc_d"], C["dot_d"]),
        # For a surface that is already the brand colour — the maskable app icon
        # is the case that forced it. Drawn with the normal palette the tile and
        # the field collapse into one another and only the pass survives, which
        # is exactly what a maskable icon must not do.
        "satapi-mark-inverse.svg": svg_mark("on the brand colour", C["paper"], C["tile"], C["dot"]),
        # Mono is a knockout, so it needs the paper colour behind it only when it
        # is rasterised with a background; as a file it stays transparent.
        "satapi-mark-mono.svg": svg_mark("monochrome", "currentColor", C["paper"],
                                         C["paper"], mono=True),
        "satapi-mark-animated.svg": svg_mark_animated(C["tile"], C["arc"], C["dot"]),
        "satapi-lockup.svg": svg_lockup("light", C["tile"], C["arc"], C["dot"], C["ink"]),
        "satapi-lockup-dark.svg": svg_lockup("dark", C["tile_d"], C["arc_d"], C["dot_d"],
                                             C["paper"]),
        "satapi-lockup-mono.svg": svg_lockup("monochrome", "currentColor", C["paper"],
                                             C["paper"], "currentColor", mono=True),
        "satapi-short.svg": svg_short("light", C["tile"], C["arc"], C["dot"], C["ink"]),
        "satapi-wordmark.svg": svg_wordmark(C["ink"]),
        "satapi-social-card.svg": svg_social_card(),
    }


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--check", action="store_true")
    args = ap.parse_args()

    os.makedirs(OUT, exist_ok=True)
    changed = []
    for name, content in files().items():
        path = os.path.join(OUT, name)
        old = None
        if os.path.exists(path):
            with open(path, encoding="utf-8") as fh:
                old = fh.read()
        if old != content:
            changed.append(name)
            if not args.check:
                with open(path, "w", encoding="utf-8", newline="\n") as fh:
                    fh.write(content)
        print(f'{"would write" if args.check else "wrote"} {name:32s} {len(content):7d} bytes')

    print(json.dumps({"changed": changed, "out": OUT}, ensure_ascii=False))


if __name__ == "__main__":
    sys.exit(main())

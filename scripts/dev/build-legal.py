"""Convert content/legal/*.md (small markdown subset) into WordPress block markup (*.html).

    python scripts/dev/build-legal.py

Subset: "## " heading 2, "### " heading 3, "- " list items, other lines = paragraphs,
":::box Title" ... ":::" = highlighted summary box (group with class nova-glass),
**bold**, raw <a href="…">…</a>. Shortcodes like [nova_company key="email"] pass through.
The seed script (scripts/seed-content.php) loads the generated .html into the privacy pages.
"""
from __future__ import annotations

import html
import pathlib
import re

ROOT = pathlib.Path(__file__).resolve().parents[2]
LEGAL = ROOT / "content" / "legal"


def inline(text: str) -> str:
    # Escape everything, then restore the two things we allow: <a href> links and **bold**.
    out = html.escape(text, quote=False)
    out = re.sub(
        r'&lt;a href="([^"<>]+)"&gt;(.+?)&lt;/a&gt;',
        lambda m: f'<a href="{html.escape(m.group(1))}">{m.group(2)}</a>',
        out,
    )
    out = re.sub(r"\*\*(.+?)\*\*", r"<strong>\1</strong>", out)
    return out


def heading(text: str, level: int) -> str:
    attrs = "" if level == 2 else f' {{"level":{level}}}'
    return f'<!-- wp:heading{attrs} -->\n<h{level} class="wp-block-heading">{inline(text)}</h{level}>\n<!-- /wp:heading -->'


def paragraph(text: str) -> str:
    return f"<!-- wp:paragraph -->\n<p>{inline(text)}</p>\n<!-- /wp:paragraph -->"


def bullet_list(items: list[str]) -> str:
    inner = "".join(f"<!-- wp:list-item -->\n<li>{inline(i)}</li>\n<!-- /wp:list-item -->" for i in items)
    return f'<!-- wp:list -->\n<ul class="wp-block-list">{inner}</ul>\n<!-- /wp:list -->'


def convert(source: str) -> str:
    blocks: list[str] = []
    items: list[str] = []
    box: list[str] | None = None

    def emit(block: str) -> None:
        (box if box is not None else blocks).append(block)

    def flush_list() -> None:
        nonlocal items
        if items:
            emit(bullet_list(items))
            items = []

    for raw in source.splitlines():
        line = raw.rstrip()
        if line.startswith("- "):
            items.append(line[2:])
            continue
        flush_list()
        if not line:
            continue
        if line.startswith(":::box"):
            box = [heading(line[6:].strip(), 2)]
        elif line == ":::" and box is not None:
            group = "\n\n".join(box)
            blocks.append(
                '<!-- wp:group {"className":"nova-glass nova-legal-summary","layout":{"type":"constrained"}} -->\n'
                f'<div class="wp-block-group nova-glass nova-legal-summary">{group}</div>\n<!-- /wp:group -->'
            )
            box = None
        elif line.startswith("### "):
            emit(heading(line[4:], 3))
        elif line.startswith("## "):
            emit(heading(line[3:], 2))
        else:
            emit(paragraph(line))
    flush_list()

    return "\n\n".join(blocks) + "\n"


def main() -> None:
    for md in sorted(LEGAL.glob("*.md")):
        out = md.with_suffix(".html")
        out.write_text(convert(md.read_text(encoding="utf-8")), encoding="utf-8", newline="\n")
        print(f"{md.name} -> {out.name}")


if __name__ == "__main__":
    main()

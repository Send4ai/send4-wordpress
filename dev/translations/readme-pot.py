#!/usr/bin/env python3
"""Write the strings translate.wordpress.org takes from readme.txt as a .pot.

WordPress.org builds the plugin's "Stable Readme" translation project from the
released readme.txt: the plugin name, the short description, and each header,
paragraph and list item of the sections, as HTML (Markdown bold, italics, links
and code become tags, and "&" becomes "&amp;"). Version headers and the Upgrade
Notice are left out. A translation imported there must match those strings
exactly, so this script makes the same split from a readme that is not released
yet. It reproduces the export of the released 0.3.0 readme string for string.

Usage: python3 dev/translations/readme-pot.py readme.txt > dev/translations/readme.pot
"""

import html
import re
import sys

# Sections whose blocks become strings, and the word the export's comments use.
SECTIONS = {
    'description': 'description',
    'external services': 'description',
    'third-party libraries': 'description',
    'installation': 'installation',
    'frequently asked questions': 'faq',
    'screenshots': 'screenshots',
    'changelog': 'changelog',
}


def inline(text):
    """Markdown inline syntax to the HTML the directory stores."""
    text = html.escape(text, quote=False)
    text = re.sub(r'`([^`]+)`', r'<code>\1</code>', text)
    text = re.sub(r'\[([^\]]+)\]\(([^)\s]+)\)', r'<a href="\2">\1</a>', text)
    text = re.sub(r'\*\*(.+?)\*\*', r'<strong>\1</strong>', text)
    text = re.sub(r'(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])', r'<em>\1</em>', text)
    return text


def blocks(lines):
    """Paragraphs, list items and headers, in file order."""
    para = []
    for line in lines + ['']:
        stripped = line.strip()
        header = re.match(r'^=\s*(.+?)\s*=$', stripped)
        item = re.match(r'^(?:\*|\d+\.)\s+(.*)$', stripped)
        if not stripped or header or item:
            if para:
                yield 'paragraph', ' '.join(para)
                para = []
            if header:
                yield 'header', header.group(1)
            elif item:
                yield 'list item', item.group(1)
        else:
            para.append(stripped)


def entries(readme):
    lines = readme.splitlines()
    name = re.match(r'^===\s*(.+?)\s*===$', lines[0]).group(1)
    out = [('Plugin name.', inline(name), 'high')]

    # The short description is the first paragraph after the header fields.
    i = 1
    while i < len(lines) and lines[i].strip():
        i += 1
    while i < len(lines) and not lines[i].strip():
        i += 1
    out.append(('Short description.', inline(lines[i].strip()), 'high'))

    section, body = None, []
    sections = []
    for line in lines[i + 1:]:
        match = re.match(r'^==\s*(.+?)\s*==$', line.strip())
        if match:
            sections.append((section, body))
            section, body = match.group(1), []
        else:
            body.append(line)
    sections.append((section, body))

    for title, body in sections:
        kind = SECTIONS.get((title or '').lower())
        if not kind:
            continue
        if title.lower() in ('external services', 'third-party libraries'):
            out.append(('Found in description header.', inline(title), None))
        for block, text in blocks(body):
            if kind == 'screenshots':
                if block == 'list item':
                    out.append(('Screenshot description.', inline(text), None))
                continue
            if kind == 'changelog' and block == 'header':
                continue  # Version numbers.
            priority = 'low' if kind == 'changelog' else None
            out.append(('Found in %s %s.' % (kind, block), inline(text), priority))
    return out


def po_string(text):
    return '"' + text.replace('\\', '\\\\').replace('"', '\\"') + '"'


def main(path):
    with open(path, encoding='utf-8') as handle:
        readme = handle.read()
    print('msgid ""')
    print('msgstr ""')
    print('"MIME-Version: 1.0\\n"')
    print('"Content-Type: text/plain; charset=UTF-8\\n"')
    print('"Content-Transfer-Encoding: 8bit\\n"')
    print('"X-Source: readme.txt, split as translate.wordpress.org splits it\\n"')
    seen = set()
    for comment, msgid, priority in entries(readme):
        if msgid in seen:
            continue
        seen.add(msgid)
        print()
        print('#. ' + comment)
        if priority:
            print('#, gp-priority: ' + priority)
        print('msgid ' + po_string(msgid))
        print('msgstr ""')


if __name__ == '__main__':
    main(sys.argv[1])

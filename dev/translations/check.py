#!/usr/bin/env python3
"""Check a translated .po against its source strings.

For each translated entry, the translation must keep what a reader or the code
relies on: printf placeholders (%s, %1$d, %%), the picker's ${name} tokens,
HTML tags, link targets and <code> spans. Also flags a short description over
the directory's 150 characters. msgfmt --check covers only the placeholders of
entries marked php-format; the readme strings carry HTML instead.

Usage: python3 dev/translations/check.py dev/translations/*-lt_LT.po
"""

import re
import sys
from collections import Counter

PLACEHOLDER = re.compile(r'%(?:\d+\$)?[sdf]|%%|\$\{\w+\}')
TAG = re.compile(r'</?(?:a|strong|em|code)\b')
HREF = re.compile(r'href="([^"]+)"')
CODE = re.compile(r'<code>(.*?)</code>')


def unquote(lines):
    return ''.join(
        bytes(re.match(r'^"(.*)"$', l).group(1), 'utf-8').decode('unicode_escape').encode('latin-1').decode('utf-8')
        for l in lines
    )


def entries(path):
    block = []
    for line in open(path, encoding='utf-8').read().split('\n') + ['']:
        if line.strip():
            block.append(line)
            continue
        if block:
            yield block
            block = []


def fields(block):
    out, key = {}, None
    for line in block:
        if line.startswith('#'):
            if line.startswith('#. '):
                out.setdefault('comment', line[3:])
            continue
        m = re.match(r'^(msgctxt|msgid_plural|msgid|msgstr(?:\[\d\])?) (".*")$', line)
        if m:
            key = m.group(1)
            out[key] = [m.group(2)]
        elif key and line.startswith('"'):
            out[key].append(line)
    return {k: (unquote(v) if isinstance(v, list) else v) for k, v in out.items()}


def main(paths):
    problems = 0
    for path in paths:
        for block in entries(path):
            e = fields(block)
            source = e.get('msgid', '')
            if not source:
                continue
            sources = [source, e.get('msgid_plural', source)]
            for key in sorted(k for k in e if k.startswith('msgstr')):
                text = e[key]
                if not text:
                    print('%s: untranslated: %s' % (path, source[:70]))
                    problems += 1
                    continue
                ref = sources[1] if key not in ('msgstr', 'msgstr[0]') else sources[0]
                for name, pattern in (('placeholders', PLACEHOLDER), ('tags', TAG), ('links', HREF), ('code', CODE)):
                    want, got = Counter(pattern.findall(ref)), Counter(pattern.findall(text))
                    if name == 'placeholders' and key.startswith('msgstr['):
                        # A plural form may leave out a count the sentence already states.
                        want = Counter(set(want))
                        got = Counter(set(got))
                    if want != got:
                        print('%s: %s differ (%s vs %s): %s' % (path, name, dict(want), dict(got), source[:70]))
                        problems += 1
            if e.get('comment') == 'Short description.' and len(e.get('msgstr', '')) > 150:
                print('%s: short description is %d characters, over 150' % (path, len(e['msgstr'])))
                problems += 1
    print('%d problem(s)' % problems)
    return 1 if problems else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))

#!/usr/bin/env python3
# ============================================================================
# FILES VIEWER
# Copyright (C) 2026-27 Lazaros Chalkidis
# License: GPLv3
# =========================================================================

import json
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SRC = os.path.join(ROOT, 'source')
LANG = os.path.join(SRC, 'languages')
HEAD = 'window.fvI18nMessages = '

TEXT = r"'((?:[^'\\]|\\.)*)'"
CALL = re.compile(r'(?<![\w$])(?:fv_[teh]|(?:FVI18n\.)?[TEHteh])\(\s*' + TEXT)
QUOTED = re.compile(r'"(?:[^"\\]|\\.)*"|' + TEXT)
SENTENCE = re.compile(r"[A-Za-z{][\w{}/]*,? [A-Za-z][^$<>=()]*[^\s:]")
HOLE = re.compile(r'\{\w+\}')


def read(*path):
    with open(os.path.join(*path), encoding='utf-8') as f:
        return f.read()


def collect():
    found = set()
    for name in sorted(os.listdir(SRC)):
        if name.endswith('.page'):
            found.update(CALL.findall(read(SRC, name)))
    found.update(CALL.findall(read(SRC, 'js', 'filesviewer-tool.js')))
    for name in ('filesviewer_api.php', 'filesviewer_worker.php', 'filesviewer_zip.php'):
        body = read(SRC, 'include', name)
        found.update(CALL.findall(body))
        for text in QUOTED.findall(body):
            text = text.removeprefix(' - ')
            if SENTENCE.fullmatch(text) or text == 'missing':
                found.add(text)
    return {t.replace("\\'", "'") for t in found}


def load(path):
    body = read(path)
    return json.loads(body[body.index('{'):body.rindex('}') + 1])


def save(path, messages):
    rows = ',\n'.join('    %s: %s' % (json.dumps(k, ensure_ascii=False), json.dumps(messages[k], ensure_ascii=False))
                      for k in sorted(messages, key=lambda k: (k.lower(), k)))
    with open(path, 'w', encoding='utf-8', newline='\n') as f:
        f.write(HEAD + '{\n' + rows + '\n};\n')


def main():
    args = sys.argv[1:]
    keys = collect()
    if '--keys' in args:
        print('\n'.join(sorted(keys, key=str.lower)))
        return 0
    print(f'{len(keys)} strings in the code')
    if '--new' in args:
        path = os.path.join(LANG, args[args.index('--new') + 1] + '.js')
        if os.path.exists(path):
            print(f'{os.path.basename(path)} is already there')
            return 1
        save(path, {k: k for k in keys})
    bad = 0
    for name in sorted(os.listdir(LANG)):
        path = os.path.join(LANG, name)
        have = load(path)
        missing = sorted(keys - set(have))
        stale = sorted(set(have) - keys)
        holes = sorted(k for k in have if sorted(HOLE.findall(k)) != sorted(HOLE.findall(have[k])))
        print(f'{name}: {len(have)} strings, {len(missing)} missing, {len(stale)} stale, {len(holes)} with a wrong placeholder')
        for label, rows in (('missing', missing), ('stale', stale), ('placeholder', holes)):
            for k in rows:
                print(f'  {label}: {k}')
        bad += len(missing) + len(stale) + len(holes)
        if '--write' in args and (missing or stale):
            save(path, {k: have.get(k, k) for k in keys})
    return 1 if bad else 0


if __name__ == '__main__':
    sys.exit(main())

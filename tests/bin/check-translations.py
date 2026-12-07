"""Checks that every translation file holds exactly the strings used in the code.

English is the source language, so there is no messages/en: the reference is
the list of Yii::t('MetadataCleanerModule.base', '...') strings in the code.

Usage: python3 tests/bin/check-translations.py [module root]
"""
import io, os, re, sys

root = sys.argv[1] if len(sys.argv) > 1 else '.'
key = re.compile(r"^    '((?:[^'\\]|\\.)*)' =>", re.M)
call = re.compile(r"Yii::t\(\s*'MetadataCleanerModule\.base',\s*'((?:[^'\\]|\\.)*)'")

source = set()
for top in ['.']:
    for dirpath, dirs, files in os.walk(os.path.join(root, top)):
        rel = os.path.relpath(dirpath, root)
        if rel.split(os.sep)[0] in ('tests', 'messages', 'vendor', '.git'):
            continue
        for name in files:
            if name.endswith('.php'):
                source |= set(call.findall(io.open(os.path.join(dirpath, name), encoding='utf-8').read()))

ok = True
for loc in sorted(os.listdir(os.path.join(root, 'messages'))):
    src = io.open(os.path.join(root, 'messages', loc, 'base.php'), encoding='utf-8').read()
    keys = set(key.findall(src))
    missing, extra = source - keys, keys - source
    empty = len(re.findall(r"=> ''", src))
    print(loc, 'keys:', len(keys), 'missing:', missing or '-', 'extra:', extra or '-', 'empty:', empty)
    if missing or extra or empty:
        ok = False
print('ALL ALIGNED' if ok else 'MISMATCH')
sys.exit(0 if ok else 1)

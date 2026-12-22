#!/usr/bin/env python3
"""Write l10n/<language>.json and .js from a flat {"English": "translation"} file.

Usage: python3 tests/tools/l10n.py <language> <flat.json>
       python3 tests/tools/l10n.py <language>          (rewrite .js from the .json)
Texts are kept in the order of l10n/fr.json, the reference.
"""
import collections
import json
import pathlib
import sys

PLURALS = {
    'de': 'nplurals=2; plural=(n != 1);',
    'nl': 'nplurals=2; plural=(n != 1);',
    'de_DE': 'nplurals=2; plural=(n != 1);',
    'es': 'nplurals=3; plural=n == 1 ? 0 : n != 0 && n % 1000000 == 0 ? 1 : 2;',
    'it': 'nplurals=3; plural=n == 1 ? 0 : n != 0 && n % 1000000 == 0 ? 1 : 2;',
    'fr': 'nplurals=3; plural=(n == 0 || n == 1) ? 0 : n != 0 && n % 1000000 == 0 ? 1 : 2;',
    'pt_PT': 'nplurals=3; plural=(n == 0 || n == 1) ? 0 : n != 0 && n % 1000000 == 0 ? 1 : 2;',
    'pt_BR': 'nplurals=3; plural=(n == 0 || n == 1) ? 0 : n != 0 && n % 1000000 == 0 ? 1 : 2;',
}
folder = pathlib.Path(__file__).resolve().parents[2] / 'l10n'
language = sys.argv[1]
load = lambda path: json.loads(pathlib.Path(path).read_text(encoding='utf-8'), object_pairs_hook=collections.OrderedDict)
reference = load(folder / 'fr.json')['translations']
flat = load(sys.argv[2]) if len(sys.argv) > 2 else load(folder / (language + '.json'))['translations']
missing = [key for key in reference if key not in flat]
extra = [key for key in flat if key not in reference]
if missing or extra:
    sys.exit('missing: %r\nnot in the reference: %r' % (missing, extra))
quote = lambda text: json.dumps(text, ensure_ascii=False)
plural = PLURALS[language]
(folder / (language + '.json')).write_text(
    '{ "translations": {\n' + ',\n'.join('    %s : %s' % (quote(key), quote(flat[key])) for key in reference)
    + '\n},"pluralForm" :"' + plural + '"\n}\n', encoding='utf-8')
(folder / (language + '.js')).write_text(
    'OC.L10N.register(\n    "healthbridge",\n    {\n' + ',\n'.join('    %s: %s' % (quote(key), quote(flat[key])) for key in reference)
    + '\n},\n"' + plural + '");\n', encoding='utf-8')
print(language, len(reference))

"""Compiles a gettext .po file into .mo without GNU gettext installed.

Usage: python bin/compile-mo.py languages/fatoorabridge-for-woocommerce-ar.po
With WP-CLI available, `wp i18n make-mo languages` does the same.
"""
import ast
import struct
import sys


def parse(path):
    entries = {}
    msgid = msgid_plural = None
    msgstr = {}
    field = None

    def flush():
        if msgid is not None:
            key = msgid if msgid_plural is None else msgid + '\0' + msgid_plural
            value = msgstr.get(0, '') if msgid_plural is None else '\0'.join(msgstr[i] for i in sorted(msgstr))
            if value or key == '':
                entries[key] = value

    for raw in open(path, encoding='utf-8'):
        line = raw.strip()
        if not line or line.startswith('#'):
            continue
        if line.startswith('msgid_plural '):
            msgid_plural, field = ast.literal_eval(line[13:]), 'plural'
        elif line.startswith('msgid '):
            flush()
            msgid, msgid_plural, msgstr, field = ast.literal_eval(line[6:]), None, {}, 'id'
        elif line.startswith('msgstr['):
            index = int(line[7:line.index(']')])
            msgstr[index], field = ast.literal_eval(line[line.index(']') + 2:]), index
        elif line.startswith('msgstr '):
            msgstr[0], field = ast.literal_eval(line[7:]), 0
        elif line.startswith('"'):
            text = ast.literal_eval(line)
            if field == 'id':
                msgid += text
            elif field == 'plural':
                msgid_plural += text
            else:
                msgstr[field] += text
    flush()
    return entries


def write_mo(entries, path):
    keys = sorted(entries)
    ids, strs, offsets = b'', b'', []
    for k in keys:
        kb, vb = k.encode('utf-8'), entries[k].encode('utf-8')
        offsets.append((len(ids), len(kb), len(strs), len(vb)))
        ids += kb + b'\0'
        strs += vb + b'\0'
    n = len(keys)
    keystart = 7 * 4 + 16 * n
    valuestart = keystart + len(ids)
    table = []
    for o1, l1, _, _ in offsets:
        table += [l1, o1 + keystart]
    for _, _, o2, l2 in offsets:
        table += [l2, o2 + valuestart]
    head = struct.pack('<Iiiiiii', 0x950412de, 0, n, 7 * 4, 7 * 4 + n * 8, 0, 0)
    open(path, 'wb').write(head + struct.pack('<%di' % len(table), *table) + ids + strs)


if __name__ == '__main__':
    for po in sys.argv[1:]:
        entries = parse(po)
        write_mo(entries, po[:-3] + '.mo')
        print('%s: %d entries' % (po[:-3] + '.mo', len(entries) - 1))

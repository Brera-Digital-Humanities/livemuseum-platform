"""Minimal Gutenberg block parser (same grammar as WordPress parse_blocks)."""
import json, re

TOKEN = re.compile(r'<!--\s+(/)?wp:([a-z][a-z0-9_-]*/)?([a-z][a-z0-9_-]*)\s+(\{(?:(?!-->).)*?\}\s+)?(/)?-->', re.S)

def parse_blocks(html):
    root = {'name': None, 'attrs': {}, 'inner': [], 'html': ''}
    stack = [root]
    pos = 0
    for m in TOKEN.finditer(html):
        text = html[pos:m.start()]
        if text:
            stack[-1]['html'] += text
            stack[-1].setdefault('parts', []).append(text)
        pos = m.end()
        closer, ns, name, attrs, void = m.groups()
        full = (ns or '') + name
        if closer:
            block = stack.pop()
            stack[-1]['inner'].append(block)
            stack[-1].setdefault('parts', []).append(block)
        else:
            block = {'name': full, 'attrs': json.loads(attrs) if attrs else {}, 'inner': [], 'html': ''}
            if void:
                stack[-1]['inner'].append(block)
                stack[-1].setdefault('parts', []).append(block)
            else:
                stack.append(block)
    rest = html[pos:]
    if rest:
        stack[-1]['html'] += rest
    while len(stack) > 1:  # unclosed
        b = stack.pop(); stack[-1]['inner'].append(b)
    return [b for b in root['inner']]

#!/usr/bin/env python3 -I
"""Re-export the 1x design references + manifest from the live FigCraft doc (port 7979, "Maple Design System").
Run: python3 -I scripts/export-design.py   (masks are measured from the layer tree, never typed by hand)"""
import sys, os, json
sys.path.insert(0, os.path.expanduser('~/.claude/skills/figcraft-fast/scripts'))
from fclib import *

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = f'{ROOT}/docs/design/1x'
STATE = os.path.expanduser('~/Project/maple-design-system-work/figcraft/build-state.json')

# key -> (unit, frame, route, state)
K = {
 'login-desktop-default': ('10 Login screen', 'Desktop · Default', '/login', 'guest, empty form'),
 'login-desktop-error': ('10 Login screen', 'Desktop · Error', '/login', 'submit a wrong PIN'),
 'login-tablet-default': ('10 Login screen', 'Tablet · Default', '/login', 'guest, empty form, 1024x810 viewport'),
 'dashboard-before-clock-in': ('12 Dashboard', 'Dashboard / Before clock in', '/dashboard', 'cashier signed in, no open shift'),
 'dashboard-shift-active': ('12 Dashboard', 'Dashboard / Shift active', '/dashboard', 'cashier with an open shift'),
 'pos-order-at-cashier': ('13 POS Menu', 'POS Menu / Order at cashier', '/pos', 'new dine-in order with 3 lines'),
 'pos-takeaway-order-at-cashier': ('13 Takeaway', 'Takeaway / Order at cashier', '/pos', 'takeaway order with lines'),
 'pos-incoming-orders': ('13 POS Menu', 'POS Menu / Incoming orders', '/pos', 'Incoming orders panel with pending QR orders'),
 'pos-open-bills': ('13 POS Menu', 'POS Menu / Open bills', '/pos', 'Open bills panel, one bill per table'),
 'pos-ready-panel': ('13 Ready to serve', 'Ready to serve / Panel', '/pos', 'Ready to serve panel open'),
 'pos-ready-toast': ('13 Ready to serve', 'Ready to serve / Toast', '/pos', 'toast right after kitchen marks an order ready'),
 'pos-payment-cash': ('13 POS Menu', 'POS Menu / Payment · Cash', '/pos', 'Payment dialog, cash, bill of Table 4'),
 'pos-payment-with-discount': ('33 Bundles & Discounts', 'POS Menu / Payment with discount', '/pos', 'Payment dialog with discount field filled'),
 'pos-split-by-item': ('13 POS Menu', 'POS Menu / Split bill · by item', '/pos', 'Split bill dialog, by item'),
 'pos-split-pay-share': ('13 POS Menu', 'POS Menu / Split by item · Pay on a guest opens Payment for that share', '/pos', 'pay a guest share from the split bill'),
 'pos-split-all-paid': ('13 POS Menu', 'POS Menu / Split by item · all shares paid, bill closed', '/pos', 'all shares paid, bill closed'),
 'pos-takeaway-paid': ('13 Takeaway', 'Takeaway / Paid', '/pos', 'takeaway paid, pickup number shown'),
 'menu-all-items': ('14 Menu List', 'Menu List / All items', '/menu', 'list'),
 'menu-add-item': ('14 Menu List', 'Menu List / Add item', '/menu', 'Add item side panel'),
 'menu-edit-details': ('14 Menu List', 'Menu List / Edit item · Details', '/menu', 'edit panel, Details tab'),
 'menu-edit-recipe': ('14 Menu List', 'Menu List / Edit item · Recipe', '/menu', 'edit panel, Recipe tab'),
 'kitchen-columns': ('15 Kitchen Display', 'Kitchen Display / Columns', '/kitchen', 'columns with tickets'),
 'kitchen-new-order': ('15 Kitchen Display', 'Kitchen Display / New order', '/kitchen', 'new order just arrived'),
 'queue-tv': ('11 Queue Monitor', 'Queue Monitor / TV 1920 fullscreen', '/queue', 'needs ?token=<queue token> (Settings); 1920x1080'),
 'ingredients-all': ('21 Master Ingredients', 'Master Ingredients / All ingredients', '/ingredients', 'list'),
 'ingredients-edit': ('21 Master Ingredients', 'Master Ingredients / Edit ingredient', '/ingredients', 'edit side panel'),
 'suppliers-all': ('29 Suppliers', 'Suppliers / All suppliers', '/suppliers', 'list'),
 'suppliers-detail': ('29 Suppliers', 'Suppliers / Supplier detail', '/suppliers', 'detail side panel'),
 'users-all': ('23 Users', 'Users / All users', '/users', 'list'),
 'users-edit': ('23 Users', 'Users / Edit user', '/users', 'edit panel for Tazrin Nahar'),
 'users-reset-pin': ('23 Users', 'Users / Reset PIN', '/users', 'Reset PIN dialog for a locked account'),
 'access-roles': ('22 User Access', 'User Access / Roles and permissions', '/access', 'roles matrix (1440x2400)'),
 'access-add-role': ('22 User Access', 'User Access / Add role', '/access', 'Add role dialog (1440x2400)'),
 'tables-all': ('25 Tables', 'Tables / All tables', '/tables', 'list'),
 'tables-edit': ('25 Tables', 'Tables / Edit table', '/tables', 'edit side panel'),
 'tables-print': ('25 Tables', 'Tables / Print QR', '/tables/print', 'print QR dialog (route may be a dialog on /tables)'),
 'goods-receipts-all': ('28 Goods Receipt', 'Goods Receipt / All receipts', '/goods-receipts', 'list'),
 'goods-receipts-new': ('28 Goods Receipt', 'Goods Receipt / New receipt', '/goods-receipts', 'new receipt form (create is a panel/page on this route)'),
 'stock-history': ('27 Stock History', 'Stock History / All movements', '/stock-history', 'list'),
 'settings-general': ('31 Settings', 'Settings / General', '/settings', 'General tab'),
 'settings-printer-receipt': ('31 Settings', 'Settings / Printer & receipt', '/settings', 'Printer & receipt tab'),
}
HIDDEN_NAV = ('Reports', 'POS/Order TV Display', 'POS/Order History', 'POS/Shift Logs', 'Master Data/Customers',
              'Master Data/Parameters', 'Master Data/Stock/Stock Opname')

def png(key):  # MANIFEST_ONLY=1: none; EXPORT_ONLY=a,b: only those keys (no components)
    o = os.environ.get('EXPORT_ONLY')
    return not os.environ.get('MANIFEST_ONLY') and (not o or key in o.split(','))

def kebab(s): return ''.join(c.lower() if c.isalnum() else '-' for c in s).strip('-')

def tree(i, ox, oy, parent=None, out=None):
    n = get(i)
    if n.get('visible') is False: return out
    b = n['absoluteBounds']
    r = dict(id=i, type=n['type'], name=n['name'], text=n.get('characters') or '', parent=parent,
             box=[round(b['x'] - ox), round(b['y'] - oy), round(b['width']), round(b['height'])])
    out.append(r)
    for c in n.get('children', []): tree(c['id'], ox, oy, r, out)
    return out

def masks(nodes, size):
    m = []
    def add(n, why): m.append(dict(box=n['box'], why=why, layer=n['id']))
    nav = [n for n in nodes if n['name'] == 'Nav' and n['parent'] and n['parent']['name'] == 'Sidebar']
    for n in nodes:
        p, nm, t = n['parent'], n['name'], n['type']
        if nm == 'Icon Button' and p and p['name'] == 'Header' and p['type'] == 'INSTANCE' and p['box'][1] < 40: add(n, 'header bell')
        elif nm == 'Sections' and t == 'FRAME': add(n, 'settings section list')
        elif nm == 'Dots': add(n, 'banner dots')
        elif nm == 'QR' and t == 'FRAME' and any(c['name'] == 'modules' for c in nodes if c['parent'] is n): add(n, 'QR code')
        elif nm == 'Clock' and t == 'FRAME': add(n, 'clock')
        elif t == 'TEXT' and nm in ('Date', 'Time') and any(c.isdigit() for c in n['text']): add(n, 'clock/date')
        elif t == 'TEXT' and n['text'] == 'Forgot PIN?': add(n, 'forgot PIN link (no such feature)')
        elif t == 'TEXT' and n['text'].startswith('Since '): add(n, 'shift elapsed time')
        elif nm == 'Payment Method' and any(c['name'] in ('QRIS', 'Debit') for c in nodes if c['parent'] is n): add(n, 'QRIS/Debit option')
        elif nm in ('QRIS', 'Debit') and t == 'FRAME' and n['box'][3] >= 40: add(n, 'QRIS/Debit option')
        elif t == 'TEXT' and n['text'] == 'Split equally': add(p, 'split equally tab')
        elif nm == 'Suggested to buy' and t == 'FRAME': add(n, 'suggested to buy card')
        elif nm == 'Days off' and t == 'FRAME': add(n, 'users days off')
        elif nm == 'Default shift' and t == 'FRAME' and n['box'][2] > 200: add(n, 'users default shift')
        elif t == 'TEXT' and n['text'] == 'Effective from': add(p, 'users effective from')
        elif nm == 'Default shift' and t == 'FRAME':  # table column: header cell x/w, down to the table bottom
            tb = p['parent']
            add(dict(id=n['id'], box=[n['box'][0], tb['box'][1], n['box'][2], tb['box'][3]]), 'users default-shift column')
    for n in nav: add(n, 'sidebar nav list (band; later-module items shift the rest)')
    for x in m:  # clamp to the viewport (the expanded nav frame spills past the screen)
        bx = x['box']; bx[2] = min(bx[2], size[0] - bx[0]); bx[3] = min(bx[3], size[1] - bx[1])
    return m

def main():
    st = json.load(open(STATE))['Maple Design System']
    pages = [p['name'] for p in f.cmd('page.list')]
    assert any(d['name'] == 'Maple Design System' for d in f.cmd('doc.list') if d['active']), 'open "Maple Design System"'
    os.makedirs(f'{OUT}/components', exist_ok=True)
    man = {}
    for key, (unit, frame, route, state) in K.items():
        fid = next(c['id'] for c in get(st['units'][unit]['id'])['children'] if c['name'] == frame)
        if frame.startswith(('Desktop', 'Tablet')):  # login: option A only, cropped to the app screen (no title strip)
            fid = next(c['id'] for c in get(fid)['children'] if c['name'].startswith('Option A'))
            fid = next(c['id'] for c in get(fid)['children'] if c['name'].startswith('Login /'))
        b = get(fid)['absoluteBounds']
        nodes = tree(fid, b['x'], b['y'], None, [])
        w, h = round(b['width']), round(b['height'])
        if png(key): export([fid], f'{OUT}/{key}.png', 1)
        man[key] = dict(frame=frame, page=next(p for p in pages if p[:2] == unit[:2]), node=fid, viewport=[w, h], route=route,
                        state=state, masks=[x['box'] for x in masks(nodes, (w, h))], threshold=0.01)
        man[key]['mask_notes'] = [f"{x['why']} ({x['layer']})" for x in masks(nodes, (w, h))]
    for name, s in st['sets'].items():
        if png(None): export([s['block']], f'{OUT}/components/{kebab(name)}.png', 1)
    json.dump(man, open(f'{OUT}/manifest.json', 'w'), indent=1, ensure_ascii=False)
    print(len(man), 'screens,', len(st['sets']), 'components')

if __name__ == '__main__':
    main()

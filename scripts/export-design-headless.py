#!/usr/bin/env python3 -I
"""Headless 1x references + manifest entries for pages 16-18, 26, 30 (no live FigCraft app needed; uses figcraft-cli).
Run: python3 -I scripts/export-design-headless.py [key ...]   (adds/overwrites only the given keys, default all, in docs/design/1x/manifest.json)"""
import os, re, sys, json, subprocess, tempfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = f'{ROOT}/docs/design/1x'
FILE = os.path.expanduser('~/Project/maple-design-system-work/Maple Design System.figcraft')
# key -> (page, frame name, route, state); frame = inner 1440x960 app screen (no title strip)
K = {
 'pos-split-equally': ('13 Screens · POS Menu', 'POS Menu / Split bill · equally', '/pos', 'Split bill dialog, equally, two of three paid'),
 'orders-all': ('16 Screens · Order History', 'Order History / All orders', '/orders', 'list, Today, all statuses'),
 'orders-detail': ('16 Screens · Order History', 'Order History / Order detail', '/orders', 'order detail side panel open'),
 'orders-void': ('16 Screens · Order History', 'Order History / Void items', '/orders', 'Void items dialog'),
 'shifts-all': ('17 Screens · Shift Logs', 'Shift Logs / All shifts', '/shifts', 'list'),
 'sales-report': ('18 Screens · Sales Report', 'Sales Report / This month', '/reports/sales', 'this month'),
 'opname-list': ('26 Screens · Stock Opname', 'Stock Opname / All counts', '/stock-opname', 'list of counts'),
 'opname-count': ('26 Screens · Stock Opname', 'Stock Opname / Counting', '/stock-opname', 'counting screen (blind count)'),
 'opname-review': ('26 Screens · Stock Opname', 'Stock Opname / Review', '/stock-opname', 'review screen before approval'),
 'parameters': ('30 Screens · Parameters', 'Parameters / Units of measure', '/parameters', 'Units of measure group'),
 'parameters-add-unit': ('30 Screens · Parameters', 'Parameters / Add unit', '/parameters', 'Add unit dialog'),
 'sales-custom-range': ('18 Screens · Sales Report', 'Sales Report / Custom range', '/reports/sales', 'date range picker open'),
 'customers-all': ('24 Screens · Customers', 'Customers / All customers', '/customers', 'list'),
 'customers-detail': ('24 Screens · Customers', 'Customers / Customer detail', '/customers', 'detail panel open'),
 'customers-remove-data': ('24 Screens · Customers', 'Customers / Remove personal data', '/customers', 'Remove personal data confirmation'),
 'attendance-overview': ('19 Screens · Attendance', 'Attendance / Overview', '/reports/attendance', 'week 1, closed week'),
 'attendance-current-week': ('19 Screens · Attendance', 'Attendance / Current week', '/reports/attendance', 'week 2, in progress'),
 'attendance-staff-detail': ('19 Screens · Attendance', 'Attendance / Staff detail', '/reports/attendance', 'staff side panel open'),
 'attendance-change-shift': ('19 Screens · Attendance', 'Attendance / Change shift', '/reports/attendance', 'Change shift dialog, swap picked'),
 'notifications-owner-bell': ('32 Screens · Notifications', 'Notifications / Owner bell', '/dashboard', 'bell panel open'),
 'notifications-cashier-popups': ('32 Screens · Notifications', 'Notifications / Cashier popups', '/pos', 'three popups'),
 'settings-notifications': ('32 Screens · Notifications', 'Settings / Notifications', '/settings', 'Notifications section'),
 'menu-bundles': ('33 Screens · Bundles & Discounts', 'Menu List / Bundles', '/menu', 'Bundles tab list'),
 'menu-edit-bundle': ('33 Screens · Bundles & Discounts', 'Menu List / Edit bundle', '/menu', 'Edit bundle panel open'),
 'pos-payment-discount': ('33 Screens · Bundles & Discounts', 'POS Menu / Payment with discount', '/pos', 'Payment dialog with bundle/discount applied'),
 'settings-banner': ('31 Screens · Settings', 'Settings / Dashboard banner', '/settings', 'Dashboard banner section, slide list'),
 'settings-banner-edit-slide': ('31 Screens · Settings', 'Settings / Edit slide', '/settings', 'Edit slide side panel open'),
 'insights': ('20 Screens · Insights & Forecast', 'Insights & Forecast / Overview', '/insights', 'overview'),
}
TIME = re.compile(r'\d{1,2}:\d{2}|\b(Today|Yesterday|Mon|Tue|Wed|Thu|Fri|Sat|Sun|Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday|Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\b|\b20\d\d\b|\bthis month\b', re.I)

def main():
    tmp = tempfile.mkdtemp()
    subprocess.run(['figcraft-cli', 'convert', FILE, f'{tmp}/d.json'], check=True, capture_output=True)
    n = json.load(open(f'{tmp}/d.json'))['nodes']
    g = lambda i: n[str(i)]
    man = json.load(open(f'{OUT}/manifest.json'))
    for key, (page, frame, route, state) in K.items():
        if sys.argv[1:] and key not in sys.argv[1:]: continue
        fid = int(next(i for i, x in n.items() if x['type'] == 'frame' and x['name'] == frame))
        W, H = round(g(fid)['width']), round(g(fid)['height'])
        ms = []
        def has_export(i): return any(g(c).get('characters', '').startswith('Export') or has_export(c) for c in g(i).get('children', []))
        def walk(i, X0, Y0, par):  # boxes relative to the screen frame (its own offset is skipped)
            x = g(i)
            if x.get('visible') is False: return
            t = x.get('transform', [1, 0, 0, 1, 0, 0]); X, Y = (X0 + t[4], Y0 + t[5]) if par else (0, 0)
            nm, tx, pn = x['name'], x.get('characters') or '', par['name'] if par else ''
            w, h, why = x['width'], x['height'], None
            if nm == 'Icon Button' and pn == 'Header' and Y < 40: why = 'header bell'
            elif nm == 'Photo' and pn == 'Avatar': why = 'user avatar photo (no avatar feature)'
            elif nm == 'Nav' and pn == 'Sidebar': why = 'sidebar nav list (band; later-module items shift the rest)'
            elif x['type'] == 'text' and TIME.search(tx): why = f'clock/date "{tx[:24]}"'
            elif nm == 'Button' and has_export(i): why = 'Export button (export not built)'
            if why:
                bx = [round(X), round(Y), round(w), round(h)]
                bx[2] = min(bx[2], W - bx[0]); bx[3] = min(bx[3], H - bx[1])  # clamp to the viewport
                ms.append((bx, f'{why} ({x["id"]})'))
            for c in x.get('children', []): walk(c, X, Y, x)
        walk(fid, 0, 0, None)
        png = f'{OUT}/{key}.png'
        subprocess.run(['figcraft-cli', 'export', FILE, '--node', str(fid), '--scale', '1', '-o', png], check=True, capture_output=True)
        man[key] = dict(frame=frame, page=page, node=fid, viewport=[W, H], route=route, state=state,
                        masks=[b for b, _ in ms], threshold=0.01, mask_notes=[w for _, w in ms])
    json.dump(man, open(f'{OUT}/manifest.json', 'w'), indent=1)

if __name__ == '__main__':
    main()

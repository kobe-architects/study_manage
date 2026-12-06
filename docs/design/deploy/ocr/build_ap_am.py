# -*- coding: utf-8 -*-
"""
応用情報技術者試験（AP）午前の過去問を「資格学習」の学習カード（kind=exam）にする。

入力（docs/other/261206/am/）:
  {exam}_ap_am_qs.pdf               問題冊子（スキャン画像のみ。文字情報なし）
  output/応用情報_午前_過去問まとめ.xlsx   「全問一覧」シート（問題文・図表・ア〜エ・正解・要点・解説・図解ファイル・原本ページ・要確認）
  output/応用情報_午前_図解/{dir}/{exam}_qNN.png   解説の図解

出力:
  backend/database/data/cards_ap_am.json   cards:import 用
  {out_img}/ap_am/{exam}_qNN.jpg            原本の切り抜き（問 N の見出し行〜次の問の直前。ページをまたぐ問は縦に連結）
  {out_img}/ap_am/{exam}_qNN_z.png          図解（そのままコピー）

原本の切り抜き: ページを 150dpi で描き、行（横方向の射影）に分ける。問の先頭の行は Windows OCR（ja）で行頭の「問N」を
番号つきで探し、そのページで始まるはずの問（Excel の「原本ページ」）が全部見つかればそれを使う。見つからなければ、本文の字下げより
左に出ている行を見出しとみなし、数が合えば使う。どちらでも合わないページは切り抜かない（その問は原本画像なし＝文字だけで出題）。

  PYTHONUTF8=1 python docs/design/deploy/ocr/build_ap_am.py <am_dir> <out_img_dir> <out_json> [<ocr_cache_dir>]
"""
import json
import os
import re
import shutil
import sys
from collections import Counter, defaultdict

import numpy as np
import openpyxl
import pymupdf as fitz
from PIL import Image

DPI = 150

EXAMS = [  # 新しい順（Excel のシート順と同じ）。chapterNo はこの順
    ('2025r07a', '令和7年度秋期', 'R07秋'),
    ('2025r07h', '令和7年度春期', 'R07春'),
    ('2024r06a', '令和6年度秋期', 'R06秋'),
    ('2024r06h', '令和6年度春期', 'R06春'),
    ('2023r05a', '令和5年度秋期', 'R05秋'),
    ('2023r05h', '令和5年度春期', 'R05春'),
    ('2022r04a', '令和4年度秋期', 'R04秋'),
    ('2022r04h', '令和4年度春期', 'R04春'),
    ('2021r03a', '令和3年度秋期', 'R03秋'),
    ('2021r03h', '令和3年度春期', 'R03春'),
    ('2020r02o', '令和2年度10月', 'R02-10月'),
]
FIELD = {'T': 'テクノロジ', 'M': 'マネジメント', 'S': 'ストラテジ'}


def s(v):
    if v is None:
        return None
    v = str(v).strip()
    return v or None


def load_rows(xlsx):
    wb = openpyxl.load_workbook(xlsx, read_only=True)
    ws = wb['全問一覧']
    rows = list(ws.iter_rows(values_only=True))
    hdr = rows[0]
    return [dict(zip(hdr, r)) for r in rows[1:] if r[0]]


def page_lines(gray):
    """ページ画像（numpy uint8）を行に分ける。返り値: [(y0, y1, x0, x1)]（インクのある範囲）"""
    h, w = gray.shape
    ink = gray < 150
    # 端のスキャンのごみ・綴じ跡を避ける
    ink[:, : int(w * 0.06)] = False
    ink[:, int(w * 0.94):] = False
    ink[: int(h * 0.03), :] = False
    rows = ink.sum(axis=1)
    on = rows >= 2
    lines = []
    y = 0
    while y < h:
        if on[y]:
            y0 = y
            while y < h and on[y]:
                y += 1
            y1 = y
            band = ink[y0:y1]
            cols = np.where(band.sum(axis=0) > 0)[0]
            if len(cols) and (y1 - y0) >= 3:
                lines.append([y0, y1, int(cols[0]), int(cols[-1])])
        y += 1
    # 近い行（ルビ・下付きなどで割れた行）をまとめる
    merged = []
    for ln in lines:
        if merged and ln[0] - merged[-1][1] <= 3:
            m = merged[-1]
            m[1] = ln[1]
            m[2] = min(m[2], ln[2])
            m[3] = max(m[3], ln[3])
        else:
            merged.append(ln)
    return merged


_ENG = None


def ocr_heads(gray, cache_file):
    """Windows OCR（ja）で行頭の「問N」を探す。返り値: {N: 行の上端 y}（150dpi の座標）。結果は cache_file に保存して再利用"""
    global _ENG
    if cache_file and os.path.exists(cache_file):
        with open(cache_file, encoding='utf-8') as f:
            lines = json.load(f)
    else:
        import asyncio
        from winrt.windows.globalization import Language
        from winrt.windows.graphics.imaging import BitmapDecoder
        from winrt.windows.media.ocr import OcrEngine
        from winrt.windows.storage.streams import DataWriter, InMemoryRandomAccessStream
        import io

        if _ENG is None:
            _ENG = OcrEngine.try_create_from_language(Language('ja'))

        async def run(png):
            stream = InMemoryRandomAccessStream()
            w = DataWriter(stream.get_output_stream_at(0))
            w.write_bytes(png)
            await w.store_async()
            await w.flush_async()
            dec = await BitmapDecoder.create_async(stream)
            bmp = await dec.get_software_bitmap_async()
            res = await _ENG.recognize_async(bmp)
            out = []
            for line in res.lines:
                ws = [[wd.text, round(wd.bounding_rect.x), round(wd.bounding_rect.y), round(wd.bounding_rect.width), round(wd.bounding_rect.height)] for wd in line.words]
                out.append({'text': line.text, 'words': ws})
            return out

        buf = io.BytesIO()
        Image.fromarray(gray).save(buf, format='PNG')
        lines = asyncio.run(run(buf.getvalue()))
        if cache_file:
            with open(cache_file, 'w', encoding='utf-8') as f:
                json.dump(lines, f, ensure_ascii=False)
    found = {}
    for ln in lines:
        # OCR の行は文字ごとに空白が入る（「問 35 0penFlow」）。空白を詰めると後ろの数字とつながるので空白つきのまま見る
        # 「問 1 0」のように 2 桁が割れることもあるので、割れた 2 桁と 1 桁の両方の読みを候補にする（使うのはページで始まるはずの番号だけ）
        t = ln['text'].strip().translate(str.maketrans('０１２３４５６７８９', '0123456789'))
        if not ln['words']:
            continue
        w0 = ln['words'][0]
        reads = set()
        m = re.match(r'^[問間]\s*([0-9]{1,2})(?![0-9])', t)
        if m:
            reads.add(int(m.group(1)))
        m = re.match(r'^[問間]\s*([0-9]) ([0-9])(?![0-9])', t)
        if m:
            reads.add(int(m.group(1) + m.group(2)))
        for n in reads:
            found.setdefault(n, []).append((w0[2], w0[1]))  # (y, x)
    return found


def footer_cut(lines, h):
    """ページ番号（下端の中央の短い行）より上の最後の行の下端"""
    body = [ln for ln in lines if ln[0] < h * 0.92]
    return body


def main():
    am, out_img, out_json = sys.argv[1], sys.argv[2], sys.argv[3]
    cache = sys.argv[4] if len(sys.argv) > 4 else None  # OCR 結果の置き場（再実行を速くする）
    if cache:
        os.makedirs(cache, exist_ok=True)
    xlsx = os.path.join(am, 'output', '応用情報_午前_過去問まとめ.xlsx')
    zdir = os.path.join(am, 'output', '応用情報_午前_図解')
    img_dir = os.path.join(out_img, 'ap_am')
    os.makedirs(img_dir, exist_ok=True)

    data = load_rows(xlsx)
    by_exam = defaultdict(list)
    for d in data:
        by_exam[s(d['試験'])].append(d)

    zfiles = {}
    for root, _, files in os.walk(zdir):
        for f in files:
            zfiles[f] = os.path.join(root, f)

    items = []
    structure = []
    no = 0
    report = []
    for ci, (code, exam_name, short) in enumerate(EXAMS, start=1):
        rows = sorted(by_exam[exam_name], key=lambda d: int(d['問']))
        assert len(rows) == 80, (exam_name, len(rows))
        start_page = {}
        for d in rows:
            m = re.search(r'p(\d+)', str(d['原本ページ'] or ''))
            start_page[int(d['問'])] = int(m.group(1)) if m else None

        # ---- 原本の切り抜き ----
        doc = fitz.open(os.path.join(am, f'{code}_ap_am_qs.pdf'))
        pages = sorted({p for p in start_page.values() if p})
        first, last = pages[0], pages[-1]
        imgs = {}
        plines = {}
        for p in range(first, min(last + 1, len(doc)) + 1):
            pix = doc[p - 1].get_pixmap(dpi=DPI, colorspace=fitz.csGRAY)
            g = np.frombuffer(pix.samples, dtype=np.uint8).reshape(pix.height, pix.width)
            imgs[p] = g
            plines[p] = footer_cut(page_lines(g), pix.height)
        # 見出しの左端: 各ページの最も左の行の位置の最頻値
        lefts = Counter()
        for p in pages:
            if plines[p]:
                lefts[min(ln[2] for ln in plines[p]) // 4] += 1
        margin = lefts.most_common(1)[0][0] * 4 + 2
        q_on = defaultdict(list)
        for q, p in start_page.items():
            q_on[p].append(q)
        heads = {}
        for p in imgs:
            # まず OCR で「問N」を番号つきで探す（そのページで始まるはずの問が全部見つかればそれを使う）
            found = ocr_heads(imgs[p], os.path.join(cache, f'{code}_p{p:02d}.json') if cache else None)
            txt = [ln for ln in plines[p] if 12 <= ln[1] - ln[0] <= 60]
            left = min((ln[2] for ln in txt), default=0)
            hs = []
            for q in sorted(q_on.get(p, [])):
                cand = [(y, x) for (y, x) in found.get(q, []) if x <= left + 40]
                ln = None
                for (y, x) in cand:
                    ln = next((l for l in plines[p] if l[0] - 8 <= y <= l[1] + 4), None)
                    if ln:
                        break
                if ln is None:
                    hs = None
                    break
                hs.append(ln)
            if hs is not None and q_on.get(p) and all(hs[i][0] < hs[i + 1][0] for i in range(len(hs) - 1)):
                heads[p] = hs
                continue
            if not q_on.get(p):
                # 続きのページ: OCR で見つかった見出し（番号は問わない）
                hs2 = []
                for n, lst in found.items():
                    for (y, x) in lst:
                        if x <= left + 40:
                            ln = next((l for l in plines[p] if l[0] - 8 <= y <= l[1] + 4), None)
                            if ln:
                                hs2.append(ln)
                if hs2:
                    heads[p] = sorted(hs2)
                    continue
            # 見出しの「問」は本文（2 行目以降・選択肢）より約 40px 左に出る。スキャンの傾き・ずれでページ内でも左端が動くので、
            # 上下 ±300px にある文字の行の左端の中央値（＝本文の字下げ）より 22px 以上左にある行を見出しとする
            txt = [ln for ln in plines[p] if 12 <= ln[1] - ln[0] <= 40]
            hs = []
            for ln in txt:
                near = [o[2] for o in txt if abs(o[0] - ln[0]) <= 300]
                ref = float(np.median(near))
                pm = min(near)
                if ln[2] <= ref - 22 and ln[2] - pm <= 10:
                    hs.append(ln)
            heads[p] = hs
        crops = {}
        bad_pages = []
        for p in pages:
            qs = sorted(q_on[p])
            hs = heads[p]
            if len(hs) != len(qs):
                bad_pages.append((p, len(qs), len(hs)))
                continue
            g = imgs[p]
            h, w = g.shape
            body = plines[p]
            bottom = body[-1][1] if body else h
            for i, q in enumerate(qs):
                y0 = hs[i][0]
                y1 = hs[i + 1][0] if i + 1 < len(qs) else bottom
                seg = [ln for ln in body if ln[0] >= y0 and ln[0] < y1]
                if not seg:
                    continue
                parts = [(p, y0, seg[-1][1], min(ln[2] for ln in seg), max(ln[3] for ln in seg))]
                # ページの最後の問が次のページへ続く: 次のページの最初の見出しより前（見出しが無ければ全部）の本文を下に連結
                if i + 1 == len(qs) and q < 80 and (p + 1) in imgs:
                    nh = heads[p + 1]
                    top_end = nh[0][0] if nh else 10 ** 9
                    cont = [ln for ln in plines[p + 1] if ln[0] < top_end]
                    if any(ln[1] - ln[0] >= 12 for ln in cont):  # スキャンのごみ（数 px の点・線）だけなら続きではない
                        parts.append((p + 1, cont[0][0], cont[-1][1], min(ln[2] for ln in cont), max(ln[3] for ln in cont)))
                crops[q] = parts
        if bad_pages:
            report.append(f'{short}: 見出しの数が合わないページ {bad_pages}')

        for d in rows:
            q = int(d['問'])
            no += 1
            pimg = None
            if q in crops:
                parts = crops[q]
                pad = 14
                x0 = max(0, min(pt[3] for pt in parts) - pad)
                x1 = max(pt[4] for pt in parts) + pad
                tiles = []
                for (p, y0, y1, _, _) in parts:
                    g = imgs[p]
                    tiles.append(g[max(0, y0 - pad): min(g.shape[0], y1 + pad), x0: min(g.shape[1], x1)])
                W = max(t.shape[1] for t in tiles)
                gap = 24
                H = sum(t.shape[0] for t in tiles) + gap * (len(tiles) - 1)
                canvas = np.full((H, W), 255, dtype=np.uint8)
                y = 0
                for t in tiles:
                    canvas[y: y + t.shape[0], : t.shape[1]] = t
                    y += t.shape[0] + gap
                fn = f'{code}_q{q:02d}.jpg'
                Image.fromarray(canvas).save(os.path.join(img_dir, fn), quality=82, optimize=True)
                pimg = f'ap_am/{fn}'
            zname = s(d['図解ファイル'])
            aimg = None
            if zname and zname in zfiles:
                zn = f'{code}_q{q:02d}_z.png'
                shutil.copyfile(zfiles[zname], os.path.join(img_dir, zn))
                aimg = f'ap_am/{zn}'
            fld = (s(d['分野']) or '')[:1]
            m = re.search(r'p(\d+)', str(d['原本ページ'] or ''))
            items.append({
                'no': no,
                'chapterNo': ci,
                'chapter': exam_name,
                'section': s(d['分類']),
                'kind': 'exam',
                'front': s(d['問題文']) or '',
                'back': s(d['正解の内容']),
                'extra': {k: v for k, v in {
                    'label': f'問{q}',
                    'q': q,
                    'field': fld if fld in FIELD else None,
                    'figure': s(d['問題中の図表']),
                    'choices': [s(d['ア']) or '', s(d['イ']) or '', s(d['ウ']) or '', s(d['エ']) or ''],
                    'answer': s(d['正解']),
                    'point': s(d['要点']),
                    'explain': s(d['解説']),
                    'check': s(d['要確認']),
                }.items() if v is not None},
                'page': int(m.group(1)) if m else None,
                'bookPage': None,
                'problemImage': pimg,
                'answerImage': aimg,
            })
        structure.append([ci, exam_name, no - 79, no])
        print(f'{short}: margin={margin} 切り抜き {len(crops)}/80 図解 {sum(1 for it in items[-80:] if it["answerImage"])}/80')

    deck = {
        'key': 'ap_am',
        'subject': 'cert',
        'name': 'AP試験(過去問) 午前',
        'shortName': 'AP試験 午前',
        'studentOnly': False,
        'resourceBookTitle': None,
        'structure': structure,
        'sortOrder': 1,
    }
    with open(out_json, 'w', encoding='utf-8') as f:
        json.dump({'deck': deck, 'items': items}, f, ensure_ascii=False, indent=1)
    print('\n'.join(report) or '見出しの数はすべて一致')
    print(f'{len(items)} 枚 → {out_json}')


if __name__ == '__main__':
    main()

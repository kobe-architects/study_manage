# -*- coding: utf-8 -*-
"""
応用情報技術者試験（AP）午後の過去問を「資格学習」の学習カード（kind=exam_pm。1 問 = 1 枚）にする。

入力（docs/other/261206/am/output/）:
  応用情報_午後_過去問まとめ.xlsx
    「問題一覧」  試験・問・分野・タイトル・出題趣旨・問題の概要・要点・設問数・原本ページ・要確認
    「問題本文」  試験・問・段落・本文（図表は文字。｜区切りの行は表）
    「設問・解答」 試験・問・設問（設問1 a など）・設問文・解答群（ア … ／ イ …）・解答例・解説・採点講評
  応用情報_午後_図解/{dir}/{exam}_pm_qNN_K.png   解説の図解（1 問に 1〜3 枚。Excel の図解欄は空なのでファイル名で対応）
原本（問題冊子の PDF）は無いので文字だけで出題する。

出力:
  backend/database/data/cards_ap_pm.json   cards:import 用
  {out_img}/ap_pm/{exam}_qNN_K.png          図解（そのままコピー）

  PYTHONUTF8=1 python docs/design/deploy/ocr/build_ap_pm.py <am_dir> <out_img_dir> <out_json>
"""
import json
import os
import re
import shutil
import sys
from collections import defaultdict

import openpyxl

EXAMS = [  # 新しい順。chapterNo はこの順（午前と同じ）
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
# 分野 → 午前と同じ大分類（テクノロジ／マネジメント／ストラテジ）。出題設定の分野チップに使う
FIELD = {
    '情報セキュリティ': 'T', 'プログラミング': 'T', 'システムアーキテクチャ': 'T', 'ネットワーク': 'T', 'データベース': 'T',
    '組込みシステム開発': 'T', '情報システム開発': 'T',
    'プロジェクトマネジメント': 'M', 'サービスマネジメント': 'M', 'システム監査': 'M',
    '経営戦略': 'S',
}


def s(v):
    if v is None:
        return None
    v = str(v).strip('\n')
    return v if v.strip() else None


def sheet(wb, name):
    rows = list(wb[name].iter_rows(values_only=True))
    head = [str(h) for h in rows[0]]
    return [dict(zip(head, r)) for r in rows[1:] if r[0]]


def parse_choices(g):
    """「ア 機能 ／ イ 権限 ／ …」→ [[記号, 文], ...]"""
    out = []
    for part in re.split(r'\s*／\s*', g or ''):
        part = part.strip()
        if not part:
            continue
        m = re.match(r'^(\S+?)[\s　]+(.*)$', part)
        out.append([m.group(1), m.group(2).strip()] if m else [part, ''])
    return out


def auto_answer(ans, choices):
    """解答群のある設問で、答えが記号だけで決まるもの（順不同の注記つきは除く）→ 記号の並び。決まらなければ None"""
    if not choices or not ans or '順不同' in ans:
        return None
    marks = {c[0] for c in choices}
    # 括弧の中身（記号の説明）を除いてから、読点区切りの記号を拾う
    bare = ans
    while True:
        nb = re.sub(r'（[^（）]*）', '', bare)
        if nb == bare:
            break
        bare = nb
    toks = [t.strip() for t in re.split(r'[，、,]', bare) if t.strip()]
    if toks and all(t in marks for t in toks):
        return toks
    return None


def main():
    am, out_img, out_json = sys.argv[1], sys.argv[2], sys.argv[3]
    xlsx = os.path.join(am, 'output', '応用情報_午後_過去問まとめ.xlsx')
    zdir = os.path.join(am, 'output', '応用情報_午後_図解')
    img_dir = os.path.join(out_img, 'ap_pm')
    os.makedirs(img_dir, exist_ok=True)

    wb = openpyxl.load_workbook(xlsx, read_only=True)
    probs = sheet(wb, '問題一覧')
    paras = defaultdict(list)
    for r in sheet(wb, '問題本文'):
        paras[(str(r['試験']), int(r['問']))].append((int(r['段落']), s(r['本文']) or ''))
    subs = defaultdict(list)
    for r in sheet(wb, '設問・解答'):
        subs[(str(r['試験']), int(r['問']))].append(r)

    zfiles = {}
    for root, _, files in os.walk(zdir):
        for f in files:
            zfiles[f] = os.path.join(root, f)

    by_exam = defaultdict(list)
    for p in probs:
        by_exam[str(p['試験'])].append(p)

    items = []
    structure = []
    no = 0
    n_auto = 0
    n_sub = 0
    for ci, (code, exam_name, short) in enumerate(EXAMS, start=1):
        rows = sorted(by_exam[exam_name], key=lambda d: int(d['問']))
        assert len(rows) == 11, (exam_name, len(rows))
        first_no = no + 1
        for d in rows:
            q = int(d['問'])
            key = (exam_name, q)
            no += 1
            body = [t for _, t in sorted(paras[key])]
            assert body, key
            sq = []
            for r in subs[key]:
                ch = parse_choices(s(r['解答群']))
                ans = s(r['解答例']) or ''
                auto = auto_answer(ans, ch)
                if auto:
                    n_auto += 1
                sq.append({k: v for k, v in {
                    'id': s(r['設問']) or '',
                    'q': s(r['設問文']),
                    'choices': ch or None,
                    'answer': ans,
                    'auto': auto,
                    'explain': s(r['解説']),
                    'review': s(r['採点講評']),
                }.items() if v is not None})
            assert sq, key
            n_sub += len(sq)
            figs = []
            for k in range(1, 10):
                fn = f'{code}_pm_q{q:02d}_{k}.png'
                if fn not in zfiles:
                    break
                shutil.copyfile(zfiles[fn], os.path.join(img_dir, fn))
                figs.append(f'ap_pm/{fn}')
            field = s(d['分野']) or ''
            m = re.search(r'p(\d+)', str(d['原本ページ'] or ''))
            items.append({
                'no': no,
                'chapterNo': ci,
                'chapter': exam_name,
                'section': field,
                'kind': 'exam_pm',
                'front': s(d['タイトル']) or '',
                'back': None,
                'extra': {k: v for k, v in {
                    'label': f'問{q}',
                    'q': q,
                    'field': FIELD.get(field),
                    'aim': s(d['出題趣旨']),
                    'summary': s(d['問題の概要']),
                    'point': s(d['要点']),
                    'paras': body,
                    'qs': sq,
                    'figs': figs or None,
                    'check': s(d['要確認']),
                }.items() if v is not None},
                'page': int(m.group(1)) if m else None,
                'bookPage': None,
                'problemImage': None,
                'answerImage': None,
            })
        structure.append([ci, exam_name, first_no, no])
        print(f'{short}: {len(rows)} 問・設問 {sum(len(it["extra"]["qs"]) for it in items[-len(rows):])}・図解 {sum(len(it["extra"].get("figs", [])) for it in items[-len(rows):])}')

    deck = {
        'key': 'ap_pm',
        'subject': 'cert',
        'name': 'AP試験(過去問) 午後',
        'shortName': 'AP試験 午後',
        'studentOnly': False,
        'resourceBookTitle': None,
        'structure': structure,
        'sortOrder': 2,
    }
    with open(out_json, 'w', encoding='utf-8') as f:
        json.dump({'deck': deck, 'items': items}, f, ensure_ascii=False, indent=1)
    print(f'{len(items)} 問（設問 {n_sub}・記号で自動採点 {n_auto}）→ {out_json}')


if __name__ == '__main__':
    main()

# -*- coding: utf-8 -*-
"""
共通テスト実践模試「公共，政治・経済」（第1〜4回）を「共テ対策」の学習カード（kind=exam。①〜⑨で回答）にする。

入力（docs/other/261206/am/社会/output/）:
  公共政治経済_共通テスト実践模試_まとめ.xlsx  シート「模試第N回」: 回・大問・問・解答番号・配点・正解・問題文（リード文は大問の行）・
      選択肢・解説・問題画像・解説画像（zip 内のパス）・原本ページ・要確認
  公共政治経済_共通テスト実践模試_問題解説画像/模試第N回/第M問_リード文.png・第M問_問K_問題.png・第M問_問K_解説.png
  （シート「2026本試_解答」は問題文が無いので使わない）

出力:
  backend/database/data/cards_kt_pol.json   cards:import 用
  {out_img}/kt_pol/m{N}_b{M}_lead.png・m{N}_b{M}_q{K}.png・m{N}_b{M}_q{K}_e.png  （そのままコピー。名前だけ ASCII に）

  PYTHONUTF8=1 python docs/design/deploy/ocr/build_kyotest_pol.py <social_output_dir> <out_img_dir> <out_json>
"""
import json
import os
import re
import shutil
import sys

import openpyxl

CIRCLED = '①②③④⑤⑥⑦⑧⑨'


def s(v):
    if v is None:
        return None
    v = str(v).strip('\n')
    return v if v.strip() else None


def parse_choices(text):
    """「① …\n② …」→ ['…', '…']（行頭の丸数字で区切る。続きの行は前の選択肢に足す）"""
    out = []
    for line in (text or '').split('\n'):
        m = re.match(r'^\s*([①-⑨])\s*(.*)$', line)
        if m:
            out.append(m.group(2).strip())
        elif out and line.strip():
            out[-1] += '\n' + line.strip()
    return out


def main():
    src, out_img, out_json = sys.argv[1], sys.argv[2], sys.argv[3]
    xlsx = os.path.join(src, '公共政治経済_共通テスト実践模試_まとめ.xlsx')
    idir = os.path.join(src, '公共政治経済_共通テスト実践模試_問題解説画像')
    img_dir = os.path.join(out_img, 'kt_pol')
    os.makedirs(img_dir, exist_ok=True)

    def copy(rel, name):
        if not rel:
            return None
        p = os.path.join(idir, rel)
        if not os.path.isfile(p):
            print('  画像なし:', rel)
            return None
        shutil.copyfile(p, os.path.join(img_dir, name))
        return f'kt_pol/{name}'

    wb = openpyxl.load_workbook(xlsx, read_only=True)
    items = []
    structure = []
    no = 0
    warn = []
    for n in range(1, 5):
        rows = list(wb[f'模試第{n}回'].iter_rows(values_only=True))
        head = [str(h) for h in rows[0]]
        rows = [dict(zip(head, r)) for r in rows[1:] if r[0]]
        chapter = f'模試 第{n}回'
        first_no = no + 1
        lead = {}
        for d in rows:
            big = int(d['大問'])
            if str(d['問']) == 'リード':
                lead[big] = (s(d['問題文（リード文は大問の行）']), copy(s(d['問題画像（zip内）']), f'm{n}_b{big}_lead.png'))
                continue
            q = int(d['問'])
            no += 1
            choices = parse_choices(s(d['選択肢']))
            ans = s(d['正解']) or ''
            marks = list(CIRCLED[: len(choices)])
            if ans not in marks:
                warn.append(f'{chapter} 第{big}問 問{q}: 正解 {ans} が選択肢 {len(choices)} 個の中に無い')
            lt, li = lead.get(big, (None, None))
            pimg = copy(s(d['問題画像（zip内）']), f'm{n}_b{big}_q{q}.png')
            aimg = copy(s(d['解説画像（zip内）']), f'm{n}_b{big}_q{q}_e.png')
            pts = s(d['配点'])
            ansno = s(d['解答番号'])
            items.append({
                'no': no,
                'chapterNo': n,
                'chapter': chapter,
                'section': f'第{big}問',
                'kind': 'exam',
                'front': s(d['問題文（リード文は大問の行）']) or '',
                'back': choices[marks.index(ans)] if ans in marks else None,
                'extra': {k: v for k, v in {
                    'label': f'問{q}',
                    'q': q,
                    'big': big,
                    'ansNo': int(ansno) if ansno and ansno.isdigit() else None,
                    'points': int(pts) if pts and pts.isdigit() else None,
                    'kindLabel': '模試',
                    'marks': marks,
                    'choices': choices,
                    'answer': ans,
                    'explain': s(d['解説（解説PDFより転記）']),
                    'check': s(d['要確認']),
                    'lead': lt,
                    'leadImage': li,
                    'explainImage': True if aimg else None,
                }.items() if v is not None},
                'page': None,
                'bookPage': None,
                'problemImage': pimg,
                'answerImage': aimg,
            })
        structure.append([n, chapter, first_no, no])
        print(f'{chapter}: {no - first_no + 1} 問・リード文 {len(lead)}')

    deck = {
        'key': 'kt_pol',
        'subject': 'kyotest',
        'name': '公共、政治・経済 模試',
        'shortName': '公共、政治・経済',
        'studentOnly': False,
        'resourceBookTitle': None,
        'structure': structure,
        'sortOrder': 1,
    }
    with open(out_json, 'w', encoding='utf-8') as f:
        json.dump({'deck': deck, 'items': items}, f, ensure_ascii=False, indent=1)
    print('\n'.join(warn) or '正解はすべて選択肢の中')
    print(f'{len(items)} 問 → {out_json}')


if __name__ == '__main__':
    main()

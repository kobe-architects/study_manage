"""スクランブル英文法・語法: 手直し済みの Excel（問題データ）と解説画像フォルダから取り込み JSON を作る。

  PYTHONUTF8=1 python build_scramble_excel.py <問題データ.xlsx> <解説画像フォルダ> [--write] [--copy-images]

- Excel は「問題と解答の Excel 出力」（App\\Support\\StudyExcel::grammar）と同じ列（No.・章・Theme・形式・…・備考）。
  シート名 = 問題集名（英文法 / 語法 / 語い / イディオム / 会話表現 / 発音・アクセント / 読解・作文の文法）。
- 解説画像フォルダは 01_英文法/0001.png … 05_会話表現/1365.png（通し番号）、06_発音/発音-0001.png、
  07_アクセント/アクセント-0001.png、08_読解作文/読解作文-0001.png。
  storage/app/private/grammar/<book>/e<no>.png にコピーし explanationImage に入れる（--copy-images）。
- 発音・アクセントは「発音-1」「アクセント-1」の番号を no = 1〜78（発音）・79〜（アクセント）に振り、元の表記を noLabel に残す。
- 既存の scramble_grammar.json から、Excel に無い列（OCR の解説文・解説ページ・教材の問題／解答欄の切り抜き）を引き継ぐ。
  発音・アクセントは番号が変わり旧データの切り抜きもずれているので、切り抜きは引き継がない。
  特別編は教材の問題の切り抜き（下線が見える）だけ引き継ぐ（16〜18 は解答ページが写っているので外す）。
- --write で backend/database/data/scramble_grammar.json を上書き。無しなら旧データとの差分の要約だけ出す。
- 引き継ぎ元は既定で今の scramble_grammar.json。作り直し前の版を使うときは --base=<json>
  （2026-12-02 の作り直しは git の 92c47f6 時点の scramble_grammar.json を base にした）。
"""
import json
import re
import shutil
import sys
from pathlib import Path

import openpyxl

ROOT = Path(__file__).resolve().parents[4]
JSON_PATH = ROOT / 'backend/database/data/scramble_grammar.json'
IMG_ROOT = ROOT / 'backend/storage/app/private/grammar'

BOOKS = [
    # (key, シート名, 解説画像フォルダ)
    ('grammar', '英文法', ['01_英文法']),
    ('usage', '語法', ['02_語法']),
    ('vocab', '語い', ['03_語い']),
    ('idiom', 'イディオム', ['04_イディオム']),
    ('conversation', '会話表現', ['05_会話表現']),
    ('pronunciation', '発音・アクセント', ['06_発音', '07_アクセント']),
    ('special', '読解・作文の文法', ['08_読解作文']),
]
CIRCLED = '①②③④⑤⑥⑦⑧⑨'
FORMAT = {
    '選択': 'choice', '不適切選択': 'choice', '同意語選択': 'choice',
    '誤り指摘': 'error',
    '語句整序': 'order', '並べ替え': 'order', '整序': 'order',
    '空所補充': 'fill', '共通語補充': 'fill',
}
# Excel の書き方では表せない正解の手直し（(book, no) → 上書きする列）
FIXES = {
    # 「remember me [say hello]」: 2 つの空所の組で別解になる。空所ごとの候補にする
    ('conversation', 1318): {'answers': [['remember', 'say'], ['me', 'hello']], 'answerText': 'remember me [say hello]'},
}
# 特別編「最初の英文の下線部と同じ用法」の下線部（Excel には下線が無いので教材の問題から起こした）。
# 番号 → [問題文, 選択肢①, …] ごとの下線にする語句（文字列 1 つ、または複数のタプル）。1 つの文字列だけなら全文に共通
SPECIAL_UNDERLINES = {
    10: 'should', 11: 'could', 12: 'need', 13: 'do', 14: 'would', 15: 'used to',
    16: ['to hear', 'to meet', 'to write', 'to pass', 'to be'],
    17: ['To see', 'to solve', 'To study', 'to stay', 'to say'],
    18: ['to be', 'to be', 'To hear', 'to be', 'to solve'],
    19: ['Walking', 'arriving', 'giving', 'Painting', 'listening'],
    20: ['climbing', 'running', 'holding', 'going', 'running'],
    21: ['coming', 'waiting', 'walking', 'playing', 'Traveling'],
    22: 'that', 23: 'that', 24: 'that', 25: ('It was', 'that'), 26: 'as', 27: 'whatever', 28: 'or',
}


def underline(text, phrases):
    """text の中の語句（大文字小文字を区別しない最初の 1 か所）を ⟨ ⟩ で囲む"""
    for p in (phrases if isinstance(phrases, tuple) else (phrases,)):
        m = re.search(r'(?<![A-Za-z])' + re.escape(p) + r'(?![A-Za-z])', text, re.I)
        if not m:
            raise ValueError(f'下線の語句が見つからない: {p!r} in {text!r}')
        text = text[:m.start()] + '⟨' + m.group(0) + '⟩' + text[m.end():]
    return text


def apply_special_underlines(q):
    spec = SPECIAL_UNDERLINES.get(q['no'])
    if not spec:
        return
    n = 1 + len(q['choices'])
    spec = spec if isinstance(spec, list) else [spec] * n
    assert len(spec) == n, q['no']
    q['question'] = underline(q['question'], spec[0])
    q['choices'] = [underline(c, sp) for c, sp in zip(q['choices'], spec[1:])]
    q['answerText'] = q['choices'][q['answerIndex']]


SPECIAL_CHAPTER_NO = 32  # 特別編（章番号が無いので第31章の次に並べる）


def s(v):
    if v is None:
        return None
    v = str(v).strip()
    return v or None


def split_list(v):
    """「a，b」→ ['a', 'b']（全角読点区切り）"""
    v = s(v)
    if not v:
        return []
    return [x.strip() for x in re.split(r'[，,]\s*', v) if x.strip()] if '，' in v else [v]


def plain(t):
    return re.sub(r'\s+', ' ', (t or '').replace('⟨', '').replace('⟩', '')).strip().lower()


def circled_answer(ans):
    """「② read」→ (1, 'read')"""
    ans = s(ans) or ''
    if ans and ans[0] in CIRCLED:
        return CIRCLED.index(ans[0]), ans[1:].strip()
    return None, ans


def order_answer(question, full, old):
    """整序: 完成文（括弧なし）から「before (並べた部分) after」と並べた部分を作る"""
    m = re.search(r'\(([^)]*/[^)]*)\)', question)
    if old and old.get('answerText') and re.sub(r'[()]', '', old['answerText']) == full:
        return old['answerText'], old.get('answers')
    if not m:
        return full, [[full]]
    before, after = question[:m.start()], question[m.end():]
    if full.startswith(before) and full.endswith(after) and len(full) >= len(before) + len(after):
        inner = full[len(before):len(full) - len(after)] if after else full[len(before):]
        inner = inner.strip()
        return f'{before}({inner}){after}', [[inner]]
    # 前後の文が一致しない（問題文側の手直しなど）ときは完成文全体を正解にする
    print(f'    ! 整序の前後が一致しない: {question!r} / {full!r}')
    return full, [[full]]


def order_chips(question, old):
    m = re.search(r'\(([^)]*/[^)]*)\)', question)
    if old and old.get('question') == question and old.get('choices'):
        return old['choices']
    if not m:
        return None
    return [x.strip() for x in m.group(1).split('/') if x.strip()]


def fill_answers(ans):
    """「up / new，special」→ [['up', 'new'], ['special']]"""
    out = []
    for part in split_list(ans):
        alts = [a.strip() for a in part.split(' / ') if a.strip()]
        if alts:
            out.append(alts)
    return out


def build_row(book, h, r, old, extra_no=None):
    g = lambda name: s(r[h[name]]) if name in h else None  # noqa: E731
    raw_no = g('No.')
    fmt_label = g('形式')
    fmt = FORMAT.get(fmt_label)
    if not fmt:
        raise ValueError(f'{book} {raw_no}: 不明な形式 {fmt_label}')
    chapter = g('章')
    m = re.match(r'第(\d+)章', chapter or '')
    chapter_no = int(m.group(1)) if m else SPECIAL_CHAPTER_NO
    question = g('問題') or ''
    choices = [g(f'選択肢{c}') for c in '①②③④⑤']
    while choices and choices[-1] is None:
        choices.pop()
    q = {
        'no': extra_no if extra_no is not None else int(raw_no),
        'noLabel': raw_no if extra_no is not None else None,
        'chapterNo': chapter_no,
        'chapter': chapter,
        'theme': None,
        'themeLabel': None,
        'format': fmt,
        'formatLabel': fmt_label,
        'importance': g('重要度'),
        'instruction': g('指示'),
        'question': question,
        'choices': None,
        'answerIndex': None,
        'answerText': None,
        'answers': None,
        'answerNote': g('注記'),
        'missing': split_list(g('不足の語句')),
        'unneeded': split_list(g('不要な語句')),
        'translation': g('和訳'),
        'source': g('出典'),
        'note': g('備考'),
        'completed': g('完成文'),
    }
    ans = g('正解')
    if fmt in ('choice', 'error'):
        q['choices'] = choices
        idx, text = circled_answer(ans)
        if idx is None or idx >= len(choices):
            raise ValueError(f'{book} {raw_no}: 正解の番号が読めない {ans!r}')
        q['answerIndex'] = idx
        q['answerText'] = text
        # 発音の「① ⟨a⟩ncient　② p⟨a⟩tient …」のように問題文が選択肢の並びだけなら問題文は出さない
        if book == 'pronunciation' and question.startswith('①'):
            q['question'] = ''
    elif fmt == 'order':
        full = ans or q['completed'] or ''
        q['answerText'], q['answers'] = order_answer(question, full, old)
        q['choices'] = order_chips(question, old)
    else:  # fill
        q['answers'] = fill_answers(ans)
        # 生の表記（「a [b], c」）。採点・表示は answers を使う
        if old and old.get('answers') == q['answers'] and old.get('answerText'):
            q['answerText'] = old['answerText']
        else:
            q['answerText'] = ', '.join(alts[0] + ''.join(f' [{a}]' for a in alts[1:]) for alts in q['answers'])
    return q


def load_old(path=None):
    data = json.loads(Path(path or JSON_PATH).read_text(encoding='utf-8'))
    return {b['key']: {q['no']: q for q in b['questions']} for b in data['books']}, data


def find_images(img_dir, folders):
    """解説画像: 番号 → パス（発音・アクセントは '発音-1' のようなキー）"""
    out = {}
    for f in folders:
        for p in sorted((img_dir / f).glob('*.png')):
            stem = p.stem
            m = re.match(r'^(?:(発音|アクセント|読解作文)-)?0*(\d+)$', stem)
            if not m:
                print('    ! 画像名が読めない', p)
                continue
            prefix, n = m.group(1), int(m.group(2))
            key = f'{prefix}-{n}' if prefix in ('発音', 'アクセント') else str(n)
            out[key] = p
    return out


def main():
    args = [a for a in sys.argv[1:] if not a.startswith('--')]
    write = '--write' in sys.argv
    copy_images = '--copy-images' in sys.argv
    xlsx, img_dir = Path(args[0]), Path(args[1])
    wb = openpyxl.load_workbook(xlsx, read_only=True)
    base = next((a.split('=', 1)[1] for a in sys.argv if a.startswith('--base=')), None)
    old_by, old_data = load_old(base)
    books_out = []
    for key, sheet, folders in BOOKS:
        rows = list(wb[sheet].iter_rows(values_only=True))
        h = {name: i for i, name in enumerate(rows[0]) if name}
        rows = [r for r in rows[1:] if any(c is not None for c in r)]
        old = old_by.get(key, {})
        images = find_images(img_dir, folders)
        qs = []
        theme_ids = {}
        pron_count = sum(1 for r in rows if str(r[0]).startswith('発音-'))
        for r in rows:
            raw = str(r[0]).strip()
            extra_no = None
            if key == 'pronunciation':
                kind, n = raw.split('-')
                extra_no = int(n) if kind == '発音' else pron_count + int(n)
            # 旧データ（同じ番号。発音・アクセントは番号がずれるので後で選択肢の文字から探す）
            o = None if key == 'pronunciation' else old.get(int(raw))
            q = build_row(key, h, r, o, extra_no)
            # Theme: 数字ならそのまま。発音・アクセント（Point n / Rule n / その他…）と特別編は出てきた順の番号 + 表示名
            th = s(r[h['Theme']])
            if key in ('pronunciation', 'special'):
                theme_ids.setdefault(th, len(theme_ids) + 1)
                q['theme'] = theme_ids[th]
                q['themeLabel'] = th
            else:
                q['theme'] = int(th)
            img_key = raw if key == 'pronunciation' else str(q['no'])
            p = images.get(img_key)
            if not p:
                print(f'    ! 解説画像なし {key} {raw}')
            q['explanationImage'] = f'{key}/e{q["no"]}.png' if p else None
            q['_img_src'] = str(p) if p else None
            # 旧データから引き継ぐ列
            q['explanation'] = o.get('explanation') if o else None
            q['explanationPage'] = o.get('explanationPage') if o else None
            q['problemImage'] = o.get('problemImage') if o else None
            q['answerImage'] = o.get('answerImage') if o else None
            q['choiceCount'] = None
            q.update(FIXES.get((key, q['no']), {}))
            if key == 'special':
                apply_special_underlines(q)
            qs.append(q)
        if key == 'pronunciation':
            match_pronunciation(qs, old)
        if key == 'special':
            for q in qs:
                o = old.get(q['no'])
                q['explanation'] = None  # 旧データの OCR は番号ずれを含むので使わない（解説は画像）
                q['explanationPage'] = o.get('explanationPage') if o else None
                q['problemImage'] = o.get('problemImage') if o and q['no'] not in (16, 17, 18) else None
                q['answerImage'] = None  # 旧データの解答欄の切り抜きは答えの記号だけで分かりにくいので出さない
        nos = [q['no'] for q in qs]
        assert len(nos) == len(set(nos)), f'{key}: 番号の重複'
        books_out.append({'key': key, 'name': sheet, 'questions': qs})
        report(key, qs, old)

    if copy_images:
        n = 0
        for b in books_out:
            (IMG_ROOT / b['key']).mkdir(parents=True, exist_ok=True)
            for q in b['questions']:
                if q['_img_src']:
                    shutil.copyfile(q['_img_src'], IMG_ROOT / q['explanationImage'])
                    n += 1
        print(f'解説画像をコピー: {n} 枚 → {IMG_ROOT}')
    for b in books_out:
        for q in b['questions']:
            q.pop('_img_src', None)
    if write:
        JSON_PATH.write_text(json.dumps({'books': books_out}, ensure_ascii=False, indent=1) + '\n', encoding='utf-8')
        print('書き込み:', JSON_PATH)


def match_pronunciation(qs, old):
    """発音・アクセントは旧データと番号がずれるので、選択肢（または問題文）の文字が一致する旧データから解説ページだけ引き継ぐ"""
    def sig(q):
        if q.get('choices') and q['format'] == 'choice' and not re.search(r'・', q.get('question') or ''):
            return 'c:' + '|'.join(plain(c) for c in q['choices'])
        return 'q:' + plain(q.get('question'))
    old_sig = {}
    for o in old.values():
        if o.get('choices'):
            old_sig.setdefault('c:' + '|'.join(plain(c) for c in o['choices']), o)
        if o.get('question'):
            old_sig.setdefault('q:' + plain(o['question']), o)
    hit = 0
    for q in qs:
        o = old_sig.get(sig(q))
        if o:
            hit += 1
            q['explanationPage'] = o.get('explanationPage')
        # 旧データの切り抜きは OCR の番号ずれで別の問題が写っているものがある（アクセント-147 に 95・96 など）ので使わない
        q['problemImage'] = None
        q['answerImage'] = None
        q['explanation'] = None
    print(f'    発音・アクセント: 旧データの切り抜きを引き継いだ {hit} / {len(qs)} 問')


COMPARE = ['chapterNo', 'chapter', 'theme', 'format', 'formatLabel', 'importance', 'instruction', 'question', 'choices',
           'answerIndex', 'answerText', 'answers', 'answerNote', 'missing', 'unneeded', 'translation', 'source', 'note']


def report(key, qs, old):
    from collections import Counter
    diff = Counter()
    for q in qs:
        o = old.get(q['no'])
        if not o:
            diff['(新規)'] += 1
            continue
        for k in COMPARE:
            a, b = q.get(k), o.get(k)
            if k in ('missing', 'unneeded'):
                a, b = a or [], b or []
            if a != b:
                diff[k] += 1
    print(f'  {key}: {len(qs)} 問（旧 {len(old)} 問）', dict(Counter(q['format'] for q in qs)), '変更列:', dict(diff))


if __name__ == '__main__':
    main()

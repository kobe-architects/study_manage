import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../api/api_client.dart';
import '../models/quiz.dart';
import '../services/prefs_service.dart';
import '../state/vocab_state.dart';
import '../theme.dart';
import '../widgets/common.dart';
import '../widgets/section_picker.dart';
import 'quiz_screen.dart';

/// クイズの出題設定（Web 版 QuizView の「home」フェーズ）
class QuizSetupScreen extends StatefulWidget {
  const QuizSetupScreen({super.key});

  @override
  State<QuizSetupScreen> createState() => _QuizSetupScreenState();
}

class _QuizSetupScreenState extends State<QuizSetupScreen> {
  Set<int> _secSel = {};
  final Set<int> _impSel = {};
  final Set<String> _labelSel = {};
  String _quizType = 'choice';
  bool _ordered = true;
  int _count = 10;
  bool _incorrectOnly = false;
  final _countCtl = TextEditingController();
  final _fromCtl = TextEditingController();
  final _toCtl = TextEditingController();
  bool _starting = false;
  int? _loadedFor;

  static const _countChoices = [10, 20, 30, 50, 0];

  @override
  void initState() {
    super.initState();
    final prefs = context.read<PrefsService>();
    _quizType = prefs.quizType;
    _ordered = prefs.quizOrdered;
    _count = prefs.quizCount;
    _countCtl.text = _count > 0 ? '$_count' : '';
    _loadSectionSelection();
  }

  @override
  void dispose() {
    _countCtl.dispose();
    _fromCtl.dispose();
    _toCtl.dispose();
    super.dispose();
  }

  /// 単語帳ごとに記憶した出題セクションを復元
  void _loadSectionSelection() {
    final vocab = context.read<VocabState>();
    final rid = vocab.resource?.id;
    if (rid == null || rid == _loadedFor) return;
    _loadedFor = rid;
    final valid = vocab.sections.map((s) => s.id).toSet();
    _secSel = context.read<PrefsService>().sectionSelection(rid).where(valid.contains).toSet();
  }

  int? get _rangeFrom => int.tryParse(_fromCtl.text.trim());
  int? get _rangeTo => int.tryParse(_toCtl.text.trim());
  bool get _rangeActive {
    final f = _rangeFrom;
    final t = _rangeTo;
    return f != null && t != null && f >= 1 && t >= f;
  }

  /// 絞り込み後の対象語数（Web 版 printWords と同じ）
  int get _targetWordCount {
    final vocab = context.read<VocabState>();
    return vocab
        .filterWords(
          sectionIds: _rangeActive ? null : _secSel,
          importances: _impSel,
          labels: _labelSel,
          rangeFrom: _rangeActive ? _rangeFrom : null,
          rangeTo: _rangeActive ? _rangeTo : null,
        )
        .length;
  }

  void _setCount(int v) {
    _count = v;
    _countCtl.text = v > 0 ? '$v' : '';
  }

  void _onRangeChanged() {
    setState(() {
      // 番号範囲を指定したら、その語数を問題数に自動設定（Web 版と同じ）
      if (_rangeActive) _setCount(_rangeTo! - _rangeFrom! + 1);
    });
  }

  QuizSettings _settings() => QuizSettings(
        sectionIds: _rangeActive ? const [] : (_secSel.toList()..sort()),
        rangeFrom: _rangeActive ? _rangeFrom : null,
        rangeTo: _rangeActive ? _rangeTo : null,
        quizType: _quizType,
        count: _count,
        ordered: _ordered,
        importances: _impSel.isEmpty ? null : (_impSel.toList()..sort()),
        labels: _labelSel.isEmpty ? null : _labelSel.toList(),
      );

  Future<void> _start() async {
    if (_starting) return;
    final vocab = context.read<VocabState>();
    final prefs = context.read<PrefsService>();
    final rid = vocab.resource?.id;
    if (rid == null) return;
    final poolCount = _targetWordCount;
    if (poolCount == 0) {
      showSnack(context, '対象の単語がありません');
      return;
    }
    setState(() => _starting = true);
    try {
      var settings = _settings();
      if (_incorrectOnly) {
        // 誤答した単語のみ: 直近 1 ヶ月の誤答を対象
        final since = DateTime.now();
        final words = await vocab.fetchIncorrect(since: DateTime(since.year, since.month - 1, since.day));
        if (!mounted) return;
        if (words.isEmpty) {
          showSnack(context, '誤答した単語がありません');
          return;
        }
        settings = settings.copyWith(vocabularyIds: words.map((w) => w.id).toList());
      }
      final n = await vocab.startQuiz(settings);
      if (!mounted) return;
      if (n == 0) {
        showSnack(context, '対象の単語がありません');
        return;
      }
      await prefs.setSectionSelection(rid, _secSel);
      await prefs.setQuizType(_quizType);
      await prefs.setQuizOrdered(_ordered);
      await prefs.setQuizCount(_count);
      if (!mounted) return;
      await Navigator.of(context).push(
        MaterialPageRoute<void>(
          builder: (_) => QuizScreen(settings: settings, poolCount: _incorrectOnly ? null : poolCount),
        ),
      );
    } catch (e) {
      if (mounted) showSnack(context, apiErrorMessage(e));
    } finally {
      if (mounted) setState(() => _starting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final vocab = context.watch<VocabState>();
    _loadSectionSelection();
    final sections = vocab.sections;
    final selCount = _targetWordCount;
    final selectedSections = _secSel.length;
    return Scaffold(
      appBar: AppBar(title: Text(vocab.resource?.name ?? 'クイズ')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 4, 16, 16),
        children: [
          AppCard(
            child: SectionPicker(
              sections: sections,
              selected: _secSel,
              onChanged: (v) => setState(() => _secSel = v),
              emptyHint: '未選択のときは全セクションから出題します',
            ),
          ),
          const SizedBox(height: 12),
          AppCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const SectionLabel('重要度'),
                Wrap(
                  spacing: 7,
                  runSpacing: 7,
                  children: [
                    for (final (v, t) in const [(0, '無印'), (1, '★'), (2, '★★')])
                      PillButton(
                        label: t,
                        selected: _impSel.contains(v),
                        onTap: () => setState(() => _impSel.contains(v) ? _impSel.remove(v) : _impSel.add(v)),
                      ),
                  ],
                ),
                const SizedBox(height: 14),
                const SectionLabel('ラベル'),
                Wrap(
                  spacing: 7,
                  runSpacing: 7,
                  children: [
                    for (final (v, t) in const [('easy', '易'), ('normal', '普'), ('hard', '難')])
                      PillButton(
                        label: t,
                        selected: _labelSel.contains(v),
                        onTap: () => setState(() => _labelSel.contains(v) ? _labelSel.remove(v) : _labelSel.add(v)),
                      ),
                  ],
                ),
                const SizedBox(height: 14),
                const SectionLabel('出題対象'),
                SegControl<bool>(
                  options: const {false: 'すべて', true: '誤答した単語（1ヵ月）'},
                  value: _incorrectOnly,
                  onChanged: (v) => setState(() => _incorrectOnly = v),
                ),
              ],
            ),
          ),
          const SizedBox(height: 12),
          AppCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    const Expanded(child: SectionLabel('形式')),
                    SegControl<String>(
                      options: const {'choice': '4択', 'input': '入力'},
                      value: _quizType,
                      onChanged: (v) => setState(() => _quizType = v),
                    ),
                  ],
                ),
                const SizedBox(height: 10),
                Row(
                  children: [
                    const Expanded(child: SectionLabel('出題順')),
                    SegControl<bool>(
                      options: const {true: '順番', false: 'ランダム'},
                      value: _ordered,
                      onChanged: (v) => setState(() => _ordered = v),
                    ),
                  ],
                ),
                const SizedBox(height: 6),
                Text(
                  _ordered ? '単語帳の順に出題します。問題数を指定すると、全問正解で続きに進めます' : '復習期限・苦手・新規をまぜて出題します（問題数を指定したとき）',
                  style: const TextStyle(fontSize: 11, color: AppColors.faint),
                ),
                const SizedBox(height: 14),
                const SectionLabel('問題数'),
                Row(
                  children: [
                    Expanded(
                      child: Wrap(
                        spacing: 7,
                        runSpacing: 7,
                        children: [
                          for (final c in _countChoices)
                            PillButton(
                              label: c == 0 ? 'すべて' : '$c問',
                              selected: _count == c,
                              onTap: () => setState(() => _setCount(c)),
                            ),
                        ],
                      ),
                    ),
                    const SizedBox(width: 10),
                    SizedBox(
                      width: 72,
                      child: TextField(
                        controller: _countCtl,
                        keyboardType: TextInputType.number,
                        inputFormatters: [FilteringTextInputFormatter.digitsOnly],
                        textAlign: TextAlign.center,
                        decoration: const InputDecoration(hintText: '全件', contentPadding: EdgeInsets.symmetric(horizontal: 8, vertical: 10), isDense: true),
                        onChanged: (v) => setState(() => _count = int.tryParse(v) ?? 0),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 14),
                SectionLabel(
                  '番号で指定（No.）',
                  trailing: _rangeActive || _fromCtl.text.isNotEmpty || _toCtl.text.isNotEmpty
                      ? TextButton(
                          onPressed: () {
                            _fromCtl.clear();
                            _toCtl.clear();
                            setState(() {});
                          },
                          child: const Text('クリア', style: TextStyle(color: AppColors.faint)),
                        )
                      : null,
                ),
                Row(
                  children: [
                    Expanded(child: _numField(_fromCtl, 'から')),
                    const Padding(padding: EdgeInsets.symmetric(horizontal: 10), child: Text('〜', style: TextStyle(color: AppColors.faint))),
                    Expanded(child: _numField(_toCtl, 'まで')),
                  ],
                ),
                const SizedBox(height: 6),
                Text(
                  _rangeActive ? '番号範囲を指定中はセクションの選択は使いません' : '単語帳の通し番号で範囲を指定できます（セクション選択より優先）',
                  style: const TextStyle(fontSize: 11, color: AppColors.faint),
                ),
                const SizedBox(height: 6),
                // 正解・不正解の効果音（設定画面と同じ値。既定はオフ）
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('効果音', style: TextStyle(fontSize: 13)),
                  subtitle: const Text('解答したときに正解・不正解の音を鳴らす', style: TextStyle(fontSize: 11, color: AppColors.faint)),
                  value: context.read<PrefsService>().soundEnabled,
                  onChanged: (v) async {
                    await context.read<PrefsService>().setSoundEnabled(v);
                    if (mounted) setState(() {});
                  },
                ),
              ],
            ),
          ),
        ],
      ),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 12),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(
                _rangeActive
                    ? 'No.$_rangeFrom〜$_rangeTo・$selCount語'
                    : selectedSections == 0
                        ? '全セクション・$selCount語'
                        : '$selectedSectionsセクション・$selCount語',
                style: const TextStyle(fontSize: 12, color: AppColors.mut),
              ),
              const SizedBox(height: 8),
              FilledButton(
                onPressed: _starting || vocab.loading ? null : _start,
                child: _starting
                    ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                    : Text(_count > 0 && _count < selCount ? 'クイズ開始（$_count問 / $selCount語）' : 'クイズ開始（$selCount語）'),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _numField(TextEditingController ctl, String hint) => TextField(
        controller: ctl,
        keyboardType: TextInputType.number,
        inputFormatters: [FilteringTextInputFormatter.digitsOnly],
        textAlign: TextAlign.center,
        decoration: InputDecoration(hintText: hint, isDense: true, contentPadding: const EdgeInsets.symmetric(horizontal: 8, vertical: 10)),
        onChanged: (_) => _onRangeChanged(),
      );
}

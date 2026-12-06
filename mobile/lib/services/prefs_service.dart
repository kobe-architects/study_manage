import 'package:shared_preferences/shared_preferences.dart';

/// 端末に残す設定（Web 版の localStorage に相当）
class PrefsService {
  PrefsService(this._prefs);

  final SharedPreferences _prefs;

  static Future<PrefsService> load() async => PrefsService(await SharedPreferences.getInstance());

  // ---- サーバー ----
  String? get apiBase => _prefs.getString('api_base');
  Future<void> setApiBase(String? value) =>
      value == null || value.isEmpty ? _prefs.remove('api_base') : _prefs.setString('api_base', value);

  // ---- 単語帳の選択 ----
  int? get resourceId => _prefs.getInt('resource_id');
  Future<void> setResourceId(int id) => _prefs.setInt('resource_id', id);

  /// 単語帳ごとの出題セクション（最後の選択を記憶。既定は全解除）
  List<int> sectionSelection(int resourceId) =>
      (_prefs.getStringList('secsel_$resourceId') ?? const []).map(int.tryParse).whereType<int>().toList();
  Future<void> setSectionSelection(int resourceId, Iterable<int> ids) =>
      _prefs.setStringList('secsel_$resourceId', ids.map((e) => e.toString()).toList());

  // ---- クイズ設定 ----
  String get quizType => _prefs.getString('quiz_type') ?? 'choice';
  Future<void> setQuizType(String v) => _prefs.setString('quiz_type', v);

  bool get quizOrdered => _prefs.getBool('quiz_ordered') ?? true;
  Future<void> setQuizOrdered(bool v) => _prefs.setBool('quiz_ordered', v);

  int get quizCount => _prefs.getInt('quiz_count') ?? 10;
  Future<void> setQuizCount(int v) => _prefs.setInt('quiz_count', v);

  // ---- フラッシュカード ----
  int get flashWordSeconds => _prefs.getInt('fc_word_sec') ?? 5;
  int get flashMeaningSeconds => _prefs.getInt('fc_meaning_sec') ?? 3;
  Future<void> setFlashSeconds({required int word, required int meaning}) async {
    await _prefs.setInt('fc_word_sec', word);
    await _prefs.setInt('fc_meaning_sec', meaning);
  }

  // ---- 音 ----
  bool get ttsEnabled => _prefs.getBool('tts_enabled') ?? true;
  Future<void> setTtsEnabled(bool v) => _prefs.setBool('tts_enabled', v);

  /// 正解・不正解の効果音（既定はオフ。ユーザー指示 2026-12-07）
  bool get soundEnabled => _prefs.getBool('sound_enabled') ?? false;
  Future<void> setSoundEnabled(bool v) => _prefs.setBool('sound_enabled', v);
}

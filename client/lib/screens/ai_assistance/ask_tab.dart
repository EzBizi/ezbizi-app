import 'dart:async';
import 'dart:math' as math;
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:pasteboard/pasteboard.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/soft_keyboard.dart';
import '../../core/api_client.dart';
import '../../core/deep_links.dart';
import '../../core/ez_ai_here.dart';
import '../../core/files.dart';
import '../../core/mic_dictation.dart';
import '../../core/pasted_image.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../email/message_html.dart';
import '../../widgets/version_history_panel.dart';
import '../../widgets/pdf_view.dart';
import '../../widgets/ez_ai_presence.dart';
import '../../core/timestamps.dart';
import '../../widgets/error_note.dart';
import '../../widgets/list_search.dart';

/// AI Assistance › EzAI (design 220, layout A, Jose 2026-12-01).
///
/// A conversation with EzBizi about EzBizi, and a line to the EzBizi team
/// (Jose 2026-12-02: "a sort of relay to you directly"). How-to questions are
/// answered at once; a change, fix or feature goes to the team, who reply in
/// the same thread ("EzBizi team") with a status the list shows: Received,
/// Building, Merged in 0.0.NNNN, Live, Needs Jose. Grok owns the endpoints
/// (`/ask/threads`); every thread is private to the person asking.
class AskTab extends StatefulWidget {
  const AskTab({
    super.key,
    required this.api,
    required this.formats,
    this.pickFile,
    this.clipboardImage = _clipboardImage,
    this.mic,
    this.session,
  });

  static Future<List<int>?> _clipboardImage() => Pasteboard.image;

  final ApiClient api;
  final DisplayFormats formats;

  /// The file dialog. A parameter so a test can hand back a file.
  /// A test's file; null is Files.pickFrom (Photo Library / Take Photo / Files on a phone).
  final Future<PickedBytes?> Function({String accept})? pickFile;

  /// The clipboard's picture, or null.
  final Future<List<int>?> Function() clipboardImage;

  /// The microphone for dictation; null is the real one.
  final MicDictation? mic;

  /// The signed-in session: its Company · Branch rides with each message, and
  /// EzAI switches it when asked (Jose 12-02). Null in tests that need neither.
  final Session? session;

  @override
  State<AskTab> createState() => _AskTabState();
}

/// Same list and limit as Suggestions (Suggestion::FILE_EXTENSIONS).
const _accept = '.png,.jpg,.jpeg,.gif,.webp,.heic,.heif,.pdf,.md,.txt';
const _maxFiles = 5;

class _AskTabState extends State<AskTab> {
  List<Map<String, dynamic>>? _threads;
  String? _listError;
  String _query = '';

  /// The open conversation; null with [_open] true is a new question.
  String? _selected;
  Map<String, dynamic>? _thread;
  bool _open = false;

  /// Bar 12-03, "the conversation view is too small": the list folds away.
  bool _listHidden = false;

  /// Build's side panel (Jose 12-03): what it is about and what the team sent.
  bool _panelOpen = true;

  /// On a narrow screen the panel takes the chat's place.
  bool _panelOnly = false;

  /// The output open in the viewer: (message, file).
  (Map, Map)? _viewing;

  final _composer = TextEditingController();
  final List<PickedBytes> _files = [];
  final _scroll = ScrollController();

  /// What was just sent, shown at once while EzBizi answers (up to ~75 s).
  String? _waitingOn;

  /// The thread whose answer is being waited for, so Stop can name it.
  String? _waitingThread;
  String? _error;
  bool _busy = false;

  bool _confirmDelete = false;

  /// The thread being renamed in place (Jose 12-02), and its box.
  String? _renaming;
  final _rename = TextEditingController();

  /// Attached pictures, fetched once with the session's own token.
  final Map<String, Future<List<int>?>> _pictures = {};

  /// Dictation (Jose 12-02): listening since, and the wait for the words.
  late final MicDictation _mic = widget.mic ?? MicDictation();
  DateTime? _listeningSince;
  Timer? _listenTicker;
  bool _transcribing = false;

  /// The conversation whose Delete is waiting for its confirm, in its row.
  String? _rowDelete;

  /// The live trace (Jose 12-02 "feel alive"): the turn's real steps, polled
  /// while EzAI works, and the answer that types out when it lands.
  List<Map> _liveSteps = const [];

  /// The microphone's levels for this recording (one stream per recording).
  Stream<double>? _levels;
  Timer? _stepPoll;
  String? _justArrived;

  /// The mode a new conversation starts in (Jose 12-02): Assistant is Grok,
  /// Build goes to the EzBizi team. Only Build holders see the toggle.
  String _mode = 'assistant';

  /// Assistant needs EzAI (ask_ezbizi.view); Build the build grant;
  /// Suggestions is everyone's (Jose 12-03: "worried about permissions").
  /// No session (tests of the chat alone): Assistant.
  bool get _canAsk => widget.session?.me?.can('ask_ezbizi.view') ?? true;

  List<String> get _modes => [
    if (_canAsk) 'assistant',
    if (_canBuild) 'build',
    'suggestion',
  ];

  bool get _suggestionOpen => _selected?.startsWith('s:') ?? false;

  /// What EzAI offers on the record open behind it (12-03, phase 2).
  static const _hereActions = {
    'job': ['Summarize this job', "What's next on this job?"],
    'lead': ['Summarize this lead', 'Draft a reply to this lead'],
    'customer': ['Summarize this customer', 'Their open jobs'],
    'task': ['Summarize this task', "What's left on this task?"],
  };
  bool get _canBuild => widget.session?.me?.can('ask_ezbizi.build') ?? false;

  String? get _view {
    final scope = widget.session?.me?.scope;
    if (scope == null) return null;
    return scope.type == 'organization'
        ? 'organization'
        : '${scope.type}:${scope.id}';
  }

  /// The action whose first Confirm asked for a second one.
  String? _confirmAgain;

  @override
  void initState() {
    super.initState();
    if (!_canAsk) _mode = 'suggestion';
    DeepLinks.pending.addListener(_takeSuggestionLink);
    _loadList();
  }

  /// /suggestions and a suggestion's notification open its conversation.
  String? _wantSuggestion;

  void _takeSuggestionLink() {
    final link = DeepLinks.take('suggestions');
    if (link == null || link.type != 'suggestion') return;
    _wantSuggestion = 's:${link.id}';
    if (_threads != null) _openThread(_wantSuggestion!);
  }

  @override
  void dispose() {
    _composer.dispose();
    _rename.dispose();
    _scroll.dispose();
    _listenTicker?.cancel();
    _stepPoll?.cancel();
    DeepLinks.pending.removeListener(_takeSuggestionLink);
    _searchDebounce?.cancel();
    _sectionName.dispose();
    if (_listeningSince != null) unawaited(_mic.cancel());
    super.dispose();
  }

  static List<Map<String, dynamic>> _list(Object? data) => [
    for (final row in data is List ? data : const [])
      if (row is Map) Map<String, dynamic>.from(row),
  ];

  /// Their conversations, and their suggestions as conversations too (the
  /// lightbulb rows): the same records the Suggestions screen kept.
  Future<void> _loadList() async {
    final r = _canAsk ? await widget.api.get('/ask/threads') : null;
    final s = await widget.api.get('/suggestions');
    if (!mounted) return;
    final suggestions = [
      for (final x in s.ok ? _list(s.data) : const <Map<String, dynamic>>[])
        if (x['body'] is String)
          {
            'id': 's:${x['id']}',
            'title': '${x['body']}'.replaceAll(RegExp(r'\s+'), ' '),
            'mode': 'suggestion',
            'status': x['status'],
            'release_version': x['release_version'],
            'updated_at': x['decided_at'] ?? x['created_at'],
            'suggestion': x,
          },
    ];
    final rows = [
      ...(r?.ok ?? false) ? _list(r!.data) : const <Map<String, dynamic>>[],
      ...suggestions,
    ];
    // Pinned first, then the newest.
    rows.sort((a, b) {
      final p = (b['pinned'] == true ? 1 : 0) - (a['pinned'] == true ? 1 : 0);
      return p != 0
          ? p
          : '${b['updated_at'] ?? ''}'.compareTo('${a['updated_at'] ?? ''}');
    });
    setState(() {
      _threads = rows;
      _listError = r == null || r.ok ? null : r.message;
    });
    _takeSuggestionLink();
    if (_wantSuggestion case final want?) {
      _wantSuggestion = null;
      if (rows.any((t) => t['id'] == want)) await _openThread(want);
    }
  }

  /// A suggestion drawn as a conversation: what they wrote, then where the
  /// EzBizi team has it.
  Map<String, dynamic> _suggestionThread(Map row) {
    final s = Map<String, dynamic>.from(row['suggestion'] as Map);
    final note = '${s['decision_note'] ?? ''}'.trim();
    final words = switch (s['status']) {
      'reviewing' => 'The EzBizi team is looking at it.',
      'approved' =>
        'Approved.${s['release_version'] == null ? '' : ' It ships in ${s['release_version']}.'}',
      'denied' => 'Not planned for now.',
      _ => 'Sent to the EzBizi team. You will see its status here.',
    };
    return {
      'id': row['id'],
      'title': row['title'],
      'mode': 'suggestion',
      'status': s['status'],
      'release_version': s['release_version'],
      'suggestion': s,
      'messages': [
        {
          'id': 'su-${s['id']}',
          'role': 'user',
          'body': s['body'],
          'cites': const [],
          'files': s['files'] ?? const [],
          'created_at': s['created_at'],
        },
        {
          'id': 'st-${s['id']}',
          'role': 'team',
          'body': note.isEmpty ? words : '$words $note',
          'cites': const [],
          'files': const [],
          'created_at': s['decided_at'] ?? s['created_at'],
        },
      ],
    };
  }

  Future<void> _openThread(String id) async {
    for (final t in _threads ?? const <Map<String, dynamic>>[]) {
      if (t['id'] == id) t['unread'] = false;
    }
    if (id.startsWith('s:')) {
      final row = (_threads ?? const []).firstWhere(
        (t) => t['id'] == id,
        orElse: () => const {},
      );
      if (row['suggestion'] == null) return;
      _resetThreadState();
      setState(() {
        _selected = id;
        _open = true;
        _thread = _suggestionThread(row);
      });
      return;
    }
    _resetThreadState();
    setState(() {
      _selected = id;
      _open = true;
      _thread = null;
    });
    final r = await widget.api.get('/ask/threads/$id');
    if (!mounted || _selected != id) return;
    setState(() {
      _thread = r.ok && r.data is Map
          ? Map<String, dynamic>.from(r.data as Map)
          : null;
      _error = r.ok ? null : r.message;
    });
    _toBottom();
  }

  void _newQuestion() {
    _resetThreadState();
    setState(() {
      _selected = null;
      _thread = null;
      _open = true;
    });
  }

  void _resetThreadState() {
    _error = null;
    _confirmDelete = false;
    _viewing = null;
    _panelOnly = false;
    _files.clear();
  }

  void _toBottom() {
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (_scroll.hasClients) {
        _scroll.jumpTo(_scroll.position.maxScrollExtent);
      }
    });
  }

  Future<void> _attach() async {
    if (_files.length >= _maxFiles) return;
    final pick = widget.pickFile;
    final Future<PickedBytes?> picking = pick != null
        ? pick(accept: _accept)
        : Files.pickFrom(context, accept: _accept);
    final picked = await picking;
    if (picked == null || !mounted) return;
    setState(() => _files.add(picked));
  }

  Future<void> _pasteImage() async {
    if (_busy || _files.length >= _maxFiles) return;
    final raw = await widget.clipboardImage();
    if (raw == null || raw.isEmpty || !mounted) return;
    final bytes = isPng(raw) ? raw : await compute(pastedImageAsPng, raw);
    if (bytes == null || !mounted || _files.length >= _maxFiles) return;
    setState(
      () => _files.add(PickedBytes('pasted-${_files.length + 1}.png', bytes)),
    );
  }

  Future<void> _send() async {
    final body = _composer.text.trim();
    if (body.isEmpty || _busy) return;
    if (_selected == null && _mode == 'suggestion') return _suggest(body);
    final id = _selected;
    final files = [for (final f in _files) (name: f.name, bytes: f.bytes)];
    final turn = _uuid();
    setState(() {
      _busy = true;
      _error = null;
      _waitingOn = body;
      _liveSteps = const [];
    });
    ezAiMood.value = EzAiMood.thinking;
    _stepPoll?.cancel();
    _stepPoll = Timer.periodic(const Duration(milliseconds: 700), (_) async {
      final r = await widget.api.get('/ask/threads/turns/$turn');
      if (!mounted || _waitingOn == null || r.data is! List) return;
      setState(
        () => _liveSteps = [
          for (final x in r.data as List)
            if (x is Map) x,
        ],
      );
    });
    _toBottom();
    final path = id == null ? '/ask/threads' : '/ask/threads/$id/messages';
    final r = await widget.api.postFiles(
      path,
      'files',
      files,
      fields: {
        'body': body,
        if (id == null) 'mode': _mode,
        'view': ?_view,
        'here': ?ezAiHereField(),
        'turn': turn,
      },
    );
    if (!mounted || !r.ok || r.data is! Map) _stepPoll?.cancel();
    if (!mounted) return;
    if (!r.ok || r.data is! Map) ezAiMood.value = EzAiMood.idle;
    if (!r.ok || r.data is! Map) {
      // 503 is the AI being away: the words stay in the box to send again.
      setState(() {
        _busy = false;
        _waitingOn = null;
        _error = r.statusCode == 503
            ? 'EzBizi could not answer just now. Send it again in a minute.'
            : r.message;
      });
      return;
    }
    var thread = Map<String, dynamic>.from(r.data as Map);
    // EzAI's own worker (12-03): the answer lands on the thread a little
    // later; the live steps keep showing while it is written.
    bool unanswered() =>
        thread['mode'] != 'build' &&
        _list(thread['messages']).lastOrNull?['role'] == 'user';
    if (unanswered()) setState(() => _waitingThread = '${thread['id']}');
    // 150 s: the worker gives up at 115 and says so in the thread.
    for (var i = 0; unanswered() && i < 100; i++) {
      await Future<void>.delayed(const Duration(milliseconds: 1500));
      if (!mounted) {
        _stepPoll?.cancel();
        return;
      }
      final g = await widget.api.get('/ask/threads/${thread['id']}');
      if (g.ok && g.data is Map) {
        thread = Map<String, dynamic>.from(g.data as Map);
      }
    }
    _stepPoll?.cancel();
    _waitingThread = null;
    if (!mounted) return;
    if (unanswered()) {
      ezAiMood.value = EzAiMood.idle;
      _composer.clear();
      setState(() {
        _busy = false;
        _waitingOn = null;
        _files.clear();
        _thread = thread;
        _selected = '${thread['id']}';
        _error = 'EzAI could not finish that one. Send it again.';
      });
      await _loadList();
      return;
    }
    final newest = _list(thread['messages']).lastOrNull;
    if (newest?['open'] case final Map open) {
      await _go(open);
      if (!mounted) return;
    }
    _composer.clear();
    final answered = newest?['role'] == 'assistant';
    ezAiMood.value = answered ? EzAiMood.answering : EzAiMood.idle;
    setState(() {
      _busy = false;
      _waitingOn = null;
      _justArrived = answered ? '${newest!['id']}' : null;
      _files.clear();
      _thread = thread;
      _selected = '${thread['id']}';
    });
    _toBottom();
    await _loadList();
  }

  /// The answer's table, the records it is about (open on a tap), where it
  /// read from, and next questions (Jose 12-03, phase 3).
  List<Widget> _rich(BuildContext context, Map m) {
    final theme = Theme.of(context);
    final table = m['table'];
    final records = _list(m['records']);
    final follow = [
      for (final f in (m['follow_ups'] as List?) ?? const [])
        if (f is String) f,
    ];
    final read = [
      for (final s in _list(m['steps']))
        if ('${s['label']}'.startsWith('Reading '))
          '${s['label']}'.substring(8),
    ];
    final last = m['id'] == _list(_thread?['messages']).lastOrNull?['id'];
    return [
      if (table is Map && table['columns'] is List && table['rows'] is List)
        Container(
          key: ValueKey('ask-table-${m['id']}'),
          margin: const EdgeInsets.only(top: 10),
          decoration: BoxDecoration(
            color: theme.colorScheme.surface,
            borderRadius: BorderRadius.circular(12),
            border: Border.all(color: theme.colorScheme.outlineVariant),
          ),
          child: SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: DataTable(
              headingRowHeight: 36,
              dataRowMinHeight: 32,
              dataRowMaxHeight: 44,
              columns: [
                for (final c in table['columns'] as List)
                  DataColumn(
                    label: Text(
                      '$c',
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                  ),
              ],
              rows: [
                for (final r in table['rows'] as List)
                  if (r is List &&
                      r.length == (table['columns'] as List).length)
                    DataRow(cells: [for (final c in r) DataCell(Text('$c'))]),
              ],
            ),
          ),
        ),
      if (records.isNotEmpty)
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: Wrap(
            spacing: 6,
            runSpacing: 6,
            children: [
              for (final r in records)
                ActionChip(
                  key: ValueKey('ask-record-${r['id']}'),
                  avatar: Icon(switch (r['type']) {
                    'job' => Icons.build_outlined,
                    'lead' => Icons.person_add_alt_outlined,
                    'customer' => Icons.person_outline,
                    _ => Icons.task_alt,
                  }, size: 16),
                  label: Text('${r['label']}'),
                  onPressed: () => _go({
                    'path': '/${_recordPaths[r['type']] ?? 'tasks'}/${r['id']}',
                    'label': '${r['label']}',
                  }),
                ),
            ],
          ),
        ),
      if (read.isNotEmpty)
        Padding(
          key: ValueKey('ask-sources-${m['id']}'),
          padding: const EdgeInsets.only(top: 8),
          child: Text(
            'Read from: ${read.join(', ')}',
            style: theme.textTheme.labelSmall?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
        ),
      // Branch from any answer (Jose 12-04): this history up to here.
      if (m['role'] == 'assistant' &&
          (_thread?['mode'] ?? 'assistant') == 'assistant' &&
          m['id'] != null &&
          !_busy)
        Align(
          alignment: Alignment.centerLeft,
          child: TextButton.icon(
            key: ValueKey('ask-branch-${m['id']}'),
            style: TextButton.styleFrom(
              visualDensity: VisualDensity.compact,
              padding: const EdgeInsets.symmetric(horizontal: 6),
            ),
            onPressed: () => _branch('$_selected', '${m['id']}'),
            icon: const Icon(Icons.call_split, size: 16),
            label: const Text('Branch from here'),
          ),
        ),
      if (follow.isNotEmpty && last && !_busy)
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: Wrap(
            spacing: 6,
            runSpacing: 6,
            children: [
              for (final f in follow)
                ActionChip(
                  key: ValueKey('ask-follow-$f'),
                  avatar: const Icon(Icons.subdirectory_arrow_right, size: 16),
                  label: Text(f),
                  onPressed: () {
                    _composer.text = f;
                    _send();
                  },
                ),
            ],
          ),
        ),
    ];
  }

  static const _recordPaths = {
    'job': 'jobs',
    'lead': 'leads',
    'customer': 'customers',
    'task': 'tasks',
  };

  /// Stop (12-03): the answer being written is dropped; the thread says so,
  /// and the wait ends on its next read.
  Future<void> _stop() async {
    final id = _waitingThread;
    if (id == null) return;
    final r = await widget.api.post('/ask/threads/$id/cancel', const {});
    if (!mounted || r.ok) return;
    setState(() => _error = r.message);
  }

  /// Try again on an answer that failed or was stopped: their last message,
  /// asked once more, waited for like a new one.
  Future<void> _retry() async {
    final id = _selected;
    if (id == null || _busy) return;
    final turn = _uuid();
    final r = await widget.api.post('/ask/threads/$id/retry', {
      'turn': turn,
      'here': ?ezAiHereField(),
    });
    if (!mounted) return;
    if (!r.ok || r.data is! Map) {
      setState(() => _error = r.message);
      return;
    }
    var thread = Map<String, dynamic>.from(r.data as Map);
    final asked = _list(thread['messages']).lastOrNull;
    // Shown as the waiting bubble, not twice.
    setState(() {
      _thread = {
        ...thread,
        'messages': _list(
          thread['messages'],
        ).take(_list(thread['messages']).length - 1),
      };
      _busy = true;
      _error = null;
      _waitingOn = '${asked?['body'] ?? ''}';
      _waitingThread = id;
      _liveSteps = const [];
    });
    ezAiMood.value = EzAiMood.thinking;
    _stepPoll?.cancel();
    _stepPoll = Timer.periodic(const Duration(milliseconds: 700), (_) async {
      final s = await widget.api.get('/ask/threads/turns/$turn');
      if (!mounted || _waitingOn == null || s.data is! List) return;
      setState(
        () => _liveSteps = [
          for (final x in s.data as List)
            if (x is Map) x,
        ],
      );
    });
    bool unanswered() =>
        _list(thread['messages']).lastOrNull?['role'] == 'user';
    for (var i = 0; unanswered() && i < 100; i++) {
      await Future<void>.delayed(const Duration(milliseconds: 1500));
      if (!mounted) {
        _stepPoll?.cancel();
        return;
      }
      final g = await widget.api.get('/ask/threads/$id');
      if (g.ok && g.data is Map) {
        thread = Map<String, dynamic>.from(g.data as Map);
      }
    }
    _stepPoll?.cancel();
    if (!mounted) return;
    final newest = _list(thread['messages']).lastOrNull;
    ezAiMood.value = unanswered() ? EzAiMood.idle : EzAiMood.answering;
    setState(() {
      _busy = false;
      _waitingOn = null;
      _waitingThread = null;
      _thread = thread;
      _justArrived = unanswered() ? null : '${newest?['id']}';
      if (unanswered()) _error = 'EzAI could not finish that one. Try again.';
    });
    _toBottom();
  }

  /// Suggestions mode: the same record the Suggestions screen filed (its
  /// table, statuses and pop-ups), then shown as its conversation.
  Future<void> _suggest(String body) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    final r = await widget.api.postFiles(
      '/suggestions',
      'files',
      [for (final f in _files) (name: f.name, bytes: f.bytes)],
      fields: {'body': body},
    );
    if (!mounted) return;
    if (!r.ok || r.data is! Map) {
      setState(() {
        _busy = false;
        _error = r.message;
      });
      return;
    }
    _composer.clear();
    setState(() {
      _busy = false;
      _files.clear();
    });
    _wantSuggestion = 's:${(r.data as Map)['id']}';
    await _loadList();
  }

  /// A version-4 UUID for the turn the trace is polled by.
  static String _uuid() {
    final r = math.Random.secure();
    final b = List<int>.generate(16, (_) => r.nextInt(256));
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    final h = [for (final x in b) x.toRadixString(16).padLeft(2, '0')].join();
    return '${h.substring(0, 8)}-${h.substring(8, 12)}-${h.substring(12, 16)}'
        '-${h.substring(16, 20)}-${h.substring(20)}';
  }

  Future<void> _listen() async {
    if (_busy || _transcribing || _listeningSince != null) return;
    if (!await _mic.start()) {
      if (mounted) {
        setState(() => _error = 'EzBizi needs the microphone for dictation.');
      }
      return;
    }
    if (!mounted) return unawaited(_mic.cancel());
    ezAiMood.value = EzAiMood.listening;
    _levels = _mic.levels().asBroadcastStream();
    setState(() {
      _error = null;
      _listeningSince = DateTime.now();
    });
    _listenTicker = Timer.periodic(const Duration(seconds: 1), (_) {
      if (mounted) setState(() {});
    });
  }

  /// Stop listening; [keep] sends the clip for its words, else it is dropped.
  Future<void> _stopListening({required bool keep}) async {
    _listenTicker?.cancel();
    ezAiMood.value = EzAiMood.idle;
    setState(() {
      _listeningSince = null;
      _transcribing = keep;
    });
    if (!keep) return _mic.cancel();
    final clip = await _mic.stop();
    if (clip == null || clip.$2.isEmpty) {
      if (mounted) setState(() => _transcribing = false);
      return;
    }
    final r = await widget.api.postFile(
      '/ask/threads/dictate',
      'audio',
      clip.$1,
      clip.$2,
    );
    if (!mounted) return;
    final text = r.ok && r.data is Map
        ? '${(r.data as Map)['text'] ?? ''}'
        : '';
    setState(() {
      _transcribing = false;
      if (!r.ok) {
        _error = r.message;
      } else if (text.isNotEmpty) {
        // Into the box to read and edit; never sent by itself.
        final before = _composer.text.trimRight();
        _composer.text = before.isEmpty ? text : '$before $text';
        _composer.selection = TextSelection.collapsed(
          offset: _composer.text.length,
        );
      }
    });
  }

  /// To a screen it opened, switching Company · Branch first when it named one.
  Future<void> _go(Map open) async {
    final scope = open['scope'];
    if (scope is String && scope.isNotEmpty && scope != _view) {
      await widget.session?.setScope(scope);
    }
    DeepLinks.openPath('${open['path']}');
  }

  /// "Send to Build": the request and its attachments go to the EzBizi team.
  /// A change to EzBizi, for someone without Build (Shneor 12-04): their
  /// words become their suggestion with one tap.
  Future<void> _toSuggestion(Map m) async {
    final id = _selected;
    if (id == null || _busy) return;
    setState(() => _busy = true);
    final r = await widget.api.post(
      '/ask/threads/$id/to-suggestion/${m['id']}',
      const {},
    );
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (r.ok && r.data is Map) {
        _thread = Map<String, dynamic>.from(r.data as Map);
      } else {
        _error = r.message;
      }
    });
    if (r.ok) await _loadList();
  }

  Future<void> _toBuild(Map m) async {
    final id = _selected;
    if (id == null || _busy) return;
    setState(() => _busy = true);
    final r = await widget.api.post(
      '/ask/threads/$id/to-build/${m['id']}',
      const {},
    );
    if (!mounted) return;
    if (!r.ok || r.data is! Map) {
      setState(() {
        _busy = false;
        _error = r.message;
      });
      return;
    }
    final build = Map<String, dynamic>.from(r.data as Map);
    setState(() {
      _busy = false;
      _thread = build;
      _selected = '${build['id']}';
    });
    await _loadList();
  }

  void _startRename(Map t) => setState(() {
    _renaming = '${t['id']}';
    _rename.text = '${t['title'] ?? ''}';
    _rename.selection = TextSelection(
      baseOffset: 0,
      extentOffset: _rename.text.length,
    );
  });

  /// Enter saves; empty gives back the automatic title; Esc cancels.
  Future<void> _saveRename() async {
    final id = _renaming;
    if (id == null) return;
    setState(() => _renaming = null);
    final r = await widget.api.patch('/ask/threads/$id', {
      'title': _rename.text.trim(),
    });
    if (!mounted) return;
    if (!r.ok || r.data is! Map) {
      setState(() => _error = r.message);
      return;
    }
    if (_selected == id) {
      setState(() => _thread = Map<String, dynamic>.from(r.data as Map));
    }
    await _loadList();
  }

  Widget _renameBox() => Focus(
    onKeyEvent: (_, e) {
      if (e is KeyDownEvent && e.logicalKey == LogicalKeyboardKey.escape) {
        setState(() => _renaming = null);
        return KeyEventResult.handled;
      }
      return KeyEventResult.ignored;
    },
    child: TextField(
      key: const ValueKey('ask-rename'),
      controller: _rename,
      autofocus: true,
      maxLength: 80,
      decoration: const InputDecoration(
        isDense: true,
        counterText: '',
        hintText: 'Name this conversation',
      ),
      onSubmitted: (_) => _saveRename(),
    ),
  );

  /// The conversation menu (Jose 12-03, like Claude's sidebar): right-click on
  /// a computer, long-press on a phone. Shortcut letters on a computer.
  Future<void> _rowMenu(Map t, Offset at) async {
    final pinned = t['pinned'] == true;
    final archived = t['archived'] == true;
    final unread = t['unread'] == true;
    final keys = MediaQuery.sizeOf(context).width >= 760;
    final box = Overlay.of(context).context.findRenderObject() as RenderBox;
    final scheme = Theme.of(context).colorScheme;
    PopupMenuItem<String> item(
      String value,
      IconData icon,
      String label, {
      String? key,
      Color? color,
    }) => PopupMenuItem(
      key: ValueKey('ask-menu-$value'),
      value: value,
      child: ListTile(
        leading: Icon(icon, color: color),
        title: Text(label, style: TextStyle(color: color)),
        trailing: keys && key != null
            ? Text(
                'Alt+$key',
                style: TextStyle(
                  color: scheme.onSurfaceVariant,
                  fontWeight: FontWeight.w700,
                ),
              )
            : null,
      ),
    );
    final v = await showMenu<String>(
      context: context,
      position: RelativeRect.fromRect(
        at & const Size(1, 1),
        Offset.zero & box.size,
      ),
      items: [
        item(
          'pin',
          pinned ? Icons.push_pin : Icons.push_pin_outlined,
          pinned ? 'Unpin' : 'Pin',
          key: 'P',
        ),
        item(
          'unread',
          unread
              ? Icons.mark_email_read_outlined
              : Icons.mark_email_unread_outlined,
          unread ? 'Mark as read' : 'Mark as unread',
          key: 'U',
        ),
        item('rename', Icons.edit_outlined, 'Rename', key: 'R'),
        if ((t['mode'] ?? 'assistant') == 'assistant')
          item('branch', Icons.call_split, 'Branch', key: 'F'),
        const PopupMenuDivider(),
        item('up', Icons.arrow_upward, 'Move up'),
        item('down', Icons.arrow_downward, 'Move down'),
        item('section', Icons.drive_file_move_outline, 'Move to section…'),
        item('nest', Icons.subdirectory_arrow_right, 'Nest under…'),
        item(
          'archive',
          archived ? Icons.unarchive_outlined : Icons.archive_outlined,
          archived ? 'Unarchive' : 'Archive',
          key: 'A',
        ),
        const PopupMenuDivider(),
        item(
          'delete',
          Icons.delete_outline,
          'Delete',
          key: 'D',
          color: scheme.error,
        ),
      ],
    );
    if (!mounted || v == null) return;
    await _act(v, t, at);
  }

  /// One action on a conversation: from its menu or its letter.
  Future<void> _act(String v, Map t, [Offset? at]) async {
    final id = '${t['id']}';
    switch (v) {
      case 'rename':
        _startRename(t);
      case 'pin':
        await _flag(id, {'pinned': t['pinned'] != true});
      case 'unread':
        await _flag(id, {'unread': t['unread'] != true});
      case 'archive':
        await _flag(id, {'archived': t['archived'] != true});
      case 'section':
        await _moveMenu(t, at ?? Offset.zero);
      case 'branch':
        await _branch(id);
      case 'up' || 'down':
        await _move(t, v == 'up' ? -1 : 1);
      case 'nest':
        await _nestMenu(t, at ?? Offset.zero);
      case 'delete':
        // Asks in the row itself, not a dialog (house rule: no modals).
        setState(() => _rowDelete = id);
    }
  }

  /// Branch (Jose 12-04, like Claude's fork): a new conversation with this
  /// one's history up to [message] (all of it when null), opened at once.
  Future<void> _branch(String id, [String? message]) async {
    final r = await widget.api.post('/ask/threads/$id/branch', {
      'message': ?message,
    });
    if (!mounted) return;
    if (!r.ok || r.data is! Map) {
      setState(() => _error = r.message);
      return;
    }
    await _loadList();
    await _openThread('${(r.data as Map)['id']}');
  }

  /// The conversations [t] sits among, in the order they are drawn: same
  /// pinned, same section, same parent.
  List<Map<String, dynamic>> _siblings(Map t) {
    final known = {for (final x in _sections) '${x['id']}'};
    String group(Map x) => x['pinned'] == true
        ? 'pinned'
        : known.contains('${x['section']}')
        ? '${x['section']}'
        : 'recent';
    return [
      for (final x in _threads ?? const <Map<String, dynamic>>[])
        if (x['archived'] != true &&
            x['mode'] != 'suggestion' &&
            group(x) == group(t) &&
            x['parent_id'] == t['parent_id'])
          x,
    ];
  }

  /// Move up / Move down: one place within its group, kept by the server.
  Future<void> _move(Map t, int by) async {
    final group = _siblings(t);
    final i = group.indexWhere((x) => x['id'] == t['id']);
    final j = i + by;
    if (i < 0 || j < 0 || j >= group.length) return;
    final moved = group.removeAt(i);
    group.insert(j, moved);
    final r = await widget.api.post('/ask/threads/order', {
      'ids': [for (final x in group) x['id']],
    });
    if (!mounted) return;
    if (!r.ok) {
      setState(() => _error = r.message);
      return;
    }
    await _loadList();
  }

  /// "Nest under": another conversation of the same group; it then sits
  /// indented beneath it.
  Future<void> _nestMenu(Map t, Offset at) async {
    final box = Overlay.of(context).context.findRenderObject() as RenderBox;
    final hosts = [
      for (final x in _threads ?? const <Map<String, dynamic>>[])
        if (x['id'] != t['id'] &&
            x['parent_id'] == null &&
            x['archived'] != true &&
            x['mode'] != 'suggestion')
          x,
    ].take(15);
    final v = await showMenu<String>(
      context: context,
      position: RelativeRect.fromRect(
        at & const Size(1, 1),
        Offset.zero & box.size,
      ),
      items: [
        for (final x in hosts)
          PopupMenuItem(
            key: ValueKey('ask-nest-${x['id']}'),
            value: '${x['id']}',
            child: ListTile(
              leading: Icon(_modeIcon(x['mode'])),
              title: Text(
                '${x['title'] ?? ''}',
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
              ),
            ),
          ),
        if (t['parent_id'] != null)
          const PopupMenuItem(
            value: '',
            child: ListTile(
              leading: Icon(Icons.vertical_align_top),
              title: Text('Not nested'),
            ),
          ),
      ],
    );
    if (!mounted || v == null) return;
    await _flag('${t['id']}', {'parent': v.isEmpty ? null : v});
  }

  /// Alt+letter on the conversation that is open (the menu shows them).
  KeyEventResult _shortcut(FocusNode _, KeyEvent e) {
    if (e is! KeyDownEvent || !HardwareKeyboard.instance.isAltPressed) {
      return KeyEventResult.ignored;
    }
    final v = switch (e.logicalKey) {
      LogicalKeyboardKey.keyP => 'pin',
      LogicalKeyboardKey.keyU => 'unread',
      LogicalKeyboardKey.keyR => 'rename',
      LogicalKeyboardKey.keyF => 'branch',
      LogicalKeyboardKey.keyA => 'archive',
      LogicalKeyboardKey.keyD => 'delete',
      _ => null,
    };
    final t = (_threads ?? const <Map<String, dynamic>>[]).firstWhere(
      (x) => x['id'] == _selected,
      orElse: () => const {},
    );
    if (v == null || t.isEmpty || t['mode'] == 'suggestion') {
      return KeyEventResult.ignored;
    }
    _act(v, t);
    return KeyEventResult.handled;
  }

  /// "Move to section": theirs, none, or a new one named in the list.
  Future<void> _moveMenu(Map t, Offset at) async {
    final box = Overlay.of(context).context.findRenderObject() as RenderBox;
    final v = await showMenu<String>(
      context: context,
      position: RelativeRect.fromRect(
        at & const Size(1, 1),
        Offset.zero & box.size,
      ),
      items: [
        for (final sec in _sections)
          PopupMenuItem(
            key: ValueKey('ask-move-${sec['id']}'),
            value: '${sec['id']}',
            child: ListTile(
              leading: const Icon(Icons.folder_outlined),
              title: Text('${sec['name']}'),
              trailing: t['section'] == sec['id']
                  ? const Icon(Icons.check, size: 18)
                  : null,
            ),
          ),
        if (t['section'] != null)
          const PopupMenuItem(
            value: '',
            child: ListTile(
              leading: Icon(Icons.folder_off_outlined),
              title: Text('No section'),
            ),
          ),
        const PopupMenuItem(
          key: ValueKey('ask-move-new'),
          value: '+',
          child: ListTile(
            leading: Icon(Icons.create_new_folder_outlined),
            title: Text('New section…'),
          ),
        ),
      ],
    );
    if (!mounted || v == null) return;
    if (v == '+') {
      setState(() {
        _newSection = TextEditingController();
        _newSectionFor = '${t['id']}';
      });
      return;
    }
    await _flag('${t['id']}', {'section': v.isEmpty ? null : v});
  }

  /// Their sections (preference `ezai.sections`): order, name, folded.
  List<Map<String, dynamic>> get _sections => [
    for (final x
        in (_ownSections ??
            (widget.session?.me?.preferences['ezai.sections'] as List?) ??
            const []))
      if (x is Map) Map<String, dynamic>.from(x),
  ];

  List? _ownSections;

  Future<void> _saveSections(List<Map<String, dynamic>> next) async {
    setState(() => _ownSections = next);
    final r = await widget.api.patch('/me/preferences', {
      'preferences': {'ezai.sections': next},
    });
    if (!mounted || r.ok) return;
    setState(() => _error = r.message);
  }

  /// A new section from its name; the conversation that asked for it moves in.
  Future<void> _createSection(String name) async {
    final n = name.trim();
    final forThread = _newSectionFor;
    setState(() {
      _newSection = null;
      _newSectionFor = null;
    });
    if (n.isEmpty) return;
    final slug = n
        .toLowerCase()
        .replaceAll(RegExp(r'[^a-z0-9]+'), '-')
        .replaceAll(RegExp(r'^-+|-+$'), '');
    final id =
        '${slug.isEmpty ? 'section' : slug.substring(0, math.min(28, slug.length))}'
        '-${DateTime.now().millisecondsSinceEpoch.toRadixString(36)}';
    await _saveSections([
      ..._sections,
      {'id': id, 'name': n, 'collapsed': false},
    ]);
    if (forThread != null) await _flag(forThread, {'section': id});
  }

  TextEditingController? _newSection;
  String? _newSectionFor;
  String? _renamingSection;
  final _sectionName = TextEditingController();
  bool _recentAll = false;

  /// The filter behind the search box's icon (Jose 12-04: the chips were
  /// "too bulky"): all, or one mode.
  String _filter = 'all';

  /// Conversations whose words match the search, from the server.
  Set<String>? _hits;
  Timer? _searchDebounce;

  void _search(String v) {
    setState(() => _query = v.trim());
    _searchDebounce?.cancel();
    if (_query.isEmpty || !_canAsk) {
      setState(() => _hits = null);
      return;
    }
    _searchDebounce = Timer(const Duration(milliseconds: 300), () async {
      final r = await widget.api.get(
        '/ask/threads?q=${Uri.encodeQueryComponent(_query)}',
      );
      if (!mounted || !r.ok) return;
      setState(() => _hits = {for (final t in _list(r.data)) '${t['id']}'});
    });
  }

  Future<void> _flag(String id, Map<String, dynamic> body) async {
    final r = await widget.api.patch('/ask/threads/$id', body);
    if (!mounted) return;
    if (!r.ok) {
      setState(() => _error = r.message);
      return;
    }
    await _loadList();
  }

  Future<void> _delete([String? which]) async {
    final id = which ?? _selected;
    if (id == null || _busy) return;
    setState(() => _busy = true);
    final r = await widget.api.delete('/ask/threads/$id');
    if (!mounted) return;
    setState(() {
      _busy = false;
      _confirmDelete = false;
      if (!r.ok) {
        _error = r.message;
        return;
      }
      if (id == _selected) {
        _selected = null;
        _thread = null;
        _open = false;
      }
    });
    await _loadList();
  }

  // ── What the server says, in words ────────────────────────────────────

  /// The EzBizi team's status on a thread, in words (AskThread::STATUSES).
  static String _statusLabel(Map? t) => t?['mode'] == 'suggestion'
      ? switch (t?['status']) {
          'reviewing' => 'Reviewing',
          'approved' => 'Approved',
          'denied' => 'Not planned',
          _ => 'Sent',
        }
      : switch (t?['status']) {
          'received' => 'Received',
          'building' => 'Building',
          'merged' =>
            t?['release_version'] == null
                ? 'Merged'
                : 'Merged in ${t?['release_version']}',
          'live' => 'Live',
          'needs_jose' => 'Needs Jose',
          _ => 'Answered',
        };

  static String _clock(Duration d) =>
      '${d.inMinutes}:${(d.inSeconds % 60).toString().padLeft(2, '0')}';

  String _when(Object? iso) {
    final at = iso is String ? DateTime.tryParse(iso) : null;
    return at == null ? '' : widget.formats.formatDate(at.toLocal());
  }

  // ── Layout ────────────────────────────────────────────────────────────

  @override
  Widget build(BuildContext context) {
    // Alt+P/U/R/F/A/D on the open conversation, wherever focus is inside.
    return Focus(onKeyEvent: _shortcut, child: _layout(context));
  }

  Widget _layout(BuildContext context) {
    return LayoutBuilder(
      builder: (context, box) {
        final width = box.maxWidth;
        // Details for every conversation (Jose 12-04, sidebar A), Build's progress inside.
        final build = _thread != null && _selected != null && _open;
        if (width < 760) {
          if (!_open) return _threadList(context);
          return build && _panelOnly
              ? _sidePanel(context, narrow: true)
              : _chat(context, phone: true);
        }
        final roomy = width >= 1100;
        if (build && !roomy && _panelOnly) {
          return _sidePanel(context, narrow: true);
        }
        final panel = build && roomy && _panelOpen;
        return Row(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (!_listHidden) ...[
              SizedBox(width: 260, child: _threadList(context)),
              const VerticalDivider(width: 1),
            ],
            Expanded(child: _chat(context)),
            if (panel) ...[
              const VerticalDivider(width: 1),
              SizedBox(
                // An open output gets the room to be read (Jose 12-03, A).
                width: _viewing == null ? 300 : 440,
                child: _sidePanel(context),
              ),
            ],
          ],
        );
      },
    );
  }

  Widget _threadList(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final threads = _threads;
    final q = _query.toLowerCase();
    final shown = [
      for (final t in threads ?? const <Map<String, dynamic>>[])
        if ((_filter == 'all' || (t['mode'] ?? 'assistant') == _filter) &&
            (q.isEmpty ||
                '${t['title']}'.toLowerCase().contains(q) ||
                (_hits?.contains('${t['id']}') ?? false)))
          t,
    ];
    final active = [
      for (final t in shown)
        if (t['archived'] != true) t,
    ];
    final archived = [
      for (final t in shown)
        if (t['archived'] == true) t,
    ];
    final sections = _sections;
    final known = {for (final x in sections) '${x['id']}'};
    final pinned = [
      for (final t in active)
        if (t['pinned'] == true) t,
    ];
    final recent = [
      for (final t in active)
        if (t['pinned'] != true && !known.contains('${t['section']}')) t,
    ];
    final wide = MediaQuery.sizeOf(context).width >= 760;

    Widget header(
      String key,
      String name,
      int n, {
      IconData icon = Icons.folder_outlined,
      Map? section,
    }) {
      final collapsed = section?['collapsed'] == true;
      final head = Padding(
        key: ValueKey('ask-section-$key'),
        padding: const EdgeInsets.fromLTRB(2, 12, 0, 2),
        child: Row(
          children: [
            if (section != null)
              InkWell(
                key: ValueKey('ask-section-fold-$key'),
                borderRadius: BorderRadius.circular(6),
                onTap: () => _saveSections([
                  for (final x in sections)
                    x['id'] == section['id']
                        ? {...x, 'collapsed': !collapsed}
                        : x,
                ]),
                child: Icon(
                  collapsed ? Icons.chevron_right : Icons.expand_more,
                  size: 18,
                  color: scheme.onSurfaceVariant,
                ),
              )
            else
              const SizedBox(width: 18),
            const SizedBox(width: 4),
            Icon(icon, size: 15, color: scheme.onSurfaceVariant),
            const SizedBox(width: 6),
            Expanded(
              child: _renamingSection == key
                  ? TextField(
                      key: const ValueKey('ask-section-rename'),
                      controller: _sectionName,
                      autofocus: true,
                      maxLength: 40,
                      decoration: const InputDecoration(
                        isDense: true,
                        counterText: '',
                      ),
                      onSubmitted: (v) {
                        setState(() => _renamingSection = null);
                        if (v.trim().isEmpty) return;
                        _saveSections([
                          for (final x in sections)
                            x['id'] == key ? {...x, 'name': v.trim()} : x,
                        ]);
                      },
                    )
                  : Text(
                      '$name  $n',
                      overflow: TextOverflow.ellipsis,
                      style: theme.textTheme.labelMedium?.copyWith(
                        fontWeight: FontWeight.w800,
                        color: scheme.onSurfaceVariant,
                      ),
                    ),
            ),
            if (section != null)
              PopupMenuButton<String>(
                key: ValueKey('ask-section-menu-$key'),
                tooltip: 'Section',
                iconSize: 18,
                icon: Icon(Icons.more_horiz, color: scheme.onSurfaceVariant),
                onSelected: (v) {
                  if (v == 'rename') {
                    _sectionName.text = name;
                    setState(() => _renamingSection = key);
                  } else if (v == 'delete') {
                    // Its conversations go back to Recent; nothing is deleted.
                    _saveSections([
                      for (final x in sections)
                        if (x['id'] != key) x,
                    ]);
                  }
                },
                itemBuilder: (_) => const [
                  PopupMenuItem(value: 'rename', child: Text('Rename')),
                  PopupMenuItem(
                    value: 'delete',
                    child: Text('Remove the section'),
                  ),
                ],
              ),
          ],
        ),
      );
      if (section == null || !wide) return head;
      // Drop a conversation on a section to move it there.
      return DragTarget<String>(
        onAcceptWithDetails: (d) => _flag(d.data, {'section': key}),
        builder: (context, over, _) => Container(
          decoration: BoxDecoration(
            color: over.isNotEmpty ? scheme.primaryContainer : null,
            borderRadius: BorderRadius.circular(8),
          ),
          child: head,
        ),
      );
    }

    final visible = {for (final t in active) '${t['id']}'};
    List<Map> kids(Map t) => [
      for (final x in active)
        if (x['parent_id'] == t['id']) x,
    ];
    bool nested(Map t) =>
        t['parent_id'] != null && visible.contains('${t['parent_id']}');

    Widget leaf(Map t) {
      final r = _row(context, t);
      if (!wide || t['mode'] == 'suggestion') return r;
      return Draggable<String>(
        data: '${t['id']}',
        feedback: Material(
          elevation: 6,
          borderRadius: BorderRadius.circular(10),
          child: Padding(
            padding: const EdgeInsets.all(10),
            child: Text('${t['title'] ?? ''}'),
          ),
        ),
        child: r,
      );
    }

    Widget row(Map t) {
      if (nested(t)) return const SizedBox.shrink();
      final children = kids(t);
      if (children.isEmpty) return leaf(t);
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          leaf(t),
          for (final c in children)
            Padding(
              key: ValueKey('ask-nested-${c['id']}'),
              padding: const EdgeInsets.only(left: 18),
              child: Row(
                children: [
                  Icon(
                    Icons.subdirectory_arrow_right,
                    size: 16,
                    color: scheme.onSurfaceVariant,
                  ),
                  Expanded(child: leaf(c)),
                ],
              ),
            ),
        ],
      );
    }

    return ListView(
      key: const ValueKey('ask-threads'),
      padding: const EdgeInsets.all(14),
      children: [
        FilledButton.icon(
          key: const ValueKey('ask-new'),
          style: FilledButton.styleFrom(minimumSize: const Size(0, 48)),
          onPressed: _busy ? null : _newQuestion,
          icon: const Icon(Icons.add_comment_outlined),
          label: Text(_canAsk ? 'New conversation' : 'Suggest a change'),
        ),
        const SizedBox(height: 12),
        if ((threads?.length ?? 0) > 3) ...[
          Row(
            children: [
              Expanded(
                child: ListSearch(
                  hint: 'Search titles and messages',
                  onChanged: _search,
                ),
              ),
              // One icon, a small menu (Jose 12-04: no bulky chips).
              PopupMenuButton<String>(
                key: const ValueKey('ask-filter'),
                tooltip: 'Show only',
                icon: Icon(
                  Icons.filter_list,
                  color: _filter == 'all' ? null : scheme.primary,
                ),
                onSelected: (v) => setState(() => _filter = v),
                itemBuilder: (_) => [
                  for (final (v, l) in [
                    ('all', 'All'),
                    if (_canAsk) ('assistant', 'Assistant'),
                    if (_canBuild) ('build', 'Build'),
                    ('suggestion', 'Suggestions'),
                  ])
                    CheckedPopupMenuItem(
                      key: ValueKey('ask-filter-$v'),
                      value: v,
                      checked: _filter == v,
                      child: Text(l),
                    ),
                ],
              ),
            ],
          ),
          if (_filter != 'all')
            Align(
              alignment: Alignment.centerLeft,
              child: Padding(
                padding: const EdgeInsets.only(top: 6),
                child: InputChip(
                  key: const ValueKey('ask-filter-chip'),
                  visualDensity: VisualDensity.compact,
                  label: Text(switch (_filter) {
                    'assistant' => 'Assistant',
                    'build' => 'Build',
                    _ => 'Suggestions',
                  }),
                  onDeleted: () => setState(() => _filter = 'all'),
                ),
              ),
            ),
          const SizedBox(height: 8),
        ],
        if (_listError != null) ErrorNote(_listError!),
        if (threads == null)
          const Padding(
            padding: EdgeInsets.all(24),
            child: Center(child: CircularProgressIndicator()),
          )
        else if (threads.isEmpty)
          Padding(
            padding: const EdgeInsets.all(8),
            child: Text(
              'Ask how something works or why a number looks wrong, or ask '
              'for a change. Changes go straight to the EzBizi team, who '
              'reply right here.',
              style: theme.textTheme.bodyMedium,
            ),
          ),
        if (pinned.isNotEmpty) ...[
          header(
            'pinned',
            'Pinned',
            pinned.length,
            icon: Icons.push_pin_outlined,
          ),
          for (final t in pinned) row(t),
        ],
        for (final sec in sections) ...[
          header(
            '${sec['id']}',
            '${sec['name']}',
            active
                .where((t) => t['pinned'] != true && t['section'] == sec['id'])
                .length,
            section: sec,
          ),
          if (sec['collapsed'] != true)
            for (final t in active)
              if (t['pinned'] != true && t['section'] == sec['id']) row(t),
        ],
        if (recent.isNotEmpty && (pinned.isNotEmpty || sections.isNotEmpty))
          header('recent', 'Recent', recent.length, icon: Icons.history),
        for (final t in _recentAll ? recent : recent.take(10)) row(t),
        if (!_recentAll && recent.length > 10)
          TextButton(
            key: const ValueKey('ask-show-more'),
            onPressed: () => setState(() => _recentAll = true),
            child: Text('Show ${recent.length - 10} more'),
          ),
        if (_newSection case final c?)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: TextField(
              key: const ValueKey('ask-new-section'),
              controller: c,
              autofocus: true,
              maxLength: 40,
              decoration: const InputDecoration(
                isDense: true,
                counterText: '',
                prefixIcon: Icon(Icons.create_new_folder_outlined),
                hintText: 'Name the section',
              ),
              onSubmitted: _createSection,
            ),
          )
        else if (_canAsk && threads != null && threads.isNotEmpty)
          Align(
            alignment: Alignment.centerLeft,
            child: TextButton.icon(
              key: const ValueKey('ask-add-section'),
              onPressed: () =>
                  setState(() => _newSection = TextEditingController()),
              icon: const Icon(Icons.create_new_folder_outlined),
              label: const Text('New section'),
            ),
          ),
        if (archived.isNotEmpty)
          ExpansionTile(
            key: const ValueKey('ask-archived'),
            tilePadding: const EdgeInsets.symmetric(horizontal: 4),
            leading: const Icon(Icons.archive_outlined),
            title: Text('Show archived (${archived.length})'),
            children: [for (final t in archived) _row(context, t)],
          ),
      ],
    );
  }

  /// One conversation: its mode's icon, Build with an accent stripe (Jose
  /// 12-03: tell them apart at a glance), a pin when pinned.
  Widget _row(BuildContext context, Map t) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return GestureDetector(
      // A suggestion's row has no menu: it is the EzBizi team's record.
      onSecondaryTapDown: t['mode'] == 'suggestion'
          ? null
          : (d) => _rowMenu(t, d.globalPosition),
      onLongPressStart: t['mode'] == 'suggestion'
          ? null
          : (d) => _rowMenu(t, d.globalPosition),
      child: Material(
        key: ValueKey('ask-thread-${t['id']}'),
        color: '${t['id']}' == _selected
            ? scheme.secondaryContainer
            : Colors.transparent,
        borderRadius: BorderRadius.circular(10),
        clipBehavior: Clip.antiAlias,
        child: Padding(
          padding: const EdgeInsets.only(bottom: 2),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              ListTile(
                dense: true,
                visualDensity: VisualDensity.compact,
                contentPadding: const EdgeInsets.symmetric(horizontal: 10),
                minLeadingWidth: 20,
                horizontalTitleGap: 10,
                onTap: () => _openThread('${t['id']}'),
                leading: Icon(
                  _modeIcon(t['mode']),
                  key: ValueKey('ask-row-mode-${t['mode'] ?? 'assistant'}'),
                  size: 20,
                  color: _modeColor(scheme, t['mode']),
                ),
                title: _renaming == '${t['id']}' && _selected != '${t['id']}'
                    ? _renameBox()
                    : Text(
                        '${t['title'] ?? 'Question'}',
                        style: theme.textTheme.bodyMedium?.copyWith(
                          fontWeight: FontWeight.w600,
                        ),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                subtitle: t['suggestion'] is Map
                    ? _stepBar(context, t['suggestion'] as Map)
                    : Row(
                        children: [
                          if (t['status'] != null) ...[
                            _dot(context, t),
                            const SizedBox(width: 6),
                          ],
                          Flexible(
                            child: Text(
                              [
                                if (t['status'] != null) _statusLabel(t),
                                _when(t['updated_at']),
                              ].where((s) => s.isNotEmpty).join(' · '),
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: theme.textTheme.bodySmall?.copyWith(
                                color: scheme.onSurfaceVariant,
                              ),
                            ),
                          ),
                        ],
                      ),
                trailing: t['pinned'] == true || t['unread'] == true
                    ? Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          if (t['unread'] == true)
                            Container(
                              key: const ValueKey('ask-row-unread'),
                              width: 9,
                              height: 9,
                              margin: const EdgeInsets.only(right: 6),
                              decoration: BoxDecoration(
                                color: scheme.primary,
                                shape: BoxShape.circle,
                              ),
                            ),
                          if (t['pinned'] == true)
                            Icon(
                              Icons.push_pin,
                              size: 16,
                              key: const ValueKey('ask-row-pinned'),
                              color: scheme.primary,
                            ),
                        ],
                      )
                    : null,
              ),
              if (_rowDelete == '${t['id']}')
                Padding(
                  padding: const EdgeInsets.fromLTRB(16, 0, 8, 8),
                  child: Wrap(
                    alignment: WrapAlignment.end,
                    crossAxisAlignment: WrapCrossAlignment.center,
                    spacing: 4,
                    children: [
                      const Text('Delete it and its files?'),
                      TextButton(
                        onPressed: () => setState(() => _rowDelete = null),
                        child: const Text('Keep it'),
                      ),
                      FilledButton(
                        key: const ValueKey('ask-menu-delete-confirm'),
                        style: FilledButton.styleFrom(
                          backgroundColor: scheme.error,
                          foregroundColor: scheme.onError,
                        ),
                        onPressed: () {
                          setState(() => _rowDelete = null);
                          _delete('${t['id']}');
                        },
                        child: const Text('Delete'),
                      ),
                    ],
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }

  // ── A suggestion's way to the app (Jose 12-04, B: the thread is the timeline) ──

  static const _stepNames = {
    'sent': 'Sent',
    'reviewing': 'Reviewing',
    'approved': 'Approved',
    'denied': 'Not planned',
    'building': 'Building',
    'testing': 'Testing',
    'releasing': 'Releasing',
    'live': 'Live',
  };

  static const _stepIcons = {
    'sent': Icons.send_outlined,
    'reviewing': Icons.visibility_outlined,
    'approved': Icons.thumb_up_outlined,
    'denied': Icons.close,
    'building': Icons.construction,
    'testing': Icons.fact_check_outlined,
    'releasing': Icons.rocket_launch_outlined,
    'live': Icons.celebration_outlined,
  };

  /// Its steps in order, and how far along it is (an index into them).
  static (List<String>, int) _steps(Map s) {
    if (s['status'] == 'denied') {
      return (const ['sent', 'reviewing', 'denied'], 2);
    }
    const all = [
      'sent',
      'reviewing',
      'approved',
      'building',
      'testing',
      'releasing',
      'live',
    ];
    final at = switch (s['status']) {
      'reviewing' => 1,
      'approved' => math.max(2, all.indexOf('${s['progress'] ?? 'approved'}')),
      _ => 0,
    };
    return (all, at);
  }

  /// The list row's seven-part bar and the step it is on.
  Widget _stepBar(BuildContext context, Map s) {
    final scheme = Theme.of(context).colorScheme;
    final (steps, at) = _steps(s);
    final denied = s['status'] == 'denied';
    final done = steps[at] == 'live';
    return Row(
      key: ValueKey('ask-stepbar-${s['id']}'),
      children: [
        for (var i = 0; i < 7; i++) ...[
          Expanded(
            child: Container(
              height: 4,
              decoration: BoxDecoration(
                borderRadius: BorderRadius.circular(2),
                color: denied
                    ? (i <= at
                          ? _statusColor(context, const {'status': 'denied'})
                          : scheme.outlineVariant)
                    : i <= at
                    ? (done ? EzBiziTheme.clockIn(context) : scheme.primary)
                    : scheme.outlineVariant,
              ),
            ),
          ),
          if (i < 6) const SizedBox(width: 2),
        ],
        const SizedBox(width: 8),
        Text(
          _stepNames[steps[at]]!,
          style: Theme.of(context).textTheme.labelSmall,
        ),
      ],
    );
  }

  /// The thread drawn as the timeline: each step dated down the side, what
  /// they wrote under Sent, the team's note under its decision, and Live
  /// with its release and what changed. No empty screen.
  List<Widget> _timeline(BuildContext context, Map thread) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final s = thread['suggestion'] as Map;
    final (steps, at) = _steps(s);
    final dates = s['steps'] is Map ? s['steps'] as Map : const {};
    final messages = _list(thread['messages']);
    final note = '${s['decision_note'] ?? ''}'.trim();
    return [
      for (var i = 0; i < steps.length; i++)
        IntrinsicHeight(
          key: ValueKey('ask-step-${steps[i]}'),
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              SizedBox(
                width: 36,
                child: Column(
                  children: [
                    Container(
                      width: i == at ? 30 : 24,
                      height: i == at ? 30 : 24,
                      decoration: BoxDecoration(
                        shape: BoxShape.circle,
                        color: steps[i] == 'denied'
                            ? scheme.error
                            : i < at || (i == at && steps[i] == 'live')
                            ? scheme.primary
                            : i == at
                            ? scheme.primaryContainer
                            : scheme.surface,
                        border: Border.all(
                          width: 2,
                          color: steps[i] == 'denied'
                              ? scheme.error
                              : i <= at
                              ? scheme.primary
                              : scheme.outlineVariant,
                        ),
                      ),
                      child: Icon(
                        steps[i] == 'denied'
                            ? Icons.close
                            : i < at || (i == at && steps[i] == 'live')
                            ? Icons.check
                            : _stepIcons[steps[i]],
                        size: 14,
                        color: steps[i] == 'denied'
                            ? scheme.onError
                            : i < at || (i == at && steps[i] == 'live')
                            ? scheme.onPrimary
                            : i == at
                            ? scheme.primary
                            : scheme.outline,
                      ),
                    ),
                    if (i < steps.length - 1)
                      Expanded(
                        child: Container(
                          width: 3,
                          color: i < at
                              ? scheme.primary
                              : scheme.outlineVariant,
                        ),
                      ),
                  ],
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Padding(
                  padding: const EdgeInsets.only(bottom: 14),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Wrap(
                        spacing: 10,
                        crossAxisAlignment: WrapCrossAlignment.center,
                        children: [
                          Text(
                            _stepNames[steps[i]]!,
                            style: theme.textTheme.titleSmall?.copyWith(
                              fontWeight: FontWeight.w800,
                              color: i <= at
                                  ? scheme.onSurface
                                  : scheme.outline,
                            ),
                          ),
                          if (i <= at && dates[steps[i]] != null)
                            Text(
                              _whenFull(dates[steps[i]]),
                              style: theme.textTheme.labelSmall?.copyWith(
                                color: scheme.onSurfaceVariant,
                              ),
                            ),
                          if (i == at &&
                              steps[i] != 'live' &&
                              steps[i] != 'denied')
                            Container(
                              key: const ValueKey('ask-step-now'),
                              padding: const EdgeInsets.symmetric(
                                horizontal: 8,
                                vertical: 1,
                              ),
                              decoration: BoxDecoration(
                                color: scheme.primaryContainer,
                                borderRadius: BorderRadius.circular(99),
                              ),
                              child: Text(
                                'Now',
                                style: theme.textTheme.labelSmall?.copyWith(
                                  fontWeight: FontWeight.w800,
                                ),
                              ),
                            ),
                        ],
                      ),
                      if (steps[i] == 'sent' && messages.isNotEmpty)
                        _bubble(context, messages.first),
                      if ((steps[i] == 'approved' || steps[i] == 'denied') &&
                          i <= at &&
                          note.isNotEmpty)
                        _bubble(context, {
                          'id': 'note-${s['id']}',
                          'role': 'team',
                          'body': note,
                          'cites': const [],
                          'files': const [],
                          'created_at': s['decided_at'],
                        }),
                      if (steps[i] == 'live' && i == at)
                        Container(
                          key: const ValueKey('ask-live-card'),
                          margin: const EdgeInsets.only(top: 8),
                          padding: const EdgeInsets.all(14),
                          decoration: BoxDecoration(
                            borderRadius: BorderRadius.circular(14),
                            border: Border.all(
                              color: EzBiziTheme.clockIn(context),
                              width: 1.5,
                            ),
                          ),
                          child: Row(
                            children: [
                              Icon(
                                Icons.celebration_outlined,
                                color: EzBiziTheme.clockIn(context),
                                size: 28,
                              ),
                              const SizedBox(width: 12),
                              Expanded(
                                child: Text(
                                  s['release_version'] == null
                                      ? 'Live in EzBizi'
                                      : 'Live in ${s['release_version']}',
                                  style: theme.textTheme.titleSmall?.copyWith(
                                    fontWeight: FontWeight.w800,
                                  ),
                                ),
                              ),
                              TextButton(
                                key: const ValueKey('ask-what-changed'),
                                onPressed: () => showVersionHistory(
                                  context,
                                  api: widget.api,
                                ),
                                child: const Text('What changed'),
                              ),
                            ],
                          ),
                        ),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
    ];
  }

  String _whenFull(Object? iso) {
    final at = iso is String ? DateTime.tryParse(iso) : null;
    if (at == null) return '';
    final local = at.toLocal();
    return '${widget.formats.formatDate(local)}, '
        '${widget.formats.formatTime(local.hour, local.minute)}';
  }

  static IconData _modeIcon(Object? mode) => switch (mode) {
    'suggestion' => Icons.lightbulb_outline,
    'build' => Icons.construction,
    _ => Icons.auto_awesome,
  };

  static Color _modeColor(ColorScheme scheme, Object? mode) => switch (mode) {
    'suggestion' => scheme.tertiary,
    'build' => scheme.primary,
    _ => EzBiziTheme.ezAiDeep,
  };

  /// Where the EzBizi team has it, as a colour: done, waiting on someone,
  /// or moving.
  static Color _statusColor(BuildContext context, Map? t) {
    final scheme = Theme.of(context).colorScheme;
    return switch (t?['status']) {
      'live' || 'approved' || 'merged' => EzBiziTheme.clockIn(context),
      'denied' => scheme.outline,
      'needs_jose' => scheme.error,
      _ => scheme.primary,
    };
  }

  Widget _dot(BuildContext context, Map t) => Container(
    width: 7,
    height: 7,
    decoration: BoxDecoration(
      color: _statusColor(context, t),
      shape: BoxShape.circle,
    ),
  );

  Widget _citeChip(Map c) => ActionChip(
    avatar: const Icon(Icons.open_in_new, size: 16),
    label: Text('About: ${c['label']}'),
    // ponytail: the first segment of the path read is taken as the module;
    // a path whose module key differs simply opens nothing new.
    onPressed: () {
      final first = '${c['path'] ?? ''}'
          .split('/')
          .firstWhere(
            (s) => s.isNotEmpty && s != 'api' && s != 'v1',
            orElse: () => '',
          );
      if (first.isNotEmpty) DeepLinks.openModule(first.replaceAll('-', '_'));
    },
  );

  /// The EzBizi team's "how it will look" (Jose 12-02): their HTML drawn in a
  /// mini browser frame, sandboxed with scripts off (the mail viewer), read
  /// with the session's token. Full screen on a tap.
  Widget _preview(BuildContext context, Map message, Map f) {
    final scheme = Theme.of(context).colorScheme;
    final url = _fileUrl(message, f);
    final bytes = _pictures[url] ??= widget.api.getBytes(url);
    Widget page() => FutureBuilder<List<int>?>(
      future: bytes,
      builder: (context, snap) => snap.data == null
          ? Center(
              child: snap.connectionState == ConnectionState.done
                  ? const Text('The preview could not be loaded.')
                  : const CircularProgressIndicator(),
            )
          : MessageHtmlView(
              html: utf8.decode(snap.data!, allowMalformed: true),
              ownHtml: true,
            ),
    );
    final name = '${f['name']}'.replaceAll(RegExp(r'\.html?$'), '');
    return Container(
      key: ValueKey('ask-preview-${message['id']}-${f['index']}'),
      margin: const EdgeInsets.only(top: 10),
      decoration: BoxDecoration(
        border: Border.all(color: scheme.tertiary, width: 1.5),
        borderRadius: BorderRadius.circular(14),
      ),
      clipBehavior: Clip.antiAlias,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(12, 8, 6, 6),
            child: Row(
              children: [
                Expanded(
                  child: Text(
                    'Preview: $name',
                    style: const TextStyle(fontWeight: FontWeight.w700),
                    overflow: TextOverflow.ellipsis,
                  ),
                ),
                Container(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 8,
                    vertical: 2,
                  ),
                  decoration: BoxDecoration(
                    color: scheme.secondaryContainer,
                    borderRadius: BorderRadius.circular(99),
                  ),
                  child: Text(
                    'DRAFT',
                    style: TextStyle(
                      fontSize: 11,
                      fontWeight: FontWeight.w800,
                      color: scheme.onSecondaryContainer,
                    ),
                  ),
                ),
                IconButton(
                  tooltip: 'Open full screen',
                  icon: const Icon(Icons.open_in_full, size: 18),
                  onPressed: () => Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => Scaffold(
                        appBar: AppBar(title: Text('Preview: $name')),
                        body: page(),
                      ),
                    ),
                  ),
                ),
              ],
            ),
          ),
          // A mini browser frame: three dots and the page's name.
          Container(
            color: scheme.surfaceContainerHighest,
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
            child: Row(
              children: [
                for (final c in [
                  scheme.outline,
                  scheme.outline,
                  scheme.outline,
                ])
                  Padding(
                    padding: const EdgeInsets.only(right: 5),
                    child: CircleAvatar(radius: 4, backgroundColor: c),
                  ),
                const SizedBox(width: 6),
                Expanded(
                  child: Container(
                    padding: const EdgeInsets.symmetric(
                      horizontal: 8,
                      vertical: 2,
                    ),
                    decoration: BoxDecoration(
                      color: scheme.surface,
                      borderRadius: BorderRadius.circular(6),
                    ),
                    child: Text(
                      '${f['name']}',
                      style: Theme.of(context).textTheme.labelSmall,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                ),
              ],
            ),
          ),
          SizedBox(height: 300, child: page()),
        ],
      ),
    );
  }

  static const _stages = ['received', 'building', 'merged', 'live'];

  /// A Build request's road: Received, Building, Merged, Live, with the
  /// release it rides on. Where it stands is the filled step.
  List<Widget> _progress(BuildContext context, Map t) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final at = _stages.indexOf('${t['status']}');
    final words = {
      'received': 'Received',
      'building': 'Building',
      'merged': 'Merged',
      'live': 'Live',
    };
    return [
      if (t['status'] == 'needs_jose')
        Text('Waiting on a decision', style: TextStyle(color: scheme.error)),
      for (final (i, st) in _stages.indexed)
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 5),
          child: Row(
            children: [
              Icon(
                i < at || (i == at && st == 'live')
                    ? Icons.check_circle
                    : i == at
                    ? Icons.radio_button_checked
                    : Icons.radio_button_unchecked,
                size: 18,
                color: i <= at
                    ? _statusColor(context, {
                        'status': st == 'live' || i < at ? 'live' : st,
                      })
                    : scheme.outlineVariant,
              ),
              const SizedBox(width: 10),
              Text(
                [
                  words[st]!,
                  if ((st == 'merged' || st == 'live') &&
                      i <= at &&
                      t['release_version'] != null)
                    '${t['release_version']}',
                ].join(' · '),
                style: theme.textTheme.bodyMedium?.copyWith(
                  fontWeight: i == at ? FontWeight.w700 : null,
                  color: i <= at ? null : scheme.onSurfaceVariant,
                ),
              ),
            ],
          ),
        ),
    ];
  }

  /// Everything the EzBizi team sent in this thread, newest first.
  List<(Map, Map)> _outputs(Map? t) => [
    for (final m in _list(t?['messages']).reversed)
      if (m['role'] == 'team')
        for (final f in _list(m['files'])) (m, f),
  ];

  static IconData _kindIcon(Map f) {
    final mime = '${f['mime']}';
    if (mime.startsWith('image/')) return Icons.image_outlined;
    if (mime == 'text/html') return Icons.web_outlined;
    if (mime == 'application/pdf') return Icons.picture_as_pdf_outlined;
    return Icons.description_outlined;
  }

  /// Build's side panel (Jose 12-03, like Claude's context panel): what this
  /// request is, its status and release, and the outputs, which open beside
  /// the chat. On a narrow screen it takes the chat's place.
  Widget _sidePanel(BuildContext context, {bool narrow = false}) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final t = _thread!;
    final outs = _outputs(t);
    void close() => setState(() {
      _panelOnly = false;
      if (!narrow) _panelOpen = false;
    });
    final viewing = _viewing;
    if (viewing != null) return _viewer(context, viewing.$1, viewing.$2);
    return Material(
      key: const ValueKey('ask-panel'),
      color: scheme.surfaceContainerLow,
      child: ListView(
        padding: const EdgeInsets.fromLTRB(16, 10, 8, 16),
        children: [
          Row(
            children: [
              if (narrow)
                IconButton(
                  tooltip: 'Back to the conversation',
                  onPressed: close,
                  icon: const Icon(Icons.arrow_back),
                ),
              Expanded(
                child: Text(
                  'Details',
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ),
              if (!narrow)
                IconButton(
                  tooltip: 'Close the panel',
                  onPressed: close,
                  icon: const Icon(Icons.close),
                ),
            ],
          ),
          const SizedBox(height: 8),
          if (t['mode'] == 'build') ...[
            const SizedBox(height: 12),
            ..._progress(context, t),
          ],
          ..._details(context, t),
          if (t['mode'] == 'build' || t['mode'] == 'suggestion') ...[
            const SizedBox(height: 18),
            Text(
              'Outputs (${outs.length})',
              style: theme.textTheme.titleSmall?.copyWith(
                fontWeight: FontWeight.w800,
              ),
            ),
            const SizedBox(height: 6),
            if (outs.isEmpty)
              Text(
                'Previews, pictures and files the EzBizi team sends show here.',
                style: theme.textTheme.bodyMedium,
              ),
            for (final (m, f) in outs)
              Card(
                key: ValueKey('ask-output-${m['id']}-${f['index']}'),
                margin: const EdgeInsets.only(bottom: 8, right: 8),
                child: ListTile(
                  leading: Icon(_kindIcon(f), color: scheme.primary),
                  title: Text(
                    '${f['name']}',
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                  ),
                  subtitle: Text('EzBizi team · ${_when(m['created_at'])}'),
                  trailing: const Icon(Icons.chevron_right),
                  onTap: () => setState(() => _viewing = (m, f)),
                ),
              ),
          ],
        ],
      ),
    );
  }

  /// About, branches and attachments: what every conversation's details show.
  List<Widget> _details(BuildContext context, Map t) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final messages = _list(t['messages']);
    final row = (_threads ?? const <Map<String, dynamic>>[]).firstWhere(
      (x) => x['id'] == _selected,
      orElse: () => const {},
    );
    final parent = (_threads ?? const <Map<String, dynamic>>[]).firstWhere(
      (x) => x['id'] == row['parent_id'],
      orElse: () => const {},
    );
    final children = [
      for (final x in _threads ?? const <Map<String, dynamic>>[])
        if (x['parent_id'] == _selected) x,
    ];
    final attachments = [
      for (final m in messages)
        if (m['role'] == 'user')
          for (final f in _list(m['files'])) (m, f),
    ];
    Widget heading(String s) => Padding(
      padding: const EdgeInsets.only(top: 18, bottom: 6),
      child: Text(
        s,
        style: theme.textTheme.titleSmall?.copyWith(
          fontWeight: FontWeight.w800,
        ),
      ),
    );
    Widget kv(IconData i, String k, String v) => Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        children: [
          Icon(i, size: 17, color: scheme.onSurfaceVariant),
          const SizedBox(width: 10),
          SizedBox(width: 92, child: Text(k, style: theme.textTheme.bodySmall)),
          Expanded(
            child: Text(v, style: const TextStyle(fontWeight: FontWeight.w600)),
          ),
        ],
      ),
    );
    Widget link(Map x, IconData icon, String sub) => Card(
      key: ValueKey('ask-detail-link-${x['id']}'),
      margin: const EdgeInsets.only(bottom: 6, right: 8),
      child: ListTile(
        dense: true,
        leading: Icon(icon, color: scheme.primary),
        title: Text(
          '${x['title'] ?? ''}',
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
        ),
        subtitle: Text(sub),
        onTap: () => _openThread('${x['id']}'),
      ),
    );
    return [
      heading('About'),
      kv(
        _modeIcon(t['mode']),
        'Mode',
        [
          switch (t['mode']) {
            'build' => 'Build',
            'suggestion' => 'Suggestion',
            _ => 'Assistant',
          },
          if (t['status'] != null) _statusLabel(t),
        ].join(' · '),
      ),
      kv(
        Icons.schedule,
        'Created',
        messages.isEmpty ? '' : _whenFull(messages.first['created_at']),
      ),
      kv(
        Icons.bolt,
        'Last active',
        messages.isEmpty ? '' : _whenFull(messages.last['created_at']),
      ),
      kv(Icons.forum_outlined, 'Messages', '${messages.length}'),
      kv(
        Icons.lock_outline,
        'Who sees it',
        t['mode'] == 'assistant' || t['mode'] == null
            ? 'Only you'
            : 'You and the EzBizi team',
      ),
      if (parent.isNotEmpty || children.isNotEmpty) ...[
        heading('Branches'),
        if (parent.isNotEmpty)
          link(parent, Icons.vertical_align_top, 'Where this one came from'),
        for (final c in children)
          link(c, Icons.call_split, 'Branched from this one'),
      ],
      if (attachments.isNotEmpty) ...[
        heading('Attachments (${attachments.length})'),
        for (final (m, f) in attachments)
          Card(
            key: ValueKey('ask-attachment-${m['id']}-${f['index']}'),
            margin: const EdgeInsets.only(bottom: 6, right: 8),
            child: ListTile(
              dense: true,
              leading: Icon(_kindIcon(f), color: scheme.primary),
              title: Text(
                '${f['name']}',
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
              ),
              subtitle: Text('You · ${_when(m['created_at'])}'),
              onTap: () => setState(() => _viewing = (m, f)),
            ),
          ),
      ],
    ];
  }

  /// One output, full size: a picture to zoom, the HTML in the sandboxed
  /// frame, a PDF's pages; anything else downloads.
  Widget _viewer(BuildContext context, Map m, Map f) {
    final theme = Theme.of(context);
    final url = _fileUrl(m, f);
    final bytes = _pictures[url] ??= widget.api.getBytes(url);
    final mime = '${f['mime']}';
    return Material(
      key: const ValueKey('ask-viewer'),
      color: theme.colorScheme.surfaceContainerLow,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(4, 6, 4, 6),
            child: Row(
              children: [
                IconButton(
                  key: const ValueKey('ask-viewer-back'),
                  tooltip: 'Back to the outputs',
                  onPressed: () => setState(() => _viewing = null),
                  icon: const Icon(Icons.arrow_back),
                ),
                Icon(_kindIcon(f), size: 18),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    '${f['name']}',
                    style: const TextStyle(fontWeight: FontWeight.w700),
                    overflow: TextOverflow.ellipsis,
                  ),
                ),
                IconButton(
                  tooltip: 'Download',
                  onPressed: () async {
                    final b = await bytes;
                    if (b != null) Files.download('${f['name']}', b);
                  },
                  icon: const Icon(Icons.download_outlined),
                ),
              ],
            ),
          ),
          const Divider(height: 1),
          Expanded(
            child: FutureBuilder<List<int>?>(
              future: bytes,
              builder: (context, snap) {
                final b = snap.data;
                if (b == null) {
                  return Center(
                    child: snap.connectionState == ConnectionState.done
                        ? const Text('It could not be loaded.')
                        : const CircularProgressIndicator(),
                  );
                }
                if (mime.startsWith('image/')) {
                  return InteractiveViewer(
                    maxScale: 5,
                    child: Center(child: Image.memory(Uint8List.fromList(b))),
                  );
                }
                if (mime == 'text/html') {
                  return MessageHtmlView(
                    html: utf8.decode(b, allowMalformed: true),
                    ownHtml: true,
                  );
                }
                if (mime == 'application/pdf') {
                  return PdfView(bytes: Uint8List.fromList(b));
                }
                return Center(
                  child: FilledButton.icon(
                    onPressed: () => Files.download('${f['name']}', b),
                    icon: const Icon(Icons.download_outlined),
                    label: const Text('Download'),
                  ),
                );
              },
            ),
          ),
        ],
      ),
    );
  }

  String _fileUrl(Map message, Map f) => _suggestionOpen
      ? '/suggestions/${_selected!.substring(2)}/files/${f['index']}'
      : '/ask/threads/$_selected/files/${message['id']}/${f['index']}';

  /// An attached picture in the bubble (Jose 12-02 "make it so images show
  /// there"): up to 320 px wide, tap for full size with zoom and a download.
  /// Read with the session's token; never a public link.
  Widget _picture(Map message, Map f) {
    final url = _fileUrl(message, f);
    final bytes = _pictures[url] ??= widget.api.getBytes(url);
    return Padding(
      padding: const EdgeInsets.only(top: 8),
      child: FutureBuilder<List<int>?>(
        future: bytes,
        builder: (context, snap) {
          final data = snap.data;
          if (data == null) {
            return snap.connectionState == ConnectionState.done
                ? _fileChip(message, f)
                : const SizedBox(
                    width: 120,
                    height: 80,
                    child: Center(child: CircularProgressIndicator()),
                  );
          }
          final image = Uint8List.fromList(data);
          return InkWell(
            key: ValueKey('ask-picture-${message['id']}-${f['index']}'),
            borderRadius: BorderRadius.circular(10),
            onTap: () => Navigator.of(context).push(
              MaterialPageRoute<void>(
                builder: (_) => Scaffold(
                  appBar: AppBar(
                    title: Text('${f['name']}'),
                    actions: [
                      IconButton(
                        tooltip: 'Download',
                        icon: const Icon(Icons.download),
                        onPressed: () => Files.download('${f['name']}', data),
                      ),
                    ],
                  ),
                  body: InteractiveViewer(
                    maxScale: 6,
                    child: Center(child: Image.memory(image)),
                  ),
                ),
              ),
            ),
            child: ConstrainedBox(
              constraints: const BoxConstraints(
                minWidth: 80,
                minHeight: 60,
                maxWidth: 320,
                maxHeight: 320,
              ),
              child: ClipRRect(
                borderRadius: BorderRadius.circular(10),
                child: Image.memory(
                  image,
                  fit: BoxFit.contain,
                  errorBuilder: (_, _, _) => _fileChip(message, f),
                ),
              ),
            ),
          );
        },
      ),
    );
  }

  Widget _fileChip(Map message, Map f) => ActionChip(
    avatar: Icon(
      '${f['mime']}'.startsWith('image/')
          ? Icons.image_outlined
          : Icons.description_outlined,
      size: 16,
    ),
    label: Text('${f['name']}', overflow: TextOverflow.ellipsis),
    onPressed: () async {
      final bytes = await widget.api.getBytes(_fileUrl(message, f));
      if (bytes != null) Files.download('${f['name']}', bytes);
    },
  );

  Widget _chat(BuildContext context, {bool phone = false}) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final thread = _thread;
    final messages = _list(thread?['messages']);
    final loading = _selected != null && thread == null && _error == null;

    if (!_open && !phone) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(Icons.forum_outlined, size: 48, color: scheme.primary),
              const SizedBox(height: 12),
              Text(
                'Pick a conversation, or start a new one.',
                style: theme.textTheme.titleMedium,
              ),
            ],
          ),
        ),
      );
    }

    return LayoutBuilder(
      builder: (context, box) => Column(
        key: const ValueKey('ask-chat'),
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(12, 10, 12, 10),
            child: Row(
              children: [
                if (phone) ...[
                  IconButton(
                    key: const ValueKey('ask-back'),
                    tooltip: 'Back to your conversations',
                    onPressed: () => setState(() => _open = false),
                    icon: const Icon(Icons.arrow_back),
                  ),
                  const SizedBox(width: 4),
                ] else ...[
                  IconButton(
                    key: const ValueKey('ask-list-toggle'),
                    tooltip: _listHidden
                        ? 'Show your conversations'
                        : 'Hide your conversations',
                    onPressed: () => setState(() => _listHidden = !_listHidden),
                    icon: Icon(_listHidden ? Icons.menu : Icons.menu_open),
                  ),
                  const SizedBox(width: 4),
                ],
                Expanded(
                  child: thread != null && _renaming == '${thread['id']}'
                      ? _renameBox()
                      : Text(
                          '${thread?['title'] ?? 'New question'}',
                          style: theme.textTheme.titleMedium?.copyWith(
                            fontWeight: FontWeight.w800,
                          ),
                          overflow: TextOverflow.ellipsis,
                        ),
                ),
                if (thread != null) ...[
                  Flexible(child: _pill(context, thread, short: phone)),
                  if (_selected != null)
                    IconButton(
                      key: const ValueKey('ask-panel-toggle'),
                      tooltip: 'Details',
                      isSelected: _panelOpen,
                      onPressed: () => setState(() {
                        _panelOpen = !_panelOpen || !_panelOnly;
                        _panelOnly = true;
                        if (MediaQuery.sizeOf(context).width >= 1100) {
                          _panelOnly = false;
                        }
                      }),
                      icon: const Icon(Icons.view_sidebar_outlined),
                      selectedIcon: const Icon(Icons.view_sidebar),
                    ),
                  if (thread['mode'] != 'suggestion')
                    PopupMenuButton<String>(
                      key: const ValueKey('ask-more'),
                      tooltip: 'More',
                      icon: const Icon(Icons.more_horiz),
                      onSelected: (v) => switch (v) {
                        'rename' => _startRename(thread),
                        'pin' => _flag('${thread['id']}', {
                          'pinned': thread['pinned'] != true,
                        }),
                        'delete' => setState(() => _confirmDelete = true),
                        _ => null,
                      },
                      itemBuilder: (_) => [
                        const PopupMenuItem(
                          value: 'rename',
                          child: Text('Rename'),
                        ),
                        PopupMenuItem(
                          value: 'pin',
                          child: Text(
                            thread['pinned'] == true ? 'Unpin' : 'Pin',
                          ),
                        ),
                        if (thread['status'] == null)
                          PopupMenuItem(
                            key: const ValueKey('ask-delete'),
                            value: 'delete',
                            child: Text(
                              'Delete',
                              style: TextStyle(color: scheme.error),
                            ),
                          ),
                      ],
                    ),
                ],
              ],
            ),
          ),
          if (_confirmDelete)
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 0, 16, 10),
              child: Row(
                children: [
                  const Expanded(child: Text('Delete this conversation?')),
                  TextButton(
                    onPressed: () => setState(() => _confirmDelete = false),
                    child: const Text('Keep it'),
                  ),
                  FilledButton(
                    key: const ValueKey('ask-delete-confirm'),
                    style: FilledButton.styleFrom(
                      backgroundColor: scheme.error,
                      foregroundColor: scheme.onError,
                    ),
                    onPressed: _busy ? null : _delete,
                    child: const Text('Delete'),
                  ),
                ],
              ),
            ),
          const Divider(height: 1),
          Expanded(
            child: loading
                ? const Center(child: CircularProgressIndicator())
                : ListView(
                    controller: _scroll,
                    padding: _column(box.maxWidth, 16),
                    children: [
                      if (messages.isEmpty && _waitingOn == null)
                        _welcome(context),
                      if (_suggestionOpen && thread?['suggestion'] is Map)
                        ..._timeline(context, thread!)
                      else
                        for (final m in messages) _bubble(context, m),
                      if (_waitingOn != null) ...[
                        _bubble(context, {'role': 'user', 'body': _waitingOn}),
                        _typing(context),
                      ],
                    ],
                  ),
          ),
          if (_error != null)
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
              child: ErrorNote(_error!),
            ),
          // Never pushed off a short screen by its own attachments (Bar
          // 01a23c43, an iPhone Duo's cover).
          if (_suggestionOpen)
            Padding(
              key: const ValueKey('ask-suggestion-note'),
              padding: _column(box.maxWidth, 12),
              child: Row(
                children: [
                  Expanded(
                    child: Text(
                      'A suggestion is one message. Anything more is a new one.',
                      style: theme.textTheme.bodyMedium?.copyWith(
                        color: scheme.onSurfaceVariant,
                      ),
                    ),
                  ),
                  FilledButton.tonalIcon(
                    onPressed: () {
                      _newQuestion();
                      setState(() => _mode = 'suggestion');
                    },
                    icon: const Icon(Icons.lightbulb_outline),
                    label: const Text('New suggestion'),
                  ),
                ],
              ),
            )
          else
            ComposerRoom(
              height: box.maxHeight,
              child: Padding(
                padding: _column(box.maxWidth, 0),
                child: _composerRow(context, wide: box.maxWidth >= 600),
              ),
            ),
        ],
      ),
    );
  }

  Widget _bubble(BuildContext context, Map m) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final role = m['role'];
    if (role == 'status') {
      return Padding(
        padding: const EdgeInsets.symmetric(vertical: 10),
        child: Center(
          child: Chip(
            avatar: const Icon(Icons.verified, size: 16),
            label: Text('${m['body']}'),
          ),
        ),
      );
    }
    final mine = role == 'user';
    // The EzBizi team's own replies, apart from the AI's (Jose 12-02).
    final team = role == 'team';
    final cites = [
      for (final c in (m['cites'] as List?) ?? const [])
        if (c is Map) c,
    ];
    final files = [
      for (final f in (m['files'] as List?) ?? const [])
        if (f is Map) f,
    ];
    final ai = !mine && !team;
    final body = Align(
      alignment: mine ? Alignment.centerRight : Alignment.centerLeft,
      child: ConstrainedBox(
        constraints: BoxConstraints(maxWidth: mine ? 560 : double.infinity),
        child: Container(
          margin: EdgeInsets.symmetric(vertical: ai ? 2 : 8),
          padding: ai
              ? const EdgeInsets.only(top: 4)
              : const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
          decoration: ai
              ? null
              : BoxDecoration(
                  color: mine ? scheme.primaryContainer : null,
                  border: team
                      ? Border.all(color: scheme.outlineVariant)
                      : null,
                  borderRadius: BorderRadius.circular(16),
                ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              if (team)
                Padding(
                  padding: const EdgeInsets.only(bottom: 6),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(Icons.groups, size: 16, color: scheme.tertiary),
                      const SizedBox(width: 6),
                      Text(
                        'EzBizi team',
                        style: theme.textTheme.labelLarge?.copyWith(
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                      if (_when(m['created_at']) case final w
                          when w.isNotEmpty) ...[
                        const SizedBox(width: 8),
                        Text(
                          w,
                          style: theme.textTheme.labelSmall?.copyWith(
                            color: scheme.onSurfaceVariant,
                          ),
                        ),
                      ],
                    ],
                  ),
                ),
              if (!mine && (m['steps'] as List?)?.isNotEmpty == true)
                EzAiTrace(
                  steps: [
                    for (final x in m['steps'] as List)
                      if (x is Map) x,
                  ],
                  thoughtMs: (m['thought_ms'] as int?) ?? 0,
                ),
              if (!mine && m['id'] != null && m['id'] == _justArrived)
                EzAiTypeOut(
                  key: ValueKey('ask-typeout-${m['id']}'),
                  text: '${m['body'] ?? ''}',
                  build: (shown, typing) => SelectableText.rich(
                    TextSpan(
                      children: [
                        emphasis(shown),
                        if (typing)
                          TextSpan(
                            text: '▍',
                            style: TextStyle(color: scheme.primary),
                          ),
                      ],
                    ),
                  ),
                )
              else
                SelectableText.rich(emphasis('${m['body'] ?? ''}')),
              if (!mine) ..._rich(context, m),
              for (final url in [
                for (final u in (m['media'] as List?) ?? const [])
                  if (u is String && !u.toLowerCase().endsWith('.mp4')) u,
              ])
                Padding(
                  padding: const EdgeInsets.only(top: 8),
                  child: ClipRRect(
                    borderRadius: BorderRadius.circular(10),
                    child: Image.network(
                      url,
                      height: 180,
                      fit: BoxFit.cover,
                      errorBuilder: (_, _, _) => const SizedBox.shrink(),
                    ),
                  ),
                ),
              for (final f in files)
                if ('${f['mime']}'.startsWith('image/')) _picture(m, f),
              for (final f in files)
                if (f['mime'] == 'text/html') _preview(context, m, f),
              if (m['action'] is Map) _actionCard(context, m),
              if (files.isNotEmpty ||
                  cites.isNotEmpty ||
                  m['open'] is Map ||
                  m['failed'] == true ||
                  (m['offer_build'] == true && _canBuild) ||
                  m['offer_suggestion'] == true ||
                  ((m['media'] as List?)?.isNotEmpty ?? false)) ...[
                const SizedBox(height: 8),
                Wrap(
                  spacing: 6,
                  runSpacing: 6,
                  children: [
                    for (final f in files)
                      if (!'${f['mime']}'.startsWith('image/') &&
                          f['mime'] != 'text/html')
                        _fileChip(m, f),
                    for (final c in cites) _citeChip(c),
                    if (m['failed'] == true &&
                        !_busy &&
                        m['id'] ==
                            _list(_thread?['messages']).lastOrNull?['id'])
                      ActionChip(
                        key: const ValueKey('ask-retry'),
                        avatar: const Icon(Icons.refresh, size: 16),
                        label: const Text('Try again'),
                        onPressed: _retry,
                      ),
                    if (m['offer_suggestion'] == true)
                      ActionChip(
                        key: ValueKey('ask-to-suggestion-${m['id']}'),
                        avatar: const Icon(Icons.lightbulb_outline, size: 16),
                        label: const Text('Send as a suggestion'),
                        onPressed: _busy ? null : () => _toSuggestion(m),
                      ),
                    if (m['offer_build'] == true && _canBuild)
                      ActionChip(
                        key: ValueKey('ask-to-build-${m['id']}'),
                        avatar: const Icon(Icons.construction, size: 16),
                        label: const Text('Send to Build'),
                        onPressed: _busy ? null : () => _toBuild(m),
                      ),
                    if (m['open'] case final Map open)
                      ActionChip(
                        key: ValueKey('ask-open-${m['id']}'),
                        avatar: const Icon(Icons.open_in_new, size: 16),
                        label: Text('Open ${open['label']}'),
                        onPressed: () => _go(open),
                      ),
                    for (final u in (m['media'] as List?) ?? const [])
                      if (u is String && u.toLowerCase().endsWith('.mp4'))
                        ActionChip(
                          avatar: const Icon(
                            Icons.play_circle_outline,
                            size: 16,
                          ),
                          label: const Text('Watch the video'),
                          onPressed: () => launchUrl(Uri.parse(u)),
                        ),
                  ],
                ),
              ],
            ],
          ),
        ),
      ),
    );
    if (!ai) return body;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 10),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const EzAiPresence(size: 30),
          const SizedBox(width: 12),
          Expanded(child: body),
        ],
      ),
    );
  }

  /// The conversation and its composer read in one column, not across a
  /// 2000-pixel window.
  static EdgeInsets _column(double width, double v) {
    final side = math.max(16.0, (width - 820) / 2);
    return EdgeInsets.fromLTRB(side, v, side, v);
  }

  /// The one pill a conversation wears: what it is and where it stands.
  Widget _pill(BuildContext context, Map t, {bool short = false}) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final label = [
      if (!short || t['status'] == null)
        switch (t['mode']) {
          'build' => 'Build',
          'suggestion' => 'Suggestion',
          _ => 'Assistant',
        },
      if (t['status'] != null) _statusLabel(t),
    ].join(' · ');
    return Container(
      key: const ValueKey('ask-stage'),
      margin: const EdgeInsets.only(left: 8, right: 4),
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(99),
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (t['status'] != null)
            _dot(context, t)
          else
            Icon(
              _modeIcon(t['mode']),
              size: 14,
              color: _modeColor(scheme, t['mode']),
            ),
          const SizedBox(width: 6),
          Flexible(
            child: Text(
              label,
              style: theme.textTheme.labelMedium,
              overflow: TextOverflow.ellipsis,
            ),
          ),
        ],
      ),
    );
  }

  /// A new conversation stays calm (Jose 12-03, "except the example
  /// prompts"): the mascot and one line on what this mode does.
  Widget _welcome(BuildContext context) {
    final theme = Theme.of(context);
    final line = switch (_mode) {
      'build' =>
        'Describe the change. The EzBizi team replies here with drafts and '
            'the release it ships in.',
      'suggestion' =>
        'One message to the EzBizi team. You will see here when it is '
            'reviewed, approved and live.',
      _ =>
        'Ask anything about EzBizi. Answers point to the screen they are '
            'about.',
    };
    return Padding(
      key: const ValueKey('ask-welcome'),
      padding: const EdgeInsets.only(top: 48),
      child: Column(
        children: [
          const EzAiPresence(size: 72),
          const SizedBox(height: 16),
          ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 520),
            child: Text(
              line,
              textAlign: TextAlign.center,
              style: theme.textTheme.bodyLarge,
            ),
          ),
        ],
      ),
    );
  }

  /// "Do this?" (Jose 12-02 "MCP powers"): nothing runs until Confirm.
  /// A delete or more than 10 records asks a second time.
  Widget _actionCard(BuildContext context, Map m) {
    final a = m['action'] as Map;
    final scheme = Theme.of(context).colorScheme;
    final state = '${a['state']}';
    final again = _confirmAgain == m['id'];
    return Container(
      key: ValueKey('ask-action-${m['id']}'),
      margin: const EdgeInsets.only(top: 10),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        border: Border.all(
          color: a['twice'] == true ? scheme.error : scheme.outline,
        ),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            '${a['method']} ${a['path']}'
            '${(a['rows'] ?? 1) is int && (a['rows'] as int) > 1 ? ' · ${a['rows']} records' : ''}',
            style: Theme.of(context).textTheme.labelMedium,
          ),
          const SizedBox(height: 8),
          if (state == 'pending')
            Wrap(
              spacing: 8,
              runSpacing: 8,
              crossAxisAlignment: WrapCrossAlignment.center,
              children: [
                if (again)
                  Text(
                    'Sure? This deletes or changes many records.',
                    style: TextStyle(color: scheme.error),
                  ),
                FilledButton(
                  key: ValueKey('ask-confirm-${m['id']}'),
                  style: again || a['twice'] == true
                      ? FilledButton.styleFrom(
                          backgroundColor: scheme.error,
                          foregroundColor: scheme.onError,
                        )
                      : null,
                  onPressed: _busy ? null : () => _decide(m, 'confirm'),
                  child: Text(again ? 'Yes, do it' : 'Confirm'),
                ),
                TextButton(
                  key: ValueKey('ask-cancel-${m['id']}'),
                  onPressed: _busy ? null : () => _decide(m, 'cancel'),
                  child: const Text('Cancel'),
                ),
              ],
            )
          else
            Text(switch (state) {
              'done' => 'Done',
              'cancelled' => 'Cancelled',
              _ => 'Not done',
            }, style: const TextStyle(fontWeight: FontWeight.w700)),
        ],
      ),
    );
  }

  Future<void> _decide(Map m, String decision) async {
    final id = _selected;
    if (id == null || _busy) return;
    final again = _confirmAgain == m['id'];
    setState(() {
      _busy = true;
      _error = null;
    });
    final r = await widget.api.post('/ask/threads/$id/actions/${m['id']}', {
      'decision': decision,
      if (again) 'again': true,
    });
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (r.statusCode == 409) {
        _confirmAgain = '${m['id']}';
        return;
      }
      _confirmAgain = null;
      if (!r.ok || r.data is! Map) {
        _error = r.message;
        return;
      }
      _thread = Map<String, dynamic>.from(r.data as Map);
    });
    _toBottom();
  }

  Widget _typing(BuildContext context) => Align(
    key: const ValueKey('ask-typing'),
    alignment: Alignment.centerLeft,
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        const Padding(
          padding: EdgeInsets.only(top: 8, right: 8),
          child: EzAiPresence(size: 32),
        ),
        Flexible(child: EzAiTrace(steps: _liveSteps)),
      ],
    ),
  );

  Widget _composerRow(BuildContext context, {bool wide = true}) => Padding(
    padding: const EdgeInsets.all(12),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        // The record open behind EzAI (12-03, phase 2): two actions on it.
        ValueListenableBuilder<EzAiHere>(
          valueListenable: ezAiHere,
          builder: (context, here, _) {
            final actions = _hereActions[here.type];
            if (here.id == null ||
                actions == null ||
                !_canAsk ||
                _busy ||
                _suggestionOpen ||
                (_selected == null && _mode != 'assistant') ||
                _thread?['mode'] == 'build') {
              return const SizedBox.shrink();
            }
            return Padding(
              key: const ValueKey('ask-here'),
              padding: const EdgeInsets.only(bottom: 8),
              child: Wrap(
                spacing: 6,
                runSpacing: 6,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  for (final a in actions)
                    ActionChip(
                      avatar: const Icon(Icons.auto_awesome, size: 16),
                      label: Text(a),
                      onPressed: () {
                        _composer.text = a;
                        _send();
                      },
                    ),
                ],
              ),
            );
          },
        ),
        if (_files.isNotEmpty)
          Padding(
            padding: const EdgeInsets.only(bottom: 8),
            child: Wrap(
              spacing: 6,
              runSpacing: 6,
              children: [
                for (final (i, f) in _files.indexed)
                  InputChip(
                    key: ValueKey('ask-file-$i'),
                    avatar: const Icon(Icons.attach_file, size: 16),
                    label: Text(f.name),
                    onDeleted: _busy
                        ? null
                        : () => setState(() => _files.removeAt(i)),
                  ),
              ],
            ),
          ),
        if (_listeningSince != null || _transcribing)
          Padding(
            key: const ValueKey('ask-listening'),
            padding: const EdgeInsets.only(bottom: 8),
            child: Row(
              children: [
                if (_transcribing) ...[
                  const SizedBox.square(
                    dimension: 14,
                    child: CircularProgressIndicator(strokeWidth: 2),
                  ),
                  const SizedBox(width: 8),
                  const Expanded(child: Text('Writing down what you said…')),
                ] else ...[
                  EzAiLevelBars(levels: _levels ?? const Stream.empty()),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Text(
                      'Listening '
                      '${_clock(DateTime.now().difference(_listeningSince!))}'
                      ' · tap the mic to stop',
                    ),
                  ),
                  TextButton(
                    key: const ValueKey('ask-mic-cancel'),
                    onPressed: () => _stopListening(keep: false),
                    child: const Text('Cancel'),
                  ),
                ],
              ],
            ),
          ),
        // A phone puts the mode switch on its own line, above the box, so a
        // short screen scrolls it away before the box.
        if (_modes.length > 1 && _selected == null && !wide)
          Padding(
            padding: const EdgeInsets.only(bottom: 8),
            child: Align(alignment: Alignment.centerLeft, child: _modeSwitch()),
          ),
        Container(
          decoration: BoxDecoration(
            color: Theme.of(context).colorScheme.surfaceContainerLow,
            border: Border.all(
              color: Theme.of(context).colorScheme.outlineVariant,
            ),
            borderRadius: BorderRadius.circular(20),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              // Enter sends, Shift+Enter is a new line; Ctrl/Cmd+V also
              // attaches a copied picture, and text still pastes as text.
              Focus(
                canRequestFocus: false,
                skipTraversal: true,
                onKeyEvent: (_, event) {
                  if (event is! KeyDownEvent) return KeyEventResult.ignored;
                  final keys = HardwareKeyboard.instance;
                  if (event.logicalKey == LogicalKeyboardKey.keyV &&
                      (keys.isControlPressed || keys.isMetaPressed)) {
                    _pasteImage();
                  }
                  if (event.logicalKey == LogicalKeyboardKey.enter &&
                      !keys.isShiftPressed) {
                    _send();
                    return KeyEventResult.handled;
                  }
                  return KeyEventResult.ignored;
                },
                child: TextField(
                  key: const ValueKey('ask-composer'),
                  controller: _composer,
                  enabled: !_busy,
                  minLines: 1,
                  maxLines: 5,
                  maxLength: 2000,
                  decoration: InputDecoration(
                    hintText: _mode == 'suggestion' && _selected == null
                        ? 'Suggest a change…'
                        : 'Ask anything…',
                    hintMaxLines: 1,
                    border: InputBorder.none,
                    enabledBorder: InputBorder.none,
                    focusedBorder: InputBorder.none,
                    disabledBorder: InputBorder.none,
                    filled: false,
                    counterText: '',
                    contentPadding: EdgeInsets.fromLTRB(16, 14, 16, 6),
                  ),
                ),
              ),

              Padding(
                padding: const EdgeInsets.fromLTRB(6, 0, 8, 8),
                child: Row(
                  children: [
                    IconButton(
                      key: const ValueKey('ask-attach'),
                      tooltip: 'Attach a picture or file',
                      onPressed: _busy || _files.length >= _maxFiles
                          ? null
                          : _attach,
                      icon: const Icon(Icons.attach_file),
                    ),
                    if (_modes.length > 1 && _selected == null && wide)
                      _modeSwitch(),
                    const Spacer(),
                    const SizedBox(width: 8),
                    _listeningSince != null
                        ? IconButton.filled(
                            key: const ValueKey('ask-mic'),
                            tooltip: 'Stop and write it down',
                            style: IconButton.styleFrom(
                              backgroundColor: Theme.of(
                                context,
                              ).colorScheme.error,
                              foregroundColor: Theme.of(
                                context,
                              ).colorScheme.onError,
                            ),
                            onPressed: () => _stopListening(keep: true),
                            icon: const Icon(Icons.stop),
                          )
                        : IconButton(
                            key: const ValueKey('ask-mic'),
                            tooltip: 'Dictate',
                            onPressed: _busy || _transcribing ? null : _listen,
                            icon: const Icon(Icons.mic_none),
                          ),
                    const SizedBox(width: 8),
                    // Sending keeps the keyboard up (Bar 01a238ec).
                    TextFieldTapRegion(
                      child: _waitingThread != null
                          ? IconButton.filled(
                              key: const ValueKey('ask-stop'),
                              tooltip: 'Stop',
                              onPressed: _stop,
                              icon: const Icon(Icons.stop),
                            )
                          : IconButton.filled(
                              key: const ValueKey('ask-send'),
                              tooltip: 'Send',
                              onPressed: _busy ? null : _send,
                              icon: const Icon(Icons.send),
                            ),
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ],
    ),
  );

  /// Assistant, Build, Suggestions: the mode a new conversation starts in.
  Widget _modeSwitch() => SegmentedButton<String>(
    showSelectedIcon: false,
    style: const ButtonStyle(visualDensity: VisualDensity.compact),
    key: const ValueKey('ask-mode-toggle'),
    segments: [
      if (_canAsk)
        const ButtonSegment(value: 'assistant', label: Text('Assistant')),
      if (_canBuild) const ButtonSegment(value: 'build', label: Text('Build')),
      const ButtonSegment(value: 'suggestion', label: Text('Suggestions')),
    ],
    selected: {_mode},
    onSelectionChanged: _busy ? null : (v) => setState(() => _mode = v.first),
  );
}

/// *x* and **x** as bold, the way the AI writes emphasis (Bar 12-02: the
/// asterisks showed). A bare asterisk (2*3) and _x_ stay as written.
TextSpan emphasis(String text) {
  final bold = RegExp(
    r'\*\*(\S(?:[^*\n]*\S)?)\*\*|(?<![*\w])\*(\S(?:[^*\n]*\S)?)\*(?![*\w])',
  );
  final spans = <InlineSpan>[];
  var at = 0;
  for (final m in bold.allMatches(text)) {
    if (m.start > at) spans.add(TextSpan(text: text.substring(at, m.start)));
    spans.add(
      TextSpan(
        text: m.group(1) ?? m.group(2),
        style: const TextStyle(fontWeight: FontWeight.w700),
      ),
    );
    at = m.end;
  }
  if (at < text.length) spans.add(TextSpan(text: text.substring(at)));
  return TextSpan(children: spans);
}

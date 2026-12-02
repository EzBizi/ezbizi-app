import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:pasteboard/pasteboard.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/api_client.dart';
import '../../core/deep_links.dart';
import '../../core/files.dart';
import '../../core/pasted_image.dart';
import '../../core/timestamps.dart';
import '../../widgets/error_note.dart';
import '../../widgets/list_search.dart';

/// AI Assistance › Ez AI (design 220, layout A, Jose 2026-12-01).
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
    this.pickFile = Files.pickBytes,
    this.clipboardImage = _clipboardImage,
  });

  static Future<List<int>?> _clipboardImage() => Pasteboard.image;

  final ApiClient api;
  final DisplayFormats formats;

  /// The file dialog. A parameter so a test can hand back a file.
  final Future<PickedBytes?> Function({String accept}) pickFile;

  /// The clipboard's picture, or null.
  final Future<List<int>?> Function() clipboardImage;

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

  final _composer = TextEditingController();
  final List<PickedBytes> _files = [];
  final _scroll = ScrollController();

  /// What was just sent, shown at once while EzBizi answers (up to ~75 s).
  String? _waitingOn;
  String? _error;
  bool _busy = false;

  bool _confirmDelete = false;

  @override
  void initState() {
    super.initState();
    _loadList();
  }

  @override
  void dispose() {
    _composer.dispose();
    _scroll.dispose();
    super.dispose();
  }

  static List<Map<String, dynamic>> _list(Object? data) => [
    for (final row in data is List ? data : const [])
      if (row is Map) Map<String, dynamic>.from(row),
  ];

  Future<void> _loadList() async {
    final r = await widget.api.get('/ask/threads');
    if (!mounted) return;
    setState(() {
      _threads = r.ok ? _list(r.data) : const [];
      _listError = r.ok ? null : r.message;
    });
  }

  Future<void> _openThread(String id) async {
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
    final picked = await widget.pickFile(accept: _accept);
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
    final id = _selected;
    final files = [for (final f in _files) (name: f.name, bytes: f.bytes)];
    setState(() {
      _busy = true;
      _error = null;
      _waitingOn = body;
    });
    _toBottom();
    final path = id == null ? '/ask/threads' : '/ask/threads/$id/messages';
    final r = await widget.api.postFiles(
      path,
      'files',
      files,
      fields: {'body': body},
    );
    if (!mounted) return;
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
    final thread = Map<String, dynamic>.from(r.data as Map);
    _composer.clear();
    setState(() {
      _busy = false;
      _waitingOn = null;
      _files.clear();
      _thread = thread;
      _selected = '${thread['id']}';
    });
    _toBottom();
    await _loadList();
  }

  Future<void> _delete() async {
    final id = _selected;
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
      _selected = null;
      _thread = null;
      _open = false;
    });
    await _loadList();
  }

  // ── What the server says, in words ────────────────────────────────────

  /// The EzBizi team's status on a thread, in words (AskThread::STATUSES).
  static String _statusLabel(Map? t) => switch (t?['status']) {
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

  String _when(Object? iso) {
    final at = iso is String ? DateTime.tryParse(iso) : null;
    return at == null ? '' : widget.formats.formatDate(at.toLocal());
  }

  // ── Layout ────────────────────────────────────────────────────────────

  @override
  Widget build(BuildContext context) {
    return LayoutBuilder(
      builder: (context, box) {
        final width = box.maxWidth;
        if (width < 760) {
          return _open ? _chat(context, phone: true) : _threadList(context);
        }
        return Row(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            SizedBox(width: 300, child: _threadList(context)),
            const VerticalDivider(width: 1),
            Expanded(child: _chat(context)),
          ],
        );
      },
    );
  }

  Widget _threadList(BuildContext context) {
    final theme = Theme.of(context);
    final threads = _threads;
    final shown = [
      for (final t in threads ?? const <Map<String, dynamic>>[])
        if (_query.isEmpty ||
            '${t['title']}'.toLowerCase().contains(_query.toLowerCase()))
          t,
    ];
    return ListView(
      key: const ValueKey('ask-threads'),
      padding: const EdgeInsets.all(14),
      children: [
        FilledButton.icon(
          key: const ValueKey('ask-new'),
          style: FilledButton.styleFrom(minimumSize: const Size(0, 48)),
          onPressed: _busy ? null : _newQuestion,
          icon: const Icon(Icons.add_comment_outlined),
          label: const Text('New conversation'),
        ),
        const SizedBox(height: 12),
        if ((threads?.length ?? 0) > 3) ...[
          ListSearch(
            hint: 'Search conversations',
            onChanged: (v) => setState(() => _query = v.trim()),
          ),
          const SizedBox(height: 12),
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
        for (final t in shown)
          Card(
            key: ValueKey('ask-thread-${t['id']}'),
            margin: const EdgeInsets.only(bottom: 8),
            color: '${t['id']}' == _selected
                ? theme.colorScheme.secondaryContainer
                : null,
            child: ListTile(
              onTap: () => _openThread('${t['id']}'),
              title: Text(
                '${t['title'] ?? 'Question'}',
                style: const TextStyle(fontWeight: FontWeight.w700),
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
              ),
              subtitle: Text(
                [
                  _statusLabel(t),
                  _when(t['updated_at']),
                ].where((s) => s.isNotEmpty).join(' · '),
              ),
              trailing: const Icon(Icons.chevron_right),
            ),
          ),
      ],
    );
  }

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

  Widget _fileChip(Map message, Map f) => ActionChip(
    avatar: Icon(
      '${f['mime']}'.startsWith('image/')
          ? Icons.image_outlined
          : Icons.description_outlined,
      size: 16,
    ),
    label: Text('${f['name']}', overflow: TextOverflow.ellipsis),
    onPressed: () async {
      final bytes = await widget.api.getBytes(
        '/ask/threads/$_selected/files/${message['id']}/${f['index']}',
      );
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

    return Column(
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
              ],
              Expanded(
                child: Text(
                  '${thread?['title'] ?? 'New question'}',
                  style: theme.textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.w800,
                  ),
                  overflow: TextOverflow.ellipsis,
                ),
              ),
              if (thread?['status'] != null)
                Chip(
                  key: const ValueKey('ask-stage'),
                  avatar: const Icon(Icons.groups_outlined, size: 16),
                  label: Text(_statusLabel(thread)),
                ),
              if (thread != null && thread['status'] == null)
                IconButton(
                  key: const ValueKey('ask-delete'),
                  tooltip: 'Delete this conversation',
                  onPressed: _busy
                      ? null
                      : () => setState(() => _confirmDelete = !_confirmDelete),
                  icon: const Icon(Icons.delete_outline),
                ),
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
                  padding: const EdgeInsets.all(16),
                  children: [
                    if (messages.isEmpty && _waitingOn == null)
                      Padding(
                        padding: const EdgeInsets.all(24),
                        child: Text(
                          'Ask anything about EzBizi. Answers point to the '
                          'screen they are about.',
                          textAlign: TextAlign.center,
                          style: theme.textTheme.bodyLarge,
                        ),
                      ),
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
        const Divider(height: 1),
        _composerRow(context),
      ],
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
    return Align(
      alignment: mine ? Alignment.centerRight : Alignment.centerLeft,
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 560),
        child: Container(
          margin: const EdgeInsets.symmetric(vertical: 6),
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            color: mine
                ? scheme.primaryContainer
                : team
                ? scheme.tertiaryContainer
                : scheme.surfaceContainerHigh,
            borderRadius: BorderRadius.circular(16),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              if (!mine)
                Padding(
                  padding: const EdgeInsets.only(bottom: 6),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(
                        team ? Icons.groups : Icons.auto_awesome,
                        size: 16,
                        color: team ? scheme.tertiary : scheme.primary,
                      ),
                      const SizedBox(width: 6),
                      Text(
                        team ? 'EzBizi team' : 'Ez AI',
                        style: theme.textTheme.labelLarge?.copyWith(
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ],
                  ),
                ),
              SelectableText('${m['body'] ?? ''}'),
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
              if (files.isNotEmpty ||
                  cites.isNotEmpty ||
                  ((m['media'] as List?)?.isNotEmpty ?? false)) ...[
                const SizedBox(height: 8),
                Wrap(
                  spacing: 6,
                  runSpacing: 6,
                  children: [
                    for (final f in files) _fileChip(m, f),
                    for (final c in cites) _citeChip(c),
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
  }

  Widget _typing(BuildContext context) => Align(
    alignment: Alignment.centerLeft,
    child: Container(
      key: const ValueKey('ask-typing'),
      margin: const EdgeInsets.symmetric(vertical: 6),
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      decoration: BoxDecoration(
        color: Theme.of(context).colorScheme.surfaceContainerHigh,
        borderRadius: BorderRadius.circular(16),
      ),
      child: const Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          SizedBox(
            width: 16,
            height: 16,
            child: CircularProgressIndicator(strokeWidth: 2),
          ),
          SizedBox(width: 10),
          Text('EzBizi is looking into it…'),
        ],
      ),
    ),
  );

  Widget _composerRow(BuildContext context) => Padding(
    padding: const EdgeInsets.all(12),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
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
        Row(
          children: [
            IconButton.outlined(
              key: const ValueKey('ask-attach'),
              tooltip: 'Attach a picture or file',
              onPressed: _busy || _files.length >= _maxFiles ? null : _attach,
              icon: const Icon(Icons.attach_file),
            ),
            const SizedBox(width: 8),
            Expanded(
              // Enter sends, Shift+Enter is a new line; Ctrl/Cmd+V also
              // attaches a copied picture, and text still pastes as text.
              child: Focus(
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
                  decoration: const InputDecoration(
                    hintText: 'Ask anything…',
                    hintMaxLines: 1,
                    border: OutlineInputBorder(),
                    counterText: '',
                    isDense: true,
                  ),
                ),
              ),
            ),
            const SizedBox(width: 8),
            IconButton.filled(
              key: const ValueKey('ask-send'),
              tooltip: 'Send',
              onPressed: _busy ? null : _send,
              icon: const Icon(Icons.send),
            ),
          ],
        ),
      ],
    ),
  );
}

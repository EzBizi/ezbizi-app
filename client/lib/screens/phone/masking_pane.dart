import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/session.dart';
import 'settings_pane.dart';

/// Call masking (Eve 01a23ca9, after Workiz's): field techs call the client
/// through one of our lines plus the job's 3-digit extension, so neither sees
/// the other's number. Recording is Twilio's copy, streamed, never stored
/// by us (Jose 12-03).
///
/// ponytail: design render. Reads GET /phone/masking and saves nothing; the
/// Phone module's backend defines the real contract.
class CallMaskingPane extends StatefulWidget {
  const CallMaskingPane({super.key, required this.api, required this.session});

  final ApiClient api;
  final Session session;

  @override
  State<CallMaskingPane> createState() => _CallMaskingPaneState();
}

class _CallMaskingPaneState extends State<CallMaskingPane> {
  List<Map<String, dynamic>> _lines = [];
  List<Map<String, dynamic>> _people = [];
  final Set<String> _masked = {};
  String? _line;
  String _clientSees = 'branch';
  bool _leads = true;
  bool _record = true;
  final _disclaimer = TextEditingController(
    text: 'Calls may be recorded for quality assurance.',
  );

  @override
  void dispose() {
    _disclaimer.dispose();
    super.dispose();
  }

  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final r = await widget.api.get('/phone/masking');
    if (!mounted) return;
    setState(() {
      if (!r.ok) {
        _error = r.message;
        return;
      }
      final d = r.data as Map<String, dynamic>;
      _lines = [
        for (final l in d['lines'] as List) Map<String, dynamic>.from(l as Map),
      ];
      _people = [
        for (final p in d['people'] as List)
          Map<String, dynamic>.from(p as Map),
      ];
      _masked
        ..clear()
        ..addAll([
          for (final p in _people)
            if (p['masked'] == true) '${p['id']}',
        ]);
      _line = d['line_id'] as String?;
      _clientSees = d['client_sees'] as String? ?? 'branch';
      _leads = d['leads'] == true;
    });
  }

  Widget _section(
    BuildContext context,
    int n,
    String title,
    String help,
    Widget child,
  ) {
    final t = Theme.of(context).textTheme;
    return Card(
      margin: const EdgeInsets.only(bottom: 12),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('$n. $title', style: t.titleSmall),
            const SizedBox(height: 2),
            Text(help, style: t.bodySmall),
            const SizedBox(height: 12),
            child,
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    final line = _lines.where((l) => l['id'] == _line).firstOrNull;
    final number = line?['number'] as String? ?? 'the masking line';
    return SettingsPane(
      title: 'Call masking',
      subtitle:
          "Techs call clients through one of your lines, so neither sees the other's number.",
      error: _error,
      onRetry: _load,
      children: [
        _section(
          context,
          1,
          'Which field techs get masked numbers',
          '${_masked.length} of ${_people.length} masked. They see "Call client" instead of the '
              "client's number on every job they're assigned.",
          Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  TextButton(
                    onPressed: () => setState(
                      () => _masked.addAll([
                        for (final p in _people) '${p['id']}',
                      ]),
                    ),
                    child: const Text('All'),
                  ),
                  TextButton(
                    onPressed: () => setState(_masked.clear),
                    child: const Text('None'),
                  ),
                ],
              ),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final p in _people)
                    FilterChip(
                      key: ValueKey('masking-person-${p['id']}'),
                      label: Text('${p['name']}'),
                      selected: _masked.contains('${p['id']}'),
                      onSelected: (on) => setState(
                        () => on
                            ? _masked.add('${p['id']}')
                            : _masked.remove('${p['id']}'),
                      ),
                    ),
                ],
              ),
            ],
          ),
        ),
        _section(
          context,
          2,
          'Record tech calls',
          'Saved under the job and the client. Federal law requires telling the client a call may be '
              'recorded, and some states need both sides to agree, so the client hears the line below first.',
          Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              SegmentedButton<bool>(
                key: const ValueKey('masking-record'),
                showSelectedIcon: false,
                segments: const [
                  ButtonSegment(value: false, label: Text("Don't record")),
                  ButtonSegment(value: true, label: Text('Record tech calls')),
                ],
                selected: {_record},
                onSelectionChanged: (v) => setState(() => _record = v.first),
              ),
              if (_record) ...[
                const SizedBox(height: 12),
                TextField(
                  key: const ValueKey('masking-disclaimer'),
                  controller: _disclaimer,
                  minLines: 2,
                  maxLines: 3,
                  decoration: const InputDecoration(
                    labelText: 'What the client hears first',
                    helperText:
                        'Read aloud at the start of every recorded call.',
                  ),
                ),
              ],
            ],
          ),
        ),
        _section(
          context,
          3,
          'What number the client sees',
          'When a masked tech calls, the client sees this number, and calling it back reaches the tech on their open job.',
          SegmentedButton<String>(
            key: const ValueKey('masking-client-sees'),
            showSelectedIcon: false,
            segments: const [
              ButtonSegment(value: 'branch', label: Text("The branch's line")),
              ButtonSegment(value: 'area', label: Text('By service area')),
            ],
            selected: {_clientSees},
            onSelectionChanged: (v) => setState(() => _clientSees = v.first),
          ),
        ),
        _section(
          context,
          4,
          'Your masking number',
          'Every job gets a temporary 3-digit extension on this line. A masked tech taps '
              'Call client, which dials $number and the extension.',
          Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final l in _lines)
                    ChoiceChip(
                      key: ValueKey('masking-line-${l['id']}'),
                      label: Text('${l['number']} · ${l['label']}'),
                      selected: _line == l['id'],
                      onSelected: (_) =>
                          setState(() => _line = l['id'] as String),
                    ),
                ],
              ),
              SwitchListTile(
                key: const ValueKey('masking-leads'),
                contentPadding: EdgeInsets.zero,
                title: Text('Use masking for leads', style: t.bodyMedium),
                value: _leads,
                onChanged: (v) => setState(() => _leads = v),
              ),
            ],
          ),
        ),
      ],
    );
  }
}

/// The job's way to reach its client (Eve 01a23ca9). A masked tech gets
/// "Call client", which rings the masking line plus the job's extension;
/// the client's own number appears nowhere for them.
class CallClientButton extends StatelessWidget {
  const CallClientButton({super.key, required this.masking});

  /// The job's `masking`: `{line: "(561) 555-0100", extension: "482"}`.
  final Map<String, dynamic> masking;

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    return Wrap(
      spacing: 12,
      runSpacing: 6,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        FilledButton.icon(
          key: const ValueKey('job-call-client'),
          onPressed: () {},
          icon: const Icon(Icons.call_outlined, size: 18),
          label: const Text('Call client'),
        ),
        Text(
          'Rings ${masking['line']} ext ${masking['extension']}. Numbers stay private.',
          style: t.bodySmall,
        ),
      ],
    );
  }
}

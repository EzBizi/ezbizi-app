// PROTOTYPE for the UI/UX renders (Jose 12-02): AI Assistance retires; Ez AI
// is the one module. Chat = the conversations (Assistant and Build). Knowledge
// = AI Assistance's Library, Parts, Manuals, Answers and Settings, unchanged,
// for the people who hold them.
import 'package:flutter/material.dart';

import '../core/api_client.dart';
import '../core/session.dart';
import '../core/timestamps.dart';
import '../screens/ai_assistance/ask_tab.dart';
import '../screens/ai_assistance/tech_tabs.dart';
import '../screens/ai_assistance_screen.dart';
import '../screens/settings_screen.dart';
import 'tab_bar_like.dart';

/// Set by the render entry: true draws Ez AI with Knowledge.
bool ezAiProposed = false;
int ezAiStartTab = 0, ezAiStartSub = 0;

class EzAiScreen extends StatefulWidget {
  const EzAiScreen({super.key, required this.api, required this.session, this.tab, this.sub});

  final ApiClient api;
  final Session session;
  final int? tab, sub;

  @override
  State<EzAiScreen> createState() => _EzAiScreenState();
}

class _EzAiScreenState extends State<EzAiScreen> {
  late int _tab = widget.tab ?? ezAiStartTab, _sub = widget.sub ?? ezAiStartSub;

  bool _may(String k) => widget.session.me?.permissions.contains(k) ?? false;

  List<(String, IconData, Widget Function())> get _knowledge {
    final edit = _may('ai_assistance.manage');
    final api = widget.api, session = widget.session;
    return [
      if (_may('ai_assistance.library.view'))
        ('Library', Icons.menu_book_outlined, () => LibraryTab(api: api, session: session, canEdit: edit)),
      if (_may('ai_assistance.parts.view')) ('Parts', Icons.build_outlined, () => PartsTab(api: api, canEdit: edit)),
      if (_may('ai_assistance.manuals.view'))
        ('Manuals', Icons.picture_as_pdf_outlined, () => ManualsTab(api: api, canEdit: edit)),
      if (_may('ai_assistance.answers.view'))
        ('Answers', Icons.fact_check_outlined, () => AnswersTab(api: api, canEdit: edit)),
      if (_may('ai_assistance.settings.view'))
        ('Settings', Icons.tune, () => SettingsScreen(api: api, session: session, onlyGroup: 'ai_assistance')),
    ];
  }

  @override
  Widget build(BuildContext context) {
    final knowledge = _knowledge;
    final tabs = [
      ('Chat', Icons.forum_outlined),
      if (knowledge.isNotEmpty) ('Knowledge', Icons.school_outlined),
    ];
    final tab = _tab.clamp(0, tabs.length - 1);
    final sub = _sub.clamp(0, knowledge.isEmpty ? 0 : knowledge.length - 1);
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Material(
        color: Theme.of(context).colorScheme.surface,
        child: TabBarLike(labels: tabs, selected: tab, onSelected: (i) => setState(() => _tab = i)),
      ),
      const Divider(height: 1),
      if (tab == 0)
        Expanded(
          child: AskTab(api: widget.api, formats: widget.session.me?.display ?? DisplayFormats.fallback),
        )
      else ...[
        TabBarLike(
          labels: [for (final k in knowledge) (k.$1, k.$2)],
          selected: sub,
          onSelected: (i) => setState(() => _sub = i),
        ),
        Expanded(child: knowledge[sub].$3()),
      ],
    ]);
  }
}

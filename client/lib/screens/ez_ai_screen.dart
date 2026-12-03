import 'package:flutter/material.dart';

import '../core/api_client.dart';
import '../core/deep_links.dart';
import '../core/session.dart';
import '../core/timestamps.dart';
import '../widgets/tab_bar_like.dart';
import 'ai_assistance/ask_tab.dart';
import 'ai_assistance_screen.dart';

/// EzAI, the only AI module (Jose 2026-12-02: "we can get rid of the old AI
/// Assistance tab entirely"): Chat is the conversation; Knowledge is what
/// feeds the AI and the techs' bot (Library, Parts, Manuals, Answers,
/// Settings, and the old AI tab kept readable), drawn by the existing AI
/// Assistance screen under its own `ai_assistance.*` grants. AI Assistance is
/// a child module of EzAI now, so its old links land on Knowledge.
class EzAiScreen extends StatefulWidget {
  const EzAiScreen({
    super.key,
    required this.api,
    required this.session,
    this.suggestions,
  });

  final ApiClient api;
  final Session session;

  /// Suggestions, folded in (Bar 01a23ccf, 12-03): the shell's own screen,
  /// for everyone, EzAI or not.
  final Widget? suggestions;

  @override
  State<EzAiScreen> createState() => _EzAiScreenState();
}

class _EzAiScreenState extends State<EzAiScreen> {
  int _tab = 0;

  bool _reaches(String key) =>
      widget.session.me?.reachableModules.any((m) => m.key == key) ?? false;

  List<(String, IconData, Widget Function())> get _tabs => [
    if (_reaches('ask_ezbizi')) ('Chat', Icons.forum_outlined, _chat),
    if (_reaches('ai_assistance'))
      (
        'AI Knowledge',
        Icons.menu_book_outlined,
        () => AiAssistanceScreen(api: widget.api, session: widget.session),
      ),
    if (widget.suggestions case final s?)
      ('Suggestions', Icons.lightbulb_outline, () => s),
  ];

  static const _childTabs = {
    'ai_assistance': 'AI Knowledge',
    'suggestions': 'Suggestions',
  };

  @override
  void initState() {
    super.initState();
    DeepLinks.childTab.addListener(_takeChildTab);
    _takeChildTab();
  }

  @override
  void dispose() {
    DeepLinks.childTab.removeListener(_takeChildTab);
    super.dispose();
  }

  /// An old AI Assistance or Suggestions link (a notification, a bookmark):
  /// to its tab.
  void _takeChildTab() {
    final label = _childTabs[DeepLinks.childTab.value];
    if (label == null) return;
    final at = _tabs.indexWhere((t) => t.$1 == label);
    if (at < 0) return;
    DeepLinks.childTab.value = null;
    if (mounted) setState(() => _tab = at);
  }

  Widget _chat() => AskTab(
    api: widget.api,
    formats: widget.session.me?.display ?? DisplayFormats.fallback,
    session: widget.session,
  );

  @override
  Widget build(BuildContext context) {
    final tabs = _tabs;
    if (tabs.isEmpty) return const SizedBox.shrink();
    if (tabs.length == 1) return tabs.first.$3();
    final at = _tab.clamp(0, tabs.length - 1);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        TabBarLike(
          key: const ValueKey('ez-ai-tabs'),
          labels: [for (final t in tabs) (t.$1, t.$2)],
          selected: at,
          onSelected: (i) => setState(() => _tab = i),
        ),
        Expanded(
          child: IndexedStack(
            index: at,
            children: [for (final t in tabs) t.$3()],
          ),
        ),
      ],
    );
  }
}

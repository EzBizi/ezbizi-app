import 'package:flutter/material.dart';

import '../core/api_client.dart';
import '../core/session.dart';
import '../core/timestamps.dart';
import 'ai_assistance/ask_tab.dart';

/// EzAI is one screen, the conversations (Jose 12-03, "worried about
/// permissions"): no tabs. Its modes are the composer's (Assistant, Build,
/// Suggestions), each shown only to who holds it; Suggestions is everyone's.
/// AI Knowledge moved to Settings › AI Knowledge, behind ai_assistance.manage.
class EzAiScreen extends StatelessWidget {
  const EzAiScreen({super.key, required this.api, required this.session});

  final ApiClient api;
  final Session session;

  @override
  Widget build(BuildContext context) => AskTab(
    api: api,
    formats: session.me?.display ?? DisplayFormats.fallback,
    session: session,
  );
}

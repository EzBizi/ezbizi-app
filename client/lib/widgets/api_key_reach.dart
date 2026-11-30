import 'package:flutter/material.dart';

import '../core/theme.dart';
import 'status_pill.dart';

/// What one API key can actually reach, module by module and tab by tab
/// (suggestion 01a1eaee, Rodrigo 11-17).
///
/// The server works it out: the owner's role decides which tabs open, the
/// key's level can only take editing away. This card draws that list.
class ApiKeyReach extends StatelessWidget {
  const ApiKeyReach({super.key, required this.reach});

  /// `[{module, label, tabs: [{key, label, access: read|edit}]}]`.
  final List<dynamic> reach;

  static const refusal =
      'A refusal comes from the role: this key can never do more than its '
      "user's role allows.";

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final modules = reach.whereType<Map>().toList();

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          refusal,
          style: theme.textTheme.bodySmall?.copyWith(
            fontWeight: FontWeight.w700,
          ),
        ),
        const SizedBox(height: 6),
        if (modules.isEmpty)
          Text('This key reaches nothing.', style: theme.textTheme.bodySmall),
        for (final module in modules) ...[
          Padding(
            padding: const EdgeInsets.only(top: 6, bottom: 2),
            child: Text(
              '${module['label'] ?? module['module']}',
              style: theme.textTheme.titleSmall,
            ),
          ),
          for (final tab
              in (module['tabs'] as List? ?? const []).whereType<Map>())
            Padding(
              key: ValueKey('api-key-reach-${module['module']}-${tab['key']}'),
              padding: const EdgeInsets.only(left: 12, top: 2, bottom: 2),
              child: Row(
                children: [
                  Expanded(child: Text('${tab['label'] ?? tab['key']}')),
                  tab['access'] == 'edit'
                      ? const StatusPill('Edit', tone: Tone.info)
                      : const StatusPill('Read', tone: Tone.neutral),
                ],
              ),
            ),
        ],
      ],
    );
  }
}

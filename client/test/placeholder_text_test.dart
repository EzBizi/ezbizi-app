// {company}-style tokens coloured in every template box (Jose, 2026-11-30).
import 'dart:io';

import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/widgets/placeholder_text.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  for (final brightness in Brightness.values) {
    testWidgets('known tokens in info, unknown in caution ($brightness)', (
      tester,
    ) async {
      final c = PlaceholderTextController(
        text: 'Hi {client_first}, {compnay} here. {{ title }} {color:red}',
        known: ['{client_first}', '{{title}}'],
      );
      late TextSpan span;
      await tester.pumpWidget(
        MaterialApp(
          theme: ThemeData(brightness: brightness),
          home: Material(
            child: Builder(
              builder: (context) {
                span = c.buildTextSpan(context: context, withComposing: false);
                return TextField(controller: c);
              },
            ),
          ),
        ),
      );
      final info = ToneColours.table(brightness)[Tone.info]!;
      final caution = ToneColours.table(brightness)[Tone.caution]!;
      Color? inkOf(String token) => span.children!
          .cast<TextSpan>()
          .firstWhere((s) => s.text == token)
          .style
          ?.color;

      expect(inkOf('{client_first}'), info.ink);
      expect(inkOf('{{ title }}'), info.ink);
      expect(inkOf('{compnay}'), caution.ink);
      // CSS braces are not a token.
      expect(
        span.children!.cast<TextSpan>().any((s) => s.text == '{color:red}'),
        isFalse,
      );
    });
  }

  test('signature sections read as their token', () {
    expect(placeholderKey('{{#mobile}}'), '{{mobile}}');
    expect(placeholderKey('{{/mobile}}'), '{{mobile}}');
    expect(placeholderKey('{{ title }}'), '{{title}}');
  });

  test('insertPlaceholder drops the token at the cursor', () {
    final c = PlaceholderTextController(text: 'Hi  there')
      ..selection = const TextSelection.collapsed(offset: 3);
    insertPlaceholder(c, '{name}');
    expect(c.text, 'Hi {name} there');
    expect(c.selection.baseOffset, 9);
  });

  // THE GUARD. A template box is one tokens are typed or dropped into. The
  // only insert is insertPlaceholder, which takes a PlaceholderTextController,
  // so the type checker holds every chip-fed box; this holds the rest.
  group('every template box uses the shared controller', () {
    final files = Directory('lib')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart'))
        .where(
          (f) => !f.path
              .replaceAll('\\', '/')
              .endsWith('widgets/placeholder_text.dart'),
        )
        .toList();

    String code(File f) => f
        .readAsStringSync()
        .split('\n')
        .where((l) => !l.trimLeft().startsWith('//'))
        .join('\n');

    test('no hand-rolled token insert', () {
      // `'{{$field}}'` or `'{name}'` spliced into a controller's text.
      final splice = RegExp(r"replaceRange\([^;]*'\{");
      final append = RegExp(r"\.text \+=\s*[^;]*\{");
      final offenders = [
        for (final f in files)
          if (splice.hasMatch(code(f)) || append.hasMatch(code(f))) f.path,
      ];
      expect(offenders, isEmpty, reason: 'use insertPlaceholder()');
    });

    test('no private token-colouring controller', () {
      final offenders = [
        for (final f in files)
          if (RegExp(r'extends TextEditingController').hasMatch(code(f)) &&
              RegExp(r"RegExp\(\s*r?'\\\{").hasMatch(code(f)))
            f.path,
      ];
      expect(offenders, isEmpty, reason: 'use PlaceholderTextController');
    });

    test('a screen that names tokens and has a text box colours them', () {
      // A literal token, not Dart's ${...}; skips copy filled by replace*().
      final token = RegExp(r"'[^'\n]*(?<!\$)\{\{?\s*[#^/]?\$?[a-z_]+\s*\}\}?");
      final filled = RegExp(r"\.replace(First|All)\(\s*'\{");
      // Our own copy with a {count} filled in code, not a template anyone types.
      const notTemplates = {
        'lib/main.dart',
        'lib/screens/hr/work_hours_tab.dart',
        'lib/screens/lock_screen.dart',
        'lib/screens/profile_screen.dart',
        'lib/widgets/shift_reminder.dart',
        'lib/core/api_client.dart',
        // '{{title}}' in a rule it writes itself; nothing typed.
        'lib/screens/task_board_automate.dart',
        // WhatsApp's {{1}} labels the blanks; the values are typed plain.
        'lib/widgets/lead_thread.dart',
      };
      final offenders = <String>[];
      for (final f in files) {
        final path = f.path.replaceAll('\\', '/');
        if (notTemplates.contains(path)) continue;
        final src = code(f);
        final lines = src
            .split('\n')
            .where((l) => token.hasMatch(l) && !filled.hasMatch(l));
        if (lines.isEmpty) continue;
        if (!RegExp(r'TextField\(|TextFormField\(').hasMatch(src)) continue;
        if (!src.contains('PlaceholderTextController') &&
            !src.contains('PlaceholderText(')) {
          offenders.add('$path: ${lines.first.trim()}');
        }
      }
      expect(offenders, isEmpty);
    });
  });
}

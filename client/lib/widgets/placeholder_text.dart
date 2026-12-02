import 'package:flutter/material.dart';

import '../core/theme.dart';

/// `{company}`, `{{ title }}` and the like: words a template fills in.
///
/// Jose, 2026-11-30: *"have the variables like {company} in a different color
/// all through the app, so you can tell them apart from regular text"*. One
/// pattern, one look, for every template box and every preview of one.
///
/// Only words between the braces count (SEO's `{Page title}` has a space), so
/// CSS (`{color:red}`), JSON and code braces stay plain text.
final placeholderPattern = RegExp(
  r'\{\{\s*[#^/]?[A-Za-z0-9_.]+\s*\}\}|\{[A-Za-z_][A-Za-z0-9_. ]*(?<! )\}',
);

/// A token as written, without the spaces `{{ title }}` allows inside, and a
/// signature's `{{#mobile}}…{{/mobile}}` section markers read as `{{mobile}}`.
String placeholderKey(String token) => token
    .replaceAll(RegExp(r'\s+'), '')
    .replaceFirst(RegExp(r'^\{\{[#^/]'), '{{');

/// [text] as spans, each token in the info tone (a recognised one) or the
/// caution tone (one [known] does not list, such as `{compnay}`).
///
/// [known] holds whole tokens, braces included (`{company}`, `{{title}}`), so a
/// single-brace token in a double-brace box is flagged too. Null: every token
/// is drawn as recognised, for boxes whose names are not known here.
TextSpan placeholderSpan(
  BuildContext context,
  String text, {
  TextStyle? style,
  Set<String>? known,
}) {
  final good = ToneColours.of(context, Tone.info);
  final bad = ToneColours.of(context, Tone.caution);
  final spans = <TextSpan>[];
  var at = 0;
  for (final m in placeholderPattern.allMatches(text)) {
    if (m.start > at) spans.add(TextSpan(text: text.substring(at, m.start)));
    final ok = known == null || known.contains(placeholderKey(m[0]!));
    final tone = ok ? good : bad;
    spans.add(
      TextSpan(
        text: m[0],
        style: TextStyle(
          color: tone.ink,
          backgroundColor: tone.fill,
          fontWeight: FontWeight.w600,
          decoration: ok ? null : TextDecoration.underline,
          decorationStyle: TextDecorationStyle.wavy,
          decorationColor: tone.ink,
        ),
      ),
    );
    at = m.end;
  }
  if (at < text.length) spans.add(TextSpan(text: text.substring(at)));
  return TextSpan(style: style, children: spans);
}

/// The box every template is typed into: its tokens coloured as you type.
class PlaceholderTextController extends TextEditingController {
  PlaceholderTextController({super.text, Iterable<String>? known})
    : _known = known == null
          ? null
          : {for (final k in known) placeholderKey(k)};

  Set<String>? _known;

  /// The tokens this box fills in; see [placeholderSpan]. Settable, because
  /// some lists arrive after the box (an automation's trigger fields); it
  /// repaints at the next build, so set it while building, not after.
  Set<String>? get known => _known;
  set known(Iterable<String>? value) => _known = value == null
      ? null
      : {for (final k in value) placeholderKey(k)};

  @override
  TextSpan buildTextSpan({
    required BuildContext context,
    TextStyle? style,
    required bool withComposing,
  }) {
    // An IME mid-word keeps Flutter's own underline for the composing run.
    if (withComposing && value.isComposingRangeValid) {
      return super.buildTextSpan(
        context: context,
        style: style,
        withComposing: withComposing,
      );
    }
    return placeholderSpan(context, text, style: style, known: _known);
  }
}

/// A read-only template, or a hint that names its tokens, coloured the same.
class PlaceholderText extends StatelessWidget {
  const PlaceholderText(
    this.text, {
    super.key,
    this.style,
    this.known,
    this.maxLines,
    this.overflow,
  });

  final String text;
  final TextStyle? style;
  final Set<String>? known;
  final int? maxLines;
  final TextOverflow? overflow;

  @override
  Widget build(BuildContext context) => Text.rich(
    placeholderSpan(
      context,
      text,
      known: known == null ? null : {for (final k in known!) placeholderKey(k)},
    ),
    style: style,
    maxLines: maxLines,
    overflow: overflow,
  );
}

/// Put [token] where the cursor is (replacing a selection), not at the end.
void insertPlaceholder(PlaceholderTextController controller, String token) {
  final s = controller.selection;
  final text = controller.text;
  final start = s.isValid ? s.start : text.length;
  final end = s.isValid ? s.end : text.length;
  controller.value = TextEditingValue(
    text: text.replaceRange(start, end, token),
    selection: TextSelection.collapsed(offset: start + token.length),
  );
}

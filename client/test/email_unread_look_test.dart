import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/screens/email/gmail_inbox.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

double _contrast(Color a, Color b) {
  final la = a.computeLuminance();
  final lb = b.computeLuminance();
  final hi = la > lb ? la : lb;
  final lo = la > lb ? lb : la;
  return (hi + 0.05) / (lo + 0.05);
}

/// Jose 11-30: "on dark mode, it's very hard to tell [read and unread]
/// apart". In both themes the two rows differ in surface, ink and weight,
/// and both inks stay readable on their own surface.
void main() {
  for (final (name, theme) in [
    ('light', EzBiziTheme.light()),
    ('dark', EzBiziTheme.dark()),
  ]) {
    test('$name: unread and read rows are told apart, and both readable', () {
      final scheme = theme.colorScheme;
      final unread = unreadLook(scheme, unread: true);
      final read = unreadLook(scheme, unread: false);

      expect(unread.weight, FontWeight.w700);
      expect(read.weight, FontWeight.w400);
      expect(unread.text, isNot(read.text));
      expect(unread.bar, isNotNull);
      expect(read.bar, isNull);

      // The surfaces themselves are visibly apart, not two near-identical
      // greys (the dark-mode complaint).
      expect(
        _contrast(unread.background, read.background),
        greaterThan(1.1),
        reason: '$name surfaces too close',
      );
      expect(_contrast(unread.text, unread.background), greaterThan(4.5));
      // Alpha is drawn over the row's own surface.
      final readInk = Color.alphaBlend(read.text, read.background);
      expect(_contrast(readInk, read.background), greaterThan(4.5));
      // Unread is the louder of the two.
      expect(
        _contrast(unread.text, unread.background),
        greaterThan(_contrast(readInk, read.background)),
      );
    });
  }
}

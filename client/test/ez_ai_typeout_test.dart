import 'package:ezbizi_client/widgets/ez_ai_presence.dart';
import 'package:flutter_test/flutter_test.dart';

/// Sweep ASK-UTF16 (12-04): typing an answer out cut an emoji in half, and
/// the lone surrogate crashed the text layout.
void main() {
  test('the typed-out answer is never cut inside an emoji', () {
    const text = '👤 *Dana* 📞 (555) 010-0100 👨‍👩‍👧 done';
    for (var i = 0; i <= 200; i++) {
      final shown = typedPrefix(text, i / 200);
      for (var j = 0; j < shown.length; j++) {
        final u = shown.codeUnitAt(j);
        if (u >= 0xD800 && u <= 0xDBFF) {
          expect(
            j + 1 < shown.length,
            isTrue,
            reason: 'high surrogate at the end, t=${i / 200}',
          );
          final next = shown.codeUnitAt(j + 1);
          expect(next >= 0xDC00 && next <= 0xDFFF, isTrue);
          j++;
        } else {
          expect(
            u >= 0xDC00 && u <= 0xDFFF,
            isFalse,
            reason: 'lone low surrogate',
          );
        }
      }
    }
    expect(typedPrefix(text, 1), text);
    expect(typedPrefix(text, 0), '');
  });
}

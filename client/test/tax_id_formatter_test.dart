import 'package:ezbizi_client/screens/hr/onboarding_form.dart';
import 'package:flutter_test/flutter_test.dart';

String _type(String key, String text) => TaxIdFormatter(
  taxIdDashes[key]!,
).formatEditUpdate(TextEditingValue.empty, TextEditingValue(text: text)).text;

void main() {
  test('SSN and EIN take nine digits with their dashes (Merav 2026-12-02)', () {
    expect(_type('ssn', '123456789'), '123-45-6789');
    expect(_type('ssn', '123 45 6789 0'), '123-45-6789');
    expect(_type('ssn', '1234'), '123-4');
    expect(_type('ein', '123456789'), '12-3456789');
    expect(_type('ein', 'ab12'), '12');
  });
}

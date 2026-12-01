import 'package:ezbizi_client/widgets/api_key_reach.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  testWidgets('lists modules and tabs with Read or Edit, and the role line', (
    tester,
  ) async {
    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(
          body: ApiKeyReach(
            reach: [
              {
                'module': 'hr',
                'label': 'Human Resources',
                'tabs': [
                  {'key': 'hours', 'label': 'Work hours', 'access': 'edit'},
                  {
                    'key': 'onboarding',
                    'label': 'Onboarding',
                    'access': 'read',
                  },
                ],
              },
            ],
          ),
        ),
      ),
    );

    expect(find.text(ApiKeyReach.refusal), findsOneWidget);
    expect(find.text('Human Resources'), findsOneWidget);
    expect(
      find.descendant(
        of: find.byKey(const ValueKey('api-key-reach-hr-hours')),
        matching: find.text('Edit'),
      ),
      findsOneWidget,
    );
    expect(
      find.descendant(
        of: find.byKey(const ValueKey('api-key-reach-hr-onboarding')),
        matching: find.text('Read'),
      ),
      findsOneWidget,
    );
    expect(find.text('Edit'), findsOneWidget);
  });

  testWidgets('an empty reach says so', (tester) async {
    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(body: ApiKeyReach(reach: [])),
      ),
    );
    expect(find.text('This key reaches nothing.'), findsOneWidget);
  });
}

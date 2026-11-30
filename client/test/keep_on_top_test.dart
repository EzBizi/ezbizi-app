import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/app_window.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/main.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Keep on top (Jovanni's suggestion 01a0ee83, design 216): a pin at the end
/// of the top bar on the desktop app, lit while the window stays above the
/// others. Every name invented.
void main() {
  testWidgets('the pin keeps the window on top and shows it', (tester) async {
    AppWindow.pinned.value = false;
    tester.view.physicalSize = const Size(1400, 900);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    final api = ApiClient(
      client: MockClient(
        (r) async => r.url.path.endsWith('/me')
            ? _json({'data': _me(false, false)})
            : _json({'message': 'Nothing stubbed.'}, 500),
      ),
    );
    final session = Session(api);
    await tester.runAsync(() => session.adopt('tok'));
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.light(),
        home: HomeShell(api: api, session: session),
      ),
    );
    await tester.pumpAndSettle();

    final pin = find.byKey(const Key('shell-keep-on-top'));
    // Tests run on the Windows desktop build, where the pin is offered.
    expect(AppWindow.canPin, isTrue);
    expect(tester.widget<IconButton>(pin).isSelected, isFalse);
    expect(find.byTooltip('Keep on top'), findsOneWidget);

    await tester.tap(pin);
    await tester.pumpAndSettle();
    expect(AppWindow.pinned.value, isTrue);
    expect(tester.widget<IconButton>(pin).isSelected, isTrue);
    expect(find.byTooltip('On top — click to stop'), findsOneWidget);

    await tester.tap(pin);
    await tester.pumpAndSettle();
    expect(AppWindow.pinned.value, isFalse);
  });
}

Map<String, dynamic> _me(bool available, bool viewing) => {
  'id': 'u-1',
  'name': 'Jose Silva',
  'email': 'jose@example.com',
  'role': {'name': viewing ? 'Technician' : 'Administrator'},
  'has_avatar': false,
  'permissions': <String>[],
  'modules': [
    {
      'key': 'dashboard',
      'label': 'Dashboard',
      'available': true,
      'reachable': true,
    },
  ],
  'preferences': <String, dynamic>{},
  'view_as_available': available && !viewing,
  'viewing_as': viewing
      ? {
          'kind': 'role',
          'label': 'Technician at Akron',
          'expires_at': '2026-11-23T20:00:00Z',
          'real': {'id': 'u-1', 'name': 'Jose Silva'},
        }
      : null,
  'time_clock': {'show_button': false, 'open': null},
  'organization': {
    'id': 'org-1',
    'name': 'Everdoors',
    'franchise_label': 'Franchise',
    'is_read_only': false,
  },
  'scope': {
    'type': 'organization',
    'id': 'org-1',
    'label': 'Everdoors',
    'path': ['Everdoors'],
  },
  'companies': <dynamic>[],
  'franchises': <dynamic>[],
};

http.Response _json(Object body, [int status = 200]) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json'},
);

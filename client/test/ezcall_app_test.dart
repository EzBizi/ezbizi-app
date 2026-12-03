import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/core/token_store.dart';
import 'package:ezbizi_client/main_ezcall.dart';
import 'package:ezbizi_client/screens/login_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_svg/flutter_svg.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// EzCall, the calls-and-texts companion (Jose, 2026-12-02): sign in, then
/// the customer side of Communication. Purple.
void main() {
  setUp(() => EzBiziTheme.isEzCall = true);
  tearDown(() => EzBiziTheme.isEzCall = false);

  ApiClient api(List<String> permissions) => ApiClient(
    client: MockClient((r) async {
      if (r.url.path.endsWith('/me')) {
        return _json({
          'data': {..._me, 'permissions': permissions},
        });
      }
      return _json({'message': 'no'}, 404);
    }),
  );

  testWidgets('signed out: the EzCall sign-in, purple, no sign-up', (tester) async {
    tester.view.physicalSize = const Size(390, 844);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(EzCallApp(api: api(const [])));
    await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 200)));
    await tester.pump();

    expect(find.byType(LoginScreen), findsOneWidget);
    final app = tester.widget<MaterialApp>(find.byType(MaterialApp));
    expect(app.title, 'EzCall');
    expect(app.theme!.colorScheme.primary, const Color(0xFF6D28D9));
    // The approved EzCall mark (Jose 12-02), not EzBizi's.
    final mark = tester.widget<SvgPicture>(find.byKey(EzBiziTheme.wordmarkKey));
    expect(
      (mark.bytesLoader as SvgAssetLoader).assetName,
      'assets/logo/ezcall-wordmark-h-light.svg',
    );
    await tester.pumpWidget(const SizedBox());
  });

  // UI-UX option 1 (12-02): Calls · Messages · Voicemail · You.
  testWidgets('signed in: Calls, Messages, Voicemail and You along the bottom', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(390, 844);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final client = ApiClient(
      client: MockClient((r) async {
        if (r.url.path.endsWith('/me')) {
          return _json({
            'data': {..._me, 'permissions': const ['phone.view']},
          });
        }
        if (r.url.path.endsWith('/me/deletion')) {
          return _json({
            'data': {'may_delete': true},
          });
        }
        return _json({'data': <Object>[]});
      }),
    );
    final session = Session(client);
    addTearDown(TokenStore.clear);
    await tester.runAsync(() => session.adopt('tok'));
    await tester.pumpWidget(
      MaterialApp(home: EzCallHome(api: client, session: session)),
    );
    await tester.pump();

    final bar = find.byKey(const ValueKey('ezcall-bar'));
    for (final label in ['Calls', 'Messages', 'Voicemail', 'You']) {
      expect(find.descendant(of: bar, matching: find.text(label)), findsOneWidget);
    }
    await tester.tap(find.descendant(of: bar, matching: find.text('You')));
    await tester.pump();
    expect(find.byKey(const ValueKey('ezcall-you')), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets('a role without Phone is told how to get it', (tester) async {
    tester.view.physicalSize = const Size(390, 844);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final client = api(const []);
    final session = Session(client);
    addTearDown(TokenStore.clear);
    await tester.runAsync(() => session.adopt('tok'));
    await tester.pumpWidget(
      MaterialApp(home: EzCallHome(api: client, session: session)),
    );
    await tester.pump();

    expect(find.byKey(const ValueKey('ezcall-no-access')), findsOneWidget);
    expect(find.byKey(const ValueKey('ezcall-bar')), findsNothing);
    await tester.pumpWidget(const SizedBox());
  });
}

http.Response _json(Object body, [int status = 200]) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json'},
);

const _me = {
  'id': 'u-1',
  'name': 'Dana Reyes',
  'email': 'dana@example.com',
  'has_avatar': false,
  'role': {'id': 'r', 'name': 'Dispatcher'},
  'modules': <Object>[],
  'preferences': <String, dynamic>{},
  'organization': {
    'id': 'o',
    'name': 'Example Co',
    'franchise_label': 'Franchise',
    'is_read_only': false,
  },
  'scope': {
    'type': 'organization',
    'id': 'o',
    'label': 'Example Co',
    'path': ['Example Co'],
  },
  'companies': <Object>[],
};

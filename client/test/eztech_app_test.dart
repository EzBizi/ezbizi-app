import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/core/token_store.dart';
import 'package:ezbizi_client/main_eztech.dart';
import 'package:ezbizi_client/screens/login_screen.dart';
import 'package:ezbizi_client/widgets/centred_page.dart';
import 'package:flutter/material.dart';
import 'package:flutter_svg/flutter_svg.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// EzTech, the technicians' companion app (Jose 2026-12-02; design 218).
void main() {
  setUp(() => EzBiziTheme.isEzTech = true);
  tearDown(() => EzBiziTheme.isEzTech = false);

  testWidgets('signed out: the EzTech sign-in, red, with no sign-up', (
    tester,
  ) async {
    final api = ApiClient(
      client: MockClient((r) async => _json({'message': 'no'}, 401)),
    );
    await tester.pumpWidget(EzTechApp(api: api));
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 200)),
    );
    await tester.pump();
    expect(find.byType(LoginScreen), findsOneWidget);
    final app = tester.widget<MaterialApp>(find.byType(MaterialApp));
    expect(app.title, 'EzTech');
    // The approved EzTech mark (Jose 12-02, A-U1), not EzBizi's.
    final mark = tester.widget<SvgPicture>(find.byKey(EzBiziTheme.wordmarkKey));
    expect(
      (mark.bytesLoader as SvgAssetLoader).assetName,
      'assets/logo/eztech-wordmark-h-light.svg',
    );
    await tester.pumpWidget(const SizedBox());
  });

  Future<List<String>> pumpHome(
    WidgetTester tester, {
    required List<String> permissions,
    required Map<String, Object?> timeClock,
  }) async {
    tester.view.physicalSize = const Size(390, 844);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final posts = <String>[];
    final api = ApiClient(
      client: MockClient((r) async {
        final p = r.url.path;
        if (p.endsWith('/v1/me')) {
          return _json({
            'data': {
              ..._me,
              'permissions': permissions,
              'time_clock': timeClock,
            },
          });
        }
        if (p.endsWith('/time-clock/me')) {
          return _json({
            'data': {'time_clock': timeClock},
          });
        }
        if (p.endsWith('/time-clock/clock-in')) {
          posts.add(p);
          return _json({
            'data': {
              'time_clock': {
                ...timeClock,
                'open': {'id': 's-1', 'clocked_in_at': '2026-12-02T13:05:00Z'},
              },
            },
          });
        }
        return _json({'data': <Object>[]});
      }),
    );
    final session = Session(api);
    addTearDown(TokenStore.clear);
    await tester.runAsync(() => session.adopt('tok'));
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.ezTech(Brightness.light),
        home: EzTechHome(api: api, session: session),
      ),
    );
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 100)),
    );
    await tester.pump();
    addTearDown(() => tester.pumpWidget(const SizedBox()));
    return posts;
  }

  testWidgets('home draws only what the role can open', (tester) async {
    await pumpHome(
      tester,
      permissions: const ['inspection.view'],
      timeClock: const {'show_button': false},
    );

    expect(find.text('Reports'), findsOneWidget);
    expect(find.text('My profile'), findsOneWidget);
    expect(find.text('New inspection'), findsNothing);
    expect(find.text('Review QR'), findsNothing);
    expect(find.byKey(const ValueKey('eztech-punch')), findsNothing);
  });

  // Jose 12-02: "center the review qr code screen same with new inspection".
  testWidgets('Review QR sits in the middle of a phone', (tester) async {
    CentredPage.centreOnPhone = true;
    addTearDown(() => CentredPage.centreOnPhone = false);
    await pumpHome(
      tester,
      permissions: const ['inspection.create'],
      timeClock: const {'show_button': false},
    );

    await tester.tap(find.text('Review QR'));
    await tester.pump();
    await tester.pump();

    final form = tester.getRect(find.byKey(const ValueKey('review-qr-form')));
    final page = tester.getRect(find.byType(CentredPage));
    expect(
      (form.center.dy - page.center.dy).abs(),
      lessThan(24),
      reason: 'Centred top to bottom, not pinned to the top.',
    );
  });

  testWidgets('Clock in punches for real and shows the shift', (tester) async {
    final posts = await pumpHome(
      tester,
      permissions: const ['inspection.create', 'inspection.view'],
      timeClock: const {'show_button': true},
    );

    expect(find.text('Not clocked in'), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('eztech-punch')));
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 100)),
    );
    await tester.pump();

    expect(posts, ['/api/v1/time-clock/clock-in']);
    expect(find.textContaining('On the clock since'), findsOneWidget);
    expect(find.text('Clock out'), findsOneWidget);
  });
}

http.Response _json(Object body, [int status = 200]) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json'},
);

const _me = {
  'id': 'u-1',
  'name': 'Bar Shoval',
  'email': 'bar@example.com',
  'has_avatar': false,
  'role': {'id': 'r', 'name': 'Tech'},
  'modules': <Object>[],
  'preferences': <String, dynamic>{},
  'organization': {
    'id': 'o',
    'name': 'Everdoors',
    'franchise_label': 'Franchise',
    'is_read_only': false,
  },
  'scope': {
    'type': 'organization',
    'id': 'o',
    'label': 'Everdoors',
    'path': ['Everdoors'],
  },
  'companies': <Object>[],
};

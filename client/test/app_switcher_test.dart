import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/app_mode.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/widgets/app_switcher.dart';
import 'package:ezbizi_client/widgets/centred_page.dart';
import 'package:flutter/material.dart';
import 'package:flutter_svg/flutter_svg.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// The logo switches apps inside EzBizi (Jose 12-02): only the apps the role
/// can open, the current one ticked, and nothing to switch outside EzBizi.
Future<Session> _session(WidgetTester tester, List<String> permissions) async {
  final api = ApiClient(
    client: MockClient((r) async => http.Response(
          jsonEncode({
            'data': {
              'id': 'u-1',
              'name': 'Sam Tester',
              'email': 'sam@example.com',
              'has_avatar': false,
              'role': {'id': 'r', 'name': 'Office'},
              'permissions': permissions,
              'modules': <Map<String, Object?>>[],
              'preferences': <String, dynamic>{},
              'organization': {'id': 'o', 'name': 'Demo Co', 'franchise_label': 'Franchise', 'is_read_only': false},
              'scope': {'type': 'organization', 'id': 'o', 'label': 'Demo Co', 'path': ['Demo Co']},
              'companies': <Map<String, Object?>>[],
              'franchises': <Map<String, Object?>>[],
            },
          }),
          200,
          headers: {'content-type': 'application/json'},
        )),
  );
  final session = Session(api);
  await tester.runAsync(() => session.adopt('tok'));
  return session;
}

void main() {
  tearDown(() {
    AppModes.hosted = false;
    AppModes.signedOut();
  });

  testWidgets('only the apps the role can open are offered', (tester) async {
    final phoneOnly = await _session(tester, ['phone.view']);
    expect(AppModes.allowed(phoneOnly), [AppMode.ezbizi, AppMode.ezcall]);

    final chatAndTech = await _session(tester, ['phone.chat.view', 'inspection.create']);
    expect(AppModes.allowed(chatAndTech), [AppMode.ezbizi, AppMode.ezchat, AppMode.eztech]);
  });

  testWidgets('the logo opens the list inside EzBizi and is a plain logo elsewhere', (tester) async {
    final session = await _session(tester, ['phone.view', 'phone.chat.view']);
    Future<void> pump() => tester.pumpWidget(MaterialApp(
          theme: EzBiziTheme.light(),
          home: Scaffold(body: Center(child: AppSwitcherMark(session: session))),
        ));

    await pump();
    expect(find.byKey(AppSwitcherMark.buttonKey), findsNothing);

    AppModes.hosted = true;
    await pump();
    await tester.tap(find.byKey(AppSwitcherMark.buttonKey));
    await tester.pumpAndSettle();
    expect(find.text('EzCall'), findsOneWidget);
    expect(find.text('EzChat'), findsOneWidget);
    expect(find.text('EzTech'), findsNothing);
  });

  testWidgets("EzTech's flags are set while it is shown and cleared after", (tester) async {
    await AppModes.set(AppMode.eztech);
    expect(EzBiziTheme.isEzTech, isTrue);
    expect(CentredPage.centreOnPhone, isTrue);
    await AppModes.set(AppMode.ezbizi);
    expect(EzBiziTheme.isEzTech, isFalse);
    expect(CentredPage.centreOnPhone, isFalse);
  });

  testWidgets('inside an app and at sign-in the mark is the flat wordmark (Jose 12-03)', (tester) async {
    await AppModes.set(AppMode.eztech);
    await tester.pumpWidget(MaterialApp(
      theme: EzBiziTheme.light(),
      home: Scaffold(body: Column(children: [
        Builder(builder: (c) => EzBiziTheme.wordmark(c, size: 20)),
        Builder(builder: (c) => KeyedSubtree(key: const ValueKey('lockup'), child: EzBiziTheme.wordmark(c, size: 30, lockup: true))),
      ])),
    ));
    final marks = tester.widgetList<SvgPicture>(find.byKey(EzBiziTheme.wordmarkKey)).toList();
    expect((marks[0].bytesLoader as SvgAssetLoader).assetName, 'assets/logo/eztech-wordmark-h-light.svg');
    expect((marks[1].bytesLoader as SvgAssetLoader).assetName, 'assets/logo/eztech-wordmark-h-light.svg');
    await AppModes.set(AppMode.ezbizi);
  });

  // Coexistence review 12-03: a phone in EzChat or EzTech stopped taking
  // customers' calls. Every switch while signed in keeps the desk.
  testWidgets('the phone desk survives a switch to any app', (tester) async {
    final session = await _session(tester, ['phone.view']);
    AppModes.hosted = true;
    for (final m in AppMode.values) {
      AppModes.mode.value = m;
      expect(AppModes.keepDesk(session), isTrue, reason: m.name);
    }
    AppModes.hosted = false;
    AppModes.mode.value = AppMode.ezcall;
    expect(AppModes.keepDesk(session), isFalse);
  });
}
